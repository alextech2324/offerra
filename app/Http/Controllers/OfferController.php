<?php

namespace App\Http\Controllers;

use App\Http\Requests\BulkOfferActionRequest;
use App\Http\Requests\RestoreOfferRequest;
use App\Http\Requests\StoreBulkOffersRequest;
use App\Http\Requests\StoreOfferRequest;
use App\Http\Requests\UpdateOfferRequest;
use App\Jobs\RebindOfferDnsJob;
use App\Jobs\RecheckInfrastructureDnsJob;
use App\Jobs\ScanDownOffersJob;
use App\Jobs\SwitchOfferCloudflareJob;
use App\Jobs\SwitchOfferEdgeJob;
use App\Models\CloudflareAccount;
use App\Models\Offer;
use App\Models\ProxyServer;
use App\Models\User;
use App\Services\DeployService;
use App\Services\InfrastructureProvisioner;
use App\Services\OfferAvailabilityProbe;
use App\Services\OfferGenerator;
use App\Services\OfferGoogleIndexInspector;
use App\Services\OfferGscSubmitter;
use App\Services\OfferRestoreService;
use App\Services\OfferTeardownService;
use App\Services\OfferZipExporter;
use App\Services\OriginEvacuationService;
use App\Services\ProxyPool;
use App\Services\StaleDeadOfferService;
use App\Services\TemplateCatalog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class OfferController extends Controller
{
    private const PER_PAGE_OPTIONS = [10, 30, 50, 100];

    public function index(DeployService $deploy, OriginEvacuationService $evacuation): Response
    {
        $user = auth()->user();
        $settings = $user->settings;

        $deploy->resetStuckDeploys();

        $deployReady = $deploy->poolReady();
        $today = now();
        $filters = $this->indexFilters($user);
        $baseQuery = $this->offerScopeQuery($user);

        $query = clone $baseQuery;
        $this->applyOfferFilters($query, $filters, $today);

        $offers = $query
            ->paginate($filters['per_page'], ['*'], 'page', $filters['page'])
            ->withQueryString()
            ->through(fn (Offer $offer) => array_merge($offer->toPanelArray(), [
                'deploy_ready' => $deployReady,
            ]));

        return Inertia::render('Panel/Offers/Index', [
            'offers' => $offers,
            'filters' => $filters,
            'filterOptions' => [
                'geos' => (clone $baseQuery)->reorder()->distinct()->orderBy('geo')->pluck('geo')->values()->all(),
                'langs' => (clone $baseQuery)->reorder()->distinct()->orderBy('lang')->pluck('lang')->values()->all(),
                'templates' => (clone $baseQuery)->reorder()->whereNotNull('template')->where('template', '!=', '')->distinct()->orderBy('template')->pluck('template')->values()->all(),
                'panels' => (clone $baseQuery)->reorder()->whereNotNull('deploy_panel_name')->where('deploy_panel_name', '!=', '')->distinct()->orderBy('deploy_panel_name')->pluck('deploy_panel_name')->values()->all(),
                'proxies' => $this->proxyFilterOptions(),
            ],
            'createdCounts' => $this->createdCounts($baseQuery, $today),
            'downCount' => $this->downOffersQuery($user)->count(),
            'whoisBanner' => $this->whoisBanner($user),
            'abuseCount' => $user->isAdmin()
                ? $this->abuseOffersQuery()->count()
                : 0,
            'deployedCount' => $user->isAdmin()
                ? Offer::query()->where('status', 'deployed')->count()
                : 0,
            'perPageOptions' => self::PER_PAGE_OPTIONS,
            'canDeploy' => $deployReady,
            'hasCloudflarePrimary' => (bool) $settings?->hasCloudflareSlot('primary'),
            'cloudflarePrimaryName' => trim((string) ($settings?->cloudflare_account_name ?? '')) ?: 'Основний CF',
            'spareCloudflareAccounts' => $user->isAdmin()
                ? CloudflareAccount::activeForSwitch()->all()
                : [],
            'proxyServers' => $user->isAdmin()
                ? ProxyServer::activeForSwitch()->map(fn (ProxyServer $server) => $server->toPanelArray())->values()
                : [],
            'originServers' => $evacuation->moveTargets(),
            'geoPresets' => config('offerra.geo_presets'),
            'currencies' => config('offerra.currencies'),
            'templates' => app(TemplateCatalog::class)->forPicker(),
            'brandTemplateUsage' => $this->brandTemplateUsage($user),
            'showUserColumn' => $user->canSeeAllOffers(),
            'canManageAllOffers' => $user->canManageAllOffers(),
            'users' => $user->canSeeAllOffers()
                ? User::query()->orderBy('name')->get(['id', 'name', 'email'])
                : [],
            'dateFilters' => [
                'today' => $today->toDateString(),
                'yesterday' => $today->copy()->subDay()->toDateString(),
                'weekStart' => $today->copy()->startOfWeek()->toDateString(),
                'monthStart' => $today->copy()->startOfMonth()->toDateString(),
            ],
        ]);
    }

    /**
     * Active (non-archived) offers: lowercase brand → template_id → usage count.
     * Same visibility as the offers list / brand lookup (admins see every owner).
     *
     * @return array<string, array<string, int>>
     */
    private function brandTemplateUsage(User $user): array
    {
        $query = Offer::query()
            ->whereNotIn('status', ['archived', 'teardown_failed'])
            ->whereNotNull('template')
            ->where('template', '!=', '');

        $this->applyOfferVisibility($query, $user);

        return $this->templateCountsByBrand($query->get(['brand', 'template']));
    }

    /**
     * Restrict to the user's own offers unless they can see everyone's.
     */
    private function applyOfferVisibility(Builder $query, User $user): void
    {
        if (! $user->canSeeAllOffers()) {
            $query->where('user_id', $user->id);
        } elseif (request()->filled('user')) {
            $query->where('user_id', request()->integer('user'));
        }
    }

    /**
     * @param  iterable<Offer>  $rows
     * @return array<string, int>
     */
    private function templateCountsFromOffers(iterable $rows): array
    {
        $counts = [];

        foreach ($rows as $row) {
            $template = trim((string) $row->template);

            if ($template === '') {
                continue;
            }

            $counts[$template] = ($counts[$template] ?? 0) + 1;
        }

        return $counts;
    }

    /**
     * @param  iterable<Offer>  $rows
     * @return array<string, array<string, int>>
     */
    private function templateCountsByBrand(iterable $rows): array
    {
        $map = [];

        foreach ($rows as $row) {
            $brand = mb_strtolower(trim((string) $row->brand));
            $template = trim((string) $row->template);

            if ($brand === '' || $template === '') {
                continue;
            }

            $map[$brand][$template] = ($map[$brand][$template] ?? 0) + 1;
        }

        return $map;
    }

    /**
     * @return array<string, mixed>
     */
    private function indexFilters(User $user): array
    {
        $perPage = request()->integer('per_page', 30);

        return [
            'brand' => trim(request()->string('brand')->toString()),
            'domain' => $this->normalizeDomainFilter(request()->string('domain')->toString()),
            'geo' => strtoupper(request()->string('geo')->toString()),
            'lang' => strtolower(request()->string('lang')->toString()),
            'template' => trim(request()->string('template')->toString()),
            'panel' => trim(request()->string('panel')->toString()),
            'edge' => $this->normalizeEdgeFilter(request()->string('edge')->toString()),
            'indexing' => request()->string('indexing')->toString(),
            'google_index' => request()->string('google_index')->toString(),
            'availability' => request()->string('availability')->toString(),
            'archive_status' => request()->string('archive_status')->toString(),
            'archive_reason' => request()->string('archive_reason')->toString(),
            'created' => request()->string('created')->toString(),
            'created_from' => request()->string('created_from')->toString(),
            'created_to' => request()->string('created_to')->toString(),
            'user' => $user->canSeeAllOffers() && request()->filled('user')
                ? (string) request()->integer('user')
                : '',
            'per_page' => $this->resolvePerPage($perPage),
            'page' => max(1, request()->integer('page', 1)),
        ];
    }

    private function whereLikeInsensitive(Builder $query, string $column, string $value): void
    {
        $needle = mb_strtolower(trim($value));
        if ($needle === '') {
            return;
        }

        $escaped = str_replace(
            ['\\', '%', '_'],
            ['\\\\', '\\%', '\\_'],
            $needle,
        );

        $query->whereRaw('LOWER('.$column.') LIKE ? ESCAPE ?', ['%'.$escaped.'%', '\\']);
    }

    private function normalizeEdgeFilter(string $edge): string
    {
        $edge = strtolower(trim($edge));
        if (in_array($edge, ['proxy', 'cloudflare'], true)) {
            return $edge;
        }
        if (preg_match('/^proxy:(\d+)$/', $edge, $m) === 1 && (int) $m[1] > 0) {
            return 'proxy:'.(int) $m[1];
        }

        return '';
    }

    /**
     * @return list<array{id: int, label: string, host: string}>
     */
    private function proxyFilterOptions(): array
    {
        return ProxyServer::query()
            ->orderBy('id')
            ->get()
            ->map(fn (ProxyServer $server) => [
                'id' => (int) $server->id,
                'label' => $server->displayLabel(),
                'host' => (string) $server->host,
            ])
            ->values()
            ->all();
    }

    private function normalizeDomainFilter(string $domain): string
    {
        $domain = strtolower(trim($domain));
        $domain = preg_replace('#^https?://#', '', $domain) ?? $domain;
        $domain = preg_replace('#^www\.#', '', $domain) ?? $domain;

        return rtrim($domain, '/');
    }

    private function resolvePerPage(int $perPage): int
    {
        return in_array($perPage, self::PER_PAGE_OPTIONS, true) ? $perPage : 30;
    }

    private function offerScopeQuery(User $user, bool $archived = false): Builder
    {
        $query = Offer::query()
            ->with(['user.settings'])
            ->orderByDesc($archived ? 'archived_at' : 'created_at');

        if ($archived) {
            $query->whereIn('status', ['archived', 'teardown_failed']);
        } else {
            $query->whereNotIn('status', ['archived', 'teardown_failed']);
        }

        $this->applyOfferVisibility($query, $user);

        return $query;
    }

    /**
     * Deployed offers currently marked red. Manage-all sees every owner; others only own.
     */
    private function downOffersQuery(User $user): Builder
    {
        $query = Offer::query()
            ->where('status', 'deployed')
            ->where('availability_status', 'down')
            ->whereNull('cf_abuse_at');

        if (! $user->canManageAllOffers()) {
            $query->where('user_id', $user->id);
        }

        return $query;
    }

    /**
     * @return array{holdCount: int, accounts: list<string>}
     */
    private function whoisBanner(User $user): array
    {
        $query = Offer::query()->where('status', 'deployed');
        $this->applyOfferVisibility($query, $user);

        $holdCount = (clone $query)
            ->where('registrar_hold', true)
            ->where('registrar_unverified', true)
            ->count();

        $accounts = (clone $query)
            ->where('registrar_unverified', true)
            ->whereNotNull('dynadot_account_name')
            ->where('dynadot_account_name', '!=', '')
            ->distinct()
            ->orderBy('dynadot_account_name')
            ->pluck('dynadot_account_name')
            ->values()
            ->all();

        return [
            'holdCount' => $holdCount,
            'accounts' => array_values(array_filter(array_map(
                static fn ($name) => trim((string) $name),
                $accounts,
            ))),
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function applyOfferFilters(Builder $query, array $filters, Carbon $today, string $dateColumn = 'created_at'): void
    {
        if ($filters['brand'] !== '') {
            $this->whereLikeInsensitive($query, 'brand', $filters['brand']);
        }

        if ($filters['domain'] !== '') {
            $this->whereLikeInsensitive($query, 'domain', $filters['domain']);
        }

        if ($filters['geo'] !== '') {
            $query->where('geo', $filters['geo']);
        }

        if ($filters['lang'] !== '') {
            $query->where('lang', $filters['lang']);
        }

        if ($filters['template'] !== '') {
            $query->where('template', $filters['template']);
        }

        if ($filters['panel'] !== '') {
            $panel = $filters['panel'];
            $query->where(function (Builder $builder) use ($panel) {
                $builder->where('deploy_panel_name', $panel)
                    ->orWhere('infra_meta->deploy_host', $panel);
            });
        }

        $edge = (string) ($filters['edge'] ?? '');
        if ($edge === 'proxy') {
            $query->where('infra_meta->edge', 'proxy');
        } elseif ($edge === 'cloudflare') {
            $query->where(function (Builder $builder): void {
                $builder->whereNull('infra_meta->edge')
                    ->orWhere('infra_meta->edge', '!=', 'proxy');
            });
        } elseif (preg_match('/^proxy:(\d+)$/', $edge, $m) === 1) {
            $proxyId = (int) $m[1];
            $proxyHost = trim((string) (ProxyServer::query()->find($proxyId)?->host ?? ''));
            $query->where(function (Builder $builder) use ($proxyId, $proxyHost): void {
                $builder->where('infra_meta->edge_proxy_id', $proxyId)
                    ->orWhere('infra_meta->options->edge_proxy_id', $proxyId);
                if ($proxyHost !== '') {
                    $builder->orWhere(function (Builder $inner) use ($proxyHost): void {
                        $inner->where('infra_meta->edge', 'proxy')
                            ->where('infra_meta->edge_ip', $proxyHost);
                    });
                }
            });
        }

        if ($filters['indexing'] === 'yes') {
            $query->where('submitted_for_indexing', true);
        } elseif ($filters['indexing'] === 'no') {
            $query->where('submitted_for_indexing', false);
        }

        if (($filters['google_index'] ?? '') === 'indexed') {
            $query->whereNotNull('google_indexed_at');
        } elseif (($filters['google_index'] ?? '') === 'pending') {
            OfferGoogleIndexInspector::applyPendingFilter($query);
        } elseif (in_array($filters['google_index'] ?? '', ['not_indexed', 'duplicate', 'timeout', 'unseen'], true)) {
            OfferGoogleIndexInspector::applyMissFilter($query);
        }

        if (($filters['availability'] ?? '') === 'ok') {
            $query->where('availability_status', 'ok')->whereNull('cf_abuse_at');
        } elseif (($filters['availability'] ?? '') === 'down') {
            $query->where('availability_status', 'down')->whereNull('cf_abuse_at');
        } elseif (($filters['availability'] ?? '') === 'whois') {
            $query->where('status', 'deployed')
                ->where('registrar_hold', true)
                ->where('registrar_unverified', true);
        } elseif (($filters['availability'] ?? '') === 'abuse') {
            $query->whereNotNull('cf_abuse_at');
        } elseif (($filters['availability'] ?? '') === 'unchecked') {
            $query->where(function (Builder $builder): void {
                $builder->whereNull('availability_status')
                    ->orWhere('availability_status', 'unchecked')
                    ->orWhere('availability_status', '');
            })->whereNull('cf_abuse_at');
        }

        if (($filters['archive_status'] ?? '') === 'archived') {
            $query->where('status', 'archived');
        } elseif (($filters['archive_status'] ?? '') === 'teardown_failed') {
            $query->where('status', 'teardown_failed');
        }

        $archiveReason = (string) ($filters['archive_reason'] ?? '');
        if ($archiveReason === Offer::ARCHIVE_REASON_MANUAL) {
            $query->where(function (Builder $builder): void {
                $builder->where('archive_reason', Offer::ARCHIVE_REASON_MANUAL)
                    ->orWhereNull('archive_reason');
            });
        } elseif (in_array($archiveReason, [Offer::ARCHIVE_REASON_STALE_DEAD, Offer::ARCHIVE_REASON_CF_ABUSE], true)) {
            $query->where('archive_reason', $archiveReason);
        }

        match ($filters['created']) {
            'today' => $query->whereDate($dateColumn, $today),
            'yesterday' => $query->whereDate($dateColumn, $today->copy()->subDay()),
            'week' => $query->whereDate($dateColumn, '>=', $today->copy()->startOfWeek()),
            'month' => $query->whereDate($dateColumn, '>=', $today->copy()->startOfMonth()),
            'custom' => $this->applyCustomDateFilter(
                $query,
                (string) $filters['created_from'],
                (string) $filters['created_to'],
                $dateColumn,
            ),
            default => null,
        };
    }

    private function applyCustomDateFilter(Builder $query, string $from, string $to, string $dateColumn = 'created_at'): void
    {
        if ($from !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) {
            $query->whereDate($dateColumn, '>=', $from);
        }

        if ($to !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
            $query->whereDate($dateColumn, '<=', $to);
        }
    }

    /**
     * @return array{today: int, yesterday: int, week: int, month: int}
     */
    private function createdCounts(Builder $baseQuery, Carbon $today, string $dateColumn = 'created_at'): array
    {
        $clone = fn (): Builder => clone $baseQuery;

        return [
            'today' => $clone()->whereDate($dateColumn, $today)->count(),
            'yesterday' => $clone()->whereDate($dateColumn, $today->copy()->subDay())->count(),
            'week' => $clone()->whereDate($dateColumn, '>=', $today->copy()->startOfWeek())->count(),
            'month' => $clone()->whereDate($dateColumn, '>=', $today->copy()->startOfMonth())->count(),
        ];
    }

    public function create(TemplateCatalog $catalog): Response
    {
        $settings = auth()->user()->settings;
        $ready = $settings
            && filled($settings->crm_api_key)
            && filled($settings->tg_bot_token);

        return Inertia::render('Panel/Offers/Create', [
            'settingsReady' => $ready,
            'hasDynadotApiKey' => filled($settings?->dynadot_api_key),
            'hasDynadotContactId' => filled($settings?->dynadot_contact_id),
            'registrars' => $settings?->registrarOptionsForPanel() ?? [],
            'domainSearchTlds' => config('offerra.domain_search_tlds', []),
            'affiliateTag' => $settings?->affiliate_tag ?? 'BRO',
            'geoPresets' => config('offerra.geo_presets'),
            'currencies' => config('offerra.currencies'),
            'templates' => $catalog->forWizard(),
            'brandTemplateUsage' => $this->brandTemplateUsage(auth()->user()),
            'canSeeAllOffers' => auth()->user()->canSeeAllOffers(),
            'fresh' => request()->boolean('fresh'),
            'initialTemplate' => request()->string('template')->toString() ?: null,
            'initialBrand' => request()->string('brand')->toString() ?: null,
            'initialGeo' => request()->string('geo')->toString() ?: null,
            'initialLang' => request()->string('lang')->toString() ?: null,
            'initialFromSearch' => request()->boolean('from_search'),
            'canProvisionInfrastructure' => InfrastructureProvisioner::settingsReady($settings),
            'preferredEdge' => $settings?->preferredEdge() ?? 'proxy',
        ]);
    }

    public function brandLookup(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'brand' => ['required', 'string', 'max:120'],
        ]);

        $brand = trim($validated['brand']);
        if ($brand === '') {
            return response()->json([
                'brand' => '',
                'active' => 0,
                'archived' => 0,
            ]);
        }

        $needle = mb_strtolower($brand);

        // Always the whole panel: users without «усі оффери» still need to
        // see that this brand/template already exists on someone else's funnel.
        $activeRows = Offer::query()
            ->whereNotIn('status', ['archived', 'teardown_failed'])
            ->whereRaw('LOWER(TRIM(brand)) = ?', [$needle])
            ->get(['template']);

        $archived = Offer::query()
            ->whereIn('status', ['archived', 'teardown_failed'])
            ->whereRaw('LOWER(TRIM(brand)) = ?', [$needle])
            ->count();

        $templates = $this->templateCountsFromOffers($activeRows);

        return response()->json([
            'brand' => $brand,
            'active' => $activeRows->count(),
            'archived' => $archived,
            'templates' => (object) $templates,
        ]);
    }

    public function store(
        StoreOfferRequest $request,
        OfferGenerator $generator,
        InfrastructureProvisioner $provisioner,
    ): RedirectResponse {
        try {
            $result = $generator->generate($request->user(), [
                'brand' => $request->string('brand')->toString(),
                'domain' => strtolower($request->string('domain')->toString()),
                'min_deposit' => $request->string('min_deposit')->toString(),
                'currency' => strtoupper($request->string('currency')->toString()),
                'geo' => strtoupper($request->string('geo')->toString()),
                'lang' => strtolower($request->string('lang')->toString()),
                'phone' => strtolower($request->string('phone')->toString()),
                'phone_countries' => $request->input('phone_countries', []),
                'template' => $request->string('template')->toString(),
                'vitals_enabled' => $request->boolean('vitals_enabled'),
                'from_search_team' => $request->boolean('from_search_team'),
                'infra_cloudflare_zone' => $request->boolean('infra_cloudflare_zone'),
                'infra_cloudflare_dns' => $request->boolean('infra_cloudflare_dns'),
                'infra_dynadot_ns' => $request->boolean('infra_dynadot_ns'),
                'infra_cloudflare_ssl' => $request->boolean('infra_cloudflare_ssl'),
                'infra_cloudflare_https' => $request->boolean('infra_cloudflare_https'),
                'infra_cloudflare_www_redirect' => $request->boolean('infra_cloudflare_www_redirect'),
                'infra_cloudflare_challenge' => $request->boolean('infra_cloudflare_challenge'),
                'infra_edge' => $request->string('infra_edge')->toString() ?: 'cloudflare',
                'registrar' => $request->string('registrar')->toString(),
            ]);
        } catch (\Throwable $e) {
            return redirect()
                ->route('offers.create')
                ->withErrors(['generate' => $this->generateErrorMessage($e)]);
        }

        $message = ! empty($result['already_existed'])
            ? "Оффер вже існує: {$result['folder']}"
            : "Оффер згенеровано: {$result['folder']}";

        if ($result['offer']->provision_infrastructure) {
            $provisioner->enqueue($result['offer']->fresh());
            $message .= ' · інфраструктура запущена у фоні';
        }

        $redirect = redirect()
            ->route('offers.index')
            ->with('success', $message);

        if ($request->boolean('download_zip') && $request->user()?->canDownloadOfferZip()) {
            $redirect->with('zip_offer_id', $result['offer']->id);
        }

        return $redirect;
    }

    public function storeBulk(
        StoreBulkOffersRequest $request,
        OfferGenerator $generator,
        InfrastructureProvisioner $provisioner,
    ): RedirectResponse {
        $shared = [
            'brand' => $request->string('brand')->toString(),
            'min_deposit' => $request->string('min_deposit')->toString(),
            'currency' => strtoupper($request->string('currency')->toString()),
            'geo' => strtoupper($request->string('geo')->toString()),
            'lang' => strtolower($request->string('lang')->toString()),
            'phone' => strtolower($request->string('phone')->toString()),
            'phone_countries' => $request->input('phone_countries', []),
            'vitals_enabled' => $request->boolean('vitals_enabled'),
            'from_search_team' => $request->boolean('from_search_team'),
            'infra_cloudflare_zone' => $request->boolean('infra_cloudflare_zone'),
            'infra_cloudflare_dns' => $request->boolean('infra_cloudflare_dns'),
            'infra_dynadot_ns' => $request->boolean('infra_dynadot_ns'),
            'infra_cloudflare_ssl' => $request->boolean('infra_cloudflare_ssl'),
            'infra_cloudflare_https' => $request->boolean('infra_cloudflare_https'),
            'infra_cloudflare_www_redirect' => $request->boolean('infra_cloudflare_www_redirect'),
            'infra_cloudflare_challenge' => $request->boolean('infra_cloudflare_challenge'),
            'infra_edge' => $request->string('infra_edge')->toString() ?: 'cloudflare',
        ];

        /** @var list<array{domain: string, template: string}> $items */
        $items = $request->input('items', []);
        $created = [];
        $failed = [];
        $infraQueued = 0;

        foreach ($items as $item) {
            $domain = strtolower((string) ($item['domain'] ?? ''));
            $template = (string) ($item['template'] ?? '');

            try {
                $result = $generator->generate($request->user(), [
                    ...$shared,
                    'domain' => $domain,
                    'template' => $template,
                    'registrar' => (string) ($item['registrar'] ?? ''),
                ]);

                if ($result['offer']->provision_infrastructure) {
                    $provisioner->enqueue($result['offer']->fresh());
                    $infraQueued++;
                }

                $created[] = [
                    'domain' => $domain,
                    'folder' => $result['folder'],
                    'already_existed' => ! empty($result['already_existed']),
                ];
            } catch (\Throwable $e) {
                $failed[] = [
                    'domain' => $domain,
                    'message' => $this->generateErrorMessage($e),
                ];
            }
        }

        if ($created === [] && $failed !== []) {
            $firstError = $failed[0]['message'] ?? 'Не вдалося згенерувати офери.';

            return redirect()
                ->route('offers.create')
                ->withErrors(['generate' => $firstError]);
        }

        $parts = [];
        $parts[] = 'Згенеровано '.count($created).' з '.count($items).' оферів';

        if ($created !== []) {
            $parts[] = collect($created)
                ->map(static fn (array $row) => $row['domain'].($row['already_existed'] ? ' (вже був)' : ''))
                ->implode(', ');
        }

        if ($failed !== []) {
            $parts[] = 'Помилки: '.collect($failed)
                ->map(static fn (array $row) => "{$row['domain']} — {$row['message']}")
                ->implode('; ');
        }

        if ($infraQueued > 0) {
            $parts[] = "інфраструктура запущена у фоні ({$infraQueued})";
        }

        return redirect()
            ->route('offers.index')
            ->with($failed === [] ? 'success' : 'warning', implode(' · ', $parts));
    }

    public function downloadZip(Offer $offer, OfferZipExporter $exporter): BinaryFileResponse|RedirectResponse
    {
        $this->authorizeZipDownload();

        $offer->loadMissing('user.settings');

        try {
            $built = $exporter->build($offer);
        } catch (\Throwable $e) {
            return redirect()
                ->back()
                ->withErrors(['zip' => $e->getMessage()]);
        }

        return response()
            ->download($built['path'], $built['filename'], [
                'Content-Type' => 'application/zip',
            ])
            ->deleteFileAfterSend(true);
    }

    public function deploy(Offer $offer, DeployService $deploy): RedirectResponse
    {
        $authUser = auth()->user();

        if (! $authUser->canManageOffer($offer)) {
            abort(403);
        }

        $offer->loadMissing('user');

        try {
            $deploy->enqueueDeploy($offer->user, $offer);
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            return redirect()
                ->back()
                ->withErrors(['deploy' => $e->getMessage()]);
        } catch (\Throwable $e) {
            return redirect()
                ->back()
                ->withErrors(['deploy' => 'Деплой не вдався: '.$e->getMessage()]);
        }

        return redirect()
            ->back()
            ->with('success', "Деплой запущено у фоні: {$offer->domain}. Статус оновиться автоматично.");
    }

    public function bulkAction(
        BulkOfferActionRequest $request,
        DeployService $deploy,
        OriginEvacuationService $evacuation,
        OfferGscSubmitter $gsc,
        InfrastructureProvisioner $provisioner,
        ProxyPool $proxyPool,
    ): RedirectResponse {
        $authUser = $request->user();
        $action = $request->string('action')->toString();
        $ip = trim((string) $request->input('ip', ''));
        $cloudflareTarget = $request->string('cloudflare_target')->toString();
        $edgeTarget = $request->string('edge_target')->toString();
        $targetHost = trim((string) $request->input('target_host', ''));

        $query = Offer::query()
            ->with('user.settings')
            ->whereIn('id', $request->input('ids'))
            ->whereNotIn('status', ['archived', 'archiving', 'purging', 'teardown_failed']);

        if (! $authUser->canManageAllOffers()) {
            $query->where('user_id', $authUser->id);
        }

        $offers = $query->get();

        if ($offers->isEmpty()) {
            return redirect()
                ->back()
                ->withErrors(['bulk' => 'Немає доступних офферів серед обраних.']);
        }

        $queued = 0;
        $skipped = 0;
        $failed = [];
        $poolAssignments = [];
        if ($action === 'switch_edge' && $edgeTarget === 'proxy') {
            try {
                $poolAssignments = $proxyPool->spread($offers->pluck('id')->all(), seedCurrentLoad: true);
            } catch (\RuntimeException $e) {
                return redirect()
                    ->back()
                    ->withErrors(['bulk' => $e->getMessage()]);
            }
        }

        if ($action === 'check_availability') {
            $ids = $offers
                ->where('status', 'deployed')
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->values()
                ->all();

            if ($ids === []) {
                return redirect()
                    ->back()
                    ->withErrors(['bulk' => 'Немає задеплоєних оферів серед обраних.']);
            }

            ScanDownOffersJob::dispatch(null, $ids);

            return redirect()
                ->back()
                ->with('success', 'Перевірка '.count($ids).' оферів у черзі. Кружечки оновляться самі.');
        }

        if ($action === 'move_server') {
            try {
                $target = $evacuation->movableTarget($targetHost);
            } catch (\InvalidArgumentException $e) {
                return redirect()
                    ->back()
                    ->withErrors(['bulk' => $e->getMessage()]);
            }

            $result = $evacuation->moveOffersTo($offers, $target);
            $queued = (int) $result['queued'];
            $skipped = (int) $result['skipped'];
            if ($skipped > 0) {
                $failed[] = 'вже на '.$target->host;
            }

            $parts = ["Перекид на {$target->host} у черзі: {$queued}"];
            if ($skipped > 0) {
                $parts[] = "пропущено {$skipped}";
            }
            if ($failed !== []) {
                $parts[] = implode('; ', array_slice($failed, 0, 8));
            }

            $level = $queued > 0 ? 'success' : 'warning';

            return redirect()
                ->back()
                ->with($level, implode(' · ', $parts));
        }

        foreach ($offers as $offer) {
            if ($action === 'submit_gsc') {
                if (! $gsc->canSubmit($offer)) {
                    $skipped++;
                    $failed[] = $offer->domain.': ще не готовий до GSC';

                    continue;
                }
                $gsc->queue($offer, force: true);
                $queued++;

                continue;
            }

            if ($action === 'redeploy') {
                try {
                    if (! $offer->user) {
                        $skipped++;
                        $failed[] = $offer->domain.': немає власника';

                        continue;
                    }
                    $deploy->enqueueDeploy($offer->user, $offer);
                    $queued++;
                } catch (\InvalidArgumentException|\RuntimeException $e) {
                    $skipped++;
                    $failed[] = $offer->domain.': '.$e->getMessage();
                }

                continue;
            }

            if ($action === 'switch_edge') {
                try {
                    if (! $authUser->isAdmin()) {
                        $skipped++;
                        $failed[] = $offer->domain.': проксі може перемикати лише адмін';

                        continue;
                    }
                    $resolvedTarget = $edgeTarget;
                    if ($edgeTarget === 'proxy') {
                        $assignedId = (int) ($poolAssignments[$offer->id] ?? 0);
                        if ($assignedId < 1) {
                            $skipped++;
                            $failed[] = $offer->domain.': немає проксі в пулі';

                            continue;
                        }
                        $resolvedTarget = 'proxy:'.$assignedId;
                    }
                    if ($resolvedTarget !== 'cloudflare' && ! preg_match('/^proxy:(\d+)$/', $resolvedTarget, $match)) {
                        $skipped++;
                        $failed[] = $offer->domain.': невідомий край';

                        continue;
                    }
                    if (isset($match[1]) && ! ProxyServer::query()->whereKey((int) $match[1])->where('is_active', true)->exists()) {
                        $skipped++;
                        $failed[] = $offer->domain.': проксі не знайдено';

                        continue;
                    }
                    $meta = is_array($offer->infra_meta) ? $offer->infra_meta : [];
                    $alreadyProxy = ($meta['edge'] ?? '') === 'proxy'
                        && isset($match[1])
                        && (int) ($meta['edge_proxy_id'] ?? 0) === (int) $match[1];
                    $alreadyCloudflare = $resolvedTarget === 'cloudflare' && ($meta['edge'] ?? '') !== 'proxy';
                    if ($alreadyProxy || $alreadyCloudflare) {
                        $skipped++;
                        $failed[] = $offer->domain.': вже на цьому краї';

                        continue;
                    }
                    SwitchOfferEdgeJob::dispatch($offer->id, $resolvedTarget);
                    $queued++;
                } catch (\Throwable $e) {
                    $skipped++;
                    $failed[] = $offer->domain.': '.$e->getMessage();
                }

                continue;
            }

            if ($action === 'switch_cloudflare') {
                try {
                    if (str_starts_with($cloudflareTarget, 'spare:') && ! $authUser->isAdmin()) {
                        $skipped++;
                        $failed[] = $offer->domain.': запасний CF з пулу може перемикати лише адмін';

                        continue;
                    }
                    $settings = $offer->user?->settings;
                    if ($settings === null) {
                        $skipped++;
                        $failed[] = $offer->domain.': немає власника';

                        continue;
                    }
                    $resolved = $provisioner->resolveCloudflareSwitchTarget($settings, $cloudflareTarget);
                    $targetCreds = $resolved['creds'];
                    $currentAccountId = trim((string) ($offer->cloudflare_account_id ?? ''));
                    $targetAccountId = trim((string) ($targetCreds['account_id'] ?? ''));
                    $sameAccount = $currentAccountId !== ''
                        && $targetAccountId !== ''
                        && hash_equals($currentAccountId, $targetAccountId);
                    $onProxy = (($offer->infra_meta['edge'] ?? '') === 'proxy');

                    if ($sameAccount && $onProxy) {
                        SwitchOfferEdgeJob::dispatch($offer->id, 'cloudflare');
                        $queued++;

                        continue;
                    }

                    if ($sameAccount) {
                        $targetName = trim((string) ($targetCreds['name'] ?? ''));
                        $currentName = trim((string) ($offer->cloudflare_account_name ?? ''));
                        if ($targetName !== '' && $targetName !== $currentName) {
                            $offer->update(['cloudflare_account_name' => $targetName]);
                            $queued++;
                        } else {
                            $skipped++;
                            $failed[] = $offer->domain.': вже на цьому Cloudflare';
                        }

                        continue;
                    }

                    SwitchOfferCloudflareJob::dispatch($offer->id, $cloudflareTarget);
                    $queued++;
                } catch (\Throwable $e) {
                    $skipped++;
                    $failed[] = $offer->domain.': '.$e->getMessage();
                }

                continue;
            }

            try {
                RebindOfferDnsJob::dispatch($offer->id, $ip);
                $queued++;
            } catch (\Throwable $e) {
                $skipped++;
                $failed[] = $offer->domain.': '.$e->getMessage();
            }
        }

        $parts = [];

        if ($action === 'submit_gsc') {
            $parts[] = "Переіндексація в GSC у черзі: {$queued}";
        } elseif ($action === 'redeploy') {
            $parts[] = "Редеплой у черзі: {$queued}";
        } elseif ($action === 'switch_cloudflare') {
            $parts[] = 'Перехід на '.$this->cloudflareSwitchLabel($cloudflareTarget, $offers).' у черзі: '.$queued;
        } elseif ($action === 'switch_edge') {
            $parts[] = 'Перехід на '.$this->edgeSwitchLabel($edgeTarget).' у черзі: '.$queued;
        } else {
            $parts[] = "A-запис → {$ip} у черзі: {$queued}";
        }

        if ($skipped > 0) {
            $parts[] = "пропущено {$skipped}";
        }

        if ($failed !== []) {
            $parts[] = implode('; ', array_slice($failed, 0, 8));
        }

        $level = $queued > 0 ? ($failed === [] ? 'success' : 'warning') : 'warning';

        return redirect()
            ->back()
            ->with($level, implode(' · ', $parts));
    }

    /**
     * Human label for the bulk CF switch flash — the actual account name, not «власник/запасний».
     *
     * @param  \Illuminate\Support\Collection<int, Offer>  $offers
     */
    private function cloudflareSwitchLabel(string $target, $offers): string
    {
        $target = trim($target);
        if (preg_match('/^spare:(\d+)$/', $target, $match) === 1) {
            return CloudflareAccount::panelNameById((int) $match[1]) ?? ('spare:'.$match[1]);
        }

        $names = $offers
            ->map(function (Offer $offer) {
                $name = trim((string) ($offer->user?->settings?->cloudflare_account_name ?? ''));

                return $name !== '' ? $name : null;
            })
            ->filter()
            ->unique()
            ->values();

        if ($names->count() === 1) {
            return (string) $names->first();
        }

        return 'основний CF кожного офера';
    }

    private function edgeSwitchLabel(string $target): string
    {
        $target = trim($target);
        if ($target === 'proxy') {
            return 'пул проксі';
        }
        if (preg_match('/^proxy:(\d+)$/', $target, $match) === 1) {
            $proxy = ProxyServer::query()->find((int) $match[1]);

            return $proxy?->displayLabel() ?? ('проксі '.$match[1]);
        }

        return 'Cloudflare';
    }

    public function provision(
        Offer $offer,
        InfrastructureProvisioner $provisioner,
    ): RedirectResponse {
        $authUser = auth()->user();

        if (! $authUser->canManageOffer($offer)) {
            abort(403);
        }

        $wasDnsRecheck = $offer->dnsStatus() === 'pending' && $offer->infra_status === 'ready';

        $offer->update([
            'provision_infrastructure' => true,
            'infra_status' => $wasDnsRecheck ? 'ready' : 'pending',
            'infra_error' => null,
        ]);

        if ($wasDnsRecheck) {
            RecheckInfrastructureDnsJob::dispatchSync($offer->id);

            return redirect()
                ->back()
                ->with('success', "DNS для {$offer->domain} перевірено.");
        }

        $provisioner->enqueue($offer->fresh());

        return redirect()
            ->back()
            ->with('success', "Інфраструктура для {$offer->domain} запущена у фоні.");
    }

    public function update(
        UpdateOfferRequest $request,
        Offer $offer,
        OfferGenerator $generator,
        DeployService $deploy,
    ): RedirectResponse {
        $autoRedeploy = $request->boolean('auto_redeploy', true);

        try {
            $offer = $generator->updateSettings($offer, [
                'brand' => $request->string('brand')->toString(),
                'geo' => $request->string('geo')->toString(),
                'lang' => $request->string('lang')->toString(),
                'template' => $request->string('template')->toString(),
                'min_deposit' => $request->string('min_deposit')->toString(),
                'currency' => $request->string('currency')->toString(),
                'phone' => $request->string('phone')->toString(),
                'phone_countries' => $request->input('phone_countries', []),
                'vitals_enabled' => $request->boolean('vitals_enabled'),
            ]);
        } catch (\Throwable $e) {
            return redirect()
                ->back()
                ->withErrors(['edit' => $e->getMessage()]);
        }

        $message = 'Оффер оновлено.';

        if ($autoRedeploy) {
            try {
                $deploy->enqueueDeploy($offer->user, $offer->fresh());
                $message .= ' Деплой запущено у фоні.';
            } catch (\InvalidArgumentException|\RuntimeException $e) {
                $message .= ' Натисніть «Деплой», щоб застосувати на сервері. ('.$e->getMessage().')';
            }
        } else {
            $message .= ' Натисніть «Деплой», щоб застосувати на сервері.';
        }

        return redirect()
            ->back()
            ->with('success', $message);
    }

    public function updateIndexing(Offer $offer): RedirectResponse
    {
        $user = auth()->user();

        if (! $user->canManageOffer($offer)) {
            abort(403);
        }

        $submitted = request()->boolean('submitted_for_indexing');

        $offer->update([
            'submitted_for_indexing' => $submitted,
            'indexed_at' => $submitted ? ($offer->indexed_at ?? now()) : null,
            ...($submitted ? [] : [
                'google_index_status' => null,
                'google_indexed_at' => null,
                'google_index_checked_at' => null,
                'google_index_coverage' => null,
                'google_index_canonical' => null,
            ]),
        ]);

        return redirect()->back();
    }

    public function scanAvailability(Request $request): RedirectResponse
    {
        $user = auth()->user();

        if ($request->boolean('all')) {
            if (! $user->isAdmin()) {
                abort(403);
            }

            $count = Offer::query()->where('status', 'deployed')->count();

            if ($count === 0) {
                return redirect()
                    ->back()
                    ->with('warning', 'Немає задеплоєних оферів для перевірки.');
            }

            ScanDownOffersJob::dispatch(null, null, true);

            return redirect()
                ->back()
                ->with('success', "Перевірка всіх {$count} оферів у черзі. Кружечки оновляться самі.");
        }

        $count = $this->downOffersQuery($user)->count();

        if ($count === 0) {
            return redirect()
                ->back()
                ->with('warning', 'Немає червоних оферів для перевірки.');
        }

        ScanDownOffersJob::dispatch($user->canManageAllOffers() ? null : $user->id);

        return redirect()
            ->back()
            ->with('success', "Перевірка {$count} червоних у черзі. Кружечки оновляться самі.");
    }

    public function checkAvailability(Offer $offer, OfferAvailabilityProbe $probe): RedirectResponse
    {
        $this->authorizeOfferManagement($offer);

        @set_time_limit(30);

        $hadAbuse = $offer->cf_abuse_at !== null;
        $result = $probe->checkAndUpdate($offer, immediate: true);
        $status = $result['status'];

        $clearedAbuse = false;
        if ($hadAbuse && $status === 'ok') {
            $clearedAbuse = $offer->fresh()?->clearCloudflareAbuseMark() ?? false;
        }

        $message = match ($status) {
            'ok' => "{$offer->domain}: сайт відкривається",
            'down' => "{$offer->domain}: недоступний".($result['error'] ? ' — '.$result['error'] : ''),
            default => "{$offer->domain}: ще не підтверджено",
        };

        if ($clearedAbuse) {
            $message .= '. Позначку CF abuse знято.';
        }

        return redirect()
            ->back()
            ->with($status === 'ok' ? 'success' : 'warning', $message);
    }

    public function clearCfAbuse(Offer $offer): RedirectResponse
    {
        $this->authorizeOfferManagement($offer);

        if (! $offer->clearCloudflareAbuseMark()) {
            return redirect()
                ->back()
                ->with('warning', "{$offer->domain}: позначки CF abuse немає.");
        }

        return redirect()
            ->back()
            ->with('success', "{$offer->domain}: позначку CF abuse знято. Кружечок знову показує доступність.");
    }

    public function inspectIndex(Offer $offer, OfferGoogleIndexInspector $inspector): RedirectResponse
    {
        $this->authorizeOfferManagement($offer);

        @set_time_limit(120);

        try {
            $result = $inspector->inspect($offer->fresh() ?? $offer, true);
        } catch (\Throwable $e) {
            return redirect()
                ->back()
                ->with('error', "{$offer->domain}: ".$e->getMessage());
        }

        $coverage = trim((string) ($result['coverage'] ?? ''));
        $status = (string) ($result['status'] ?? '');
        $indexed = (bool) ($result['indexed'] ?? false);

        if ($indexed) {
            return redirect()
                ->back()
                ->with('success', $offer->domain.': Indexed'.($coverage !== '' ? ' · '.$coverage : ''));
        }

        $canonical = trim((string) ($result['canonical'] ?? ''));
        $message = match ($status) {
            OfferGoogleIndexInspector::STATUS_DUPLICATE => $canonical !== ''
                ? $offer->domain.': Google індексує '.$canonical.' замість цього'
                : $offer->domain.': Google вважає цей URL дублем',
            OfferGoogleIndexInspector::STATUS_UNKNOWN => $offer->domain.': Google ще не бачив цей URL',
            OfferGoogleIndexInspector::STATUS_NOT_INDEXED => $offer->domain.': прокраулено, ще не в індексі',
            OfferGoogleIndexInspector::STATUS_TIMEOUT => $offer->domain.': не в індексі за 7 днів',
            default => $offer->domain.': не вдалося перевірити',
        };

        if ($coverage !== '' && ! str_contains($message, $coverage)) {
            $message .= ' · '.$coverage;
        }

        return redirect()
            ->back()
            ->with($status === OfferGoogleIndexInspector::STATUS_ERROR ? 'error' : 'warning', $message);
    }

    public function submitGsc(Offer $offer, OfferGscSubmitter $gsc): RedirectResponse
    {
        @set_time_limit(120);
        $user = auth()->user();

        if (! $user->canManageOffer($offer)) {
            abort(403);
        }

        try {
            $result = $gsc->submit($offer->fresh() ?? $offer);
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            return redirect()
                ->back()
                ->with('error', "GSC {$offer->domain}: ".OfferGscSubmitter::publicErrorLabel($e->getMessage()));
        } catch (\Throwable $e) {
            return redirect()
                ->back()
                ->with('error', "GSC {$offer->domain}: ".OfferGscSubmitter::publicErrorLabel($e->getMessage()));
        }

        return redirect()
            ->back()
            ->with(
                'success',
                "GSC: {$offer->domain} додано в Search Console, sitemap відправлено ({$result['sitemap_url']}).",
            );
    }

    public function archiveIndex(DeployService $deploy, StaleDeadOfferService $staleDead): Response
    {
        $user = auth()->user();
        $today = now();
        $filters = $this->indexFilters($user);
        $baseQuery = $this->offerScopeQuery($user, archived: true);

        $query = clone $baseQuery;
        $this->applyOfferFilters($query, $filters, $today, 'archived_at');

        $offers = $query
            ->paginate($filters['per_page'], ['*'], 'page', $filters['page'])
            ->withQueryString()
            ->through(fn (Offer $offer) => $offer->toPanelArray());

        return Inertia::render('Panel/Offers/Archive', [
            'offers' => $offers,
            'filters' => $filters,
            'filterOptions' => [
                'geos' => (clone $baseQuery)->reorder()->distinct()->orderBy('geo')->pluck('geo')->values()->all(),
                'langs' => (clone $baseQuery)->reorder()->distinct()->orderBy('lang')->pluck('lang')->values()->all(),
                'templates' => (clone $baseQuery)->reorder()->whereNotNull('template')->where('template', '!=', '')->distinct()->orderBy('template')->pluck('template')->values()->all(),
                'panels' => (clone $baseQuery)->reorder()->whereNotNull('deploy_panel_name')->where('deploy_panel_name', '!=', '')->distinct()->orderBy('deploy_panel_name')->pluck('deploy_panel_name')->values()->all(),
                'proxies' => $this->proxyFilterOptions(),
            ],
            'createdCounts' => $this->createdCounts($baseQuery, $today, 'archived_at'),
            'perPageOptions' => self::PER_PAGE_OPTIONS,
            'showUserColumn' => $user->canSeeAllOffers(),
            'users' => $user->canSeeAllOffers()
                ? User::query()->orderBy('name')->get(['id', 'name', 'email'])
                : [],
            'dateFilters' => [
                'today' => $today->toDateString(),
                'yesterday' => $today->copy()->subDay()->toDateString(),
                'weekStart' => $today->copy()->startOfWeek()->toDateString(),
                'monthStart' => $today->copy()->startOfMonth()->toDateString(),
            ],
            'staleDeadHint' => $staleDead->hintFor($user),
            'canManageAllOffers' => $user->canManageAllOffers(),
            'geoPresets' => config('offerra.geo_presets'),
            'templates' => app(TemplateCatalog::class)->forPicker(),
            'brandTemplateUsage' => $this->brandTemplateUsage($user),
        ]);
    }

    /**
     * Live offers that still have an unarchived Cloudflare abuse report.
     */
    private function abuseOffersQuery(): Builder
    {
        return Offer::query()
            ->whereNotIn('status', ['archived', 'archiving', 'purging', 'teardown_failed'])
            ->whereNotNull('cf_abuse_at');
    }

    public function archiveCfAbuse(OfferTeardownService $teardown): RedirectResponse
    {
        $user = auth()->user();
        if (! $user?->isAdmin()) {
            abort(403);
        }

        $offers = $this->abuseOffersQuery()->orderBy('id')->get();
        if ($offers->isEmpty()) {
            return redirect()
                ->back()
                ->with('warning', 'Немає оферів з Cloudflare abuse для архівації.');
        }

        $queued = 0;
        foreach ($offers as $offer) {
            try {
                $teardown->enqueueArchive($offer, $user, Offer::ARCHIVE_REASON_CF_ABUSE);
                $queued++;
            } catch (\Throwable $e) {
                if (str_contains($e->getMessage(), 'вже архівується') || str_contains($e->getMessage(), 'в архіві')) {
                    continue;
                }
            }
        }

        if ($queued === 0) {
            return redirect()
                ->back()
                ->with('warning', 'Немає оферів з Cloudflare abuse для архівації.');
        }

        return redirect()
            ->back()
            ->with('success', "Архівація {$queued} оферів з Cloudflare abuse у черзі.");
    }

    public function archiveStaleDead(StaleDeadOfferService $staleDead): RedirectResponse
    {
        $enqueued = $staleDead->archiveAllFor(auth()->user());

        if ($enqueued === 0) {
            return redirect()
                ->back()
                ->with('success', 'Немає оферів для архівації за цими критеріями.');
        }

        return redirect()
            ->back()
            ->with('success', "Поставлено в чергу архіву: {$enqueued}.");
    }

    public function archive(Offer $offer, OfferTeardownService $teardown): RedirectResponse
    {
        if (! auth()->user()?->canArchiveOffer($offer)) {
            abort(403);
        }

        try {
            $teardown->enqueueArchive($offer, auth()->user());
        } catch (\Throwable $e) {
            return redirect()
                ->back()
                ->withErrors(['archive' => $e->getMessage()]);
        }

        return redirect()
            ->back()
            ->with('success', "Архівація запущена: {$offer->domain}. Origin і Cloudflare будуть прибрані, домен лишиться в Dynadot.");
    }

    public function destroy(Offer $offer, OfferTeardownService $teardown): RedirectResponse
    {
        $this->authorizeOfferManagement($offer);

        $domain = $offer->domain;
        $fromArchive = in_array($offer->status, ['archived', 'teardown_failed'], true);

        try {
            if ($fromArchive) {
                $teardown->deleteFromArchive($offer);
            } else {
                $teardown->enqueuePurge($offer, auth()->user());
            }
        } catch (\Throwable $e) {
            return redirect()
                ->back()
                ->withErrors(['delete' => $e->getMessage()]);
        }

        if ($fromArchive) {
            return redirect()
                ->back()
                ->with('success', "Офер {$domain} видалено з бази. Відновити не вийде.");
        }

        return redirect()
            ->back()
            ->with('success', "Видалення запущено: {$domain}. Офер зникне після зняття з origin і Cloudflare. Відновити не вийде.");
    }

    public function retryArchive(Offer $offer, OfferTeardownService $teardown): RedirectResponse
    {
        if (! auth()->user()?->canArchiveOffer($offer)) {
            abort(403);
        }

        if ($offer->status !== 'teardown_failed') {
            return redirect()->back()->withErrors(['archive' => 'Повтор доступний лише для офферів з помилкою архівації.']);
        }

        try {
            $teardown->enqueueArchive($offer->fresh(), auth()->user());
        } catch (\Throwable $e) {
            return redirect()
                ->back()
                ->withErrors(['archive' => $e->getMessage()]);
        }

        return redirect()
            ->back()
            ->with('success', "Повтор архівації: {$offer->domain}.");
    }

    public function restore(RestoreOfferRequest $request, Offer $offer, OfferRestoreService $restore): RedirectResponse
    {
        try {
            $restored = $restore->restore($offer->fresh(), $request->user(), $request->restoreChoices());
        } catch (\Throwable $e) {
            return redirect()
                ->back()
                ->withErrors(['archive' => $e->getMessage()]);
        }

        $message = "Оффер повернуто з архіву: {$restored->domain}. Інфраструктура й деплой запущені у фоні.";

        return redirect()
            ->back()
            ->with('success', $message);
    }

    private function generateErrorMessage(\Throwable $e): string
    {
        $message = $e->getMessage();

        if ($e instanceof UniqueConstraintViolationException
            || str_contains($message, 'offers_folder_unique')
            || str_contains($message, 'duplicate key value')
        ) {
            return 'Оффер з такою папкою вже існує. Спробуйте створити ще раз — буде підібрано унікальну назву.';
        }

        return $message;
    }

    private function authorizeOfferManagement(Offer $offer): void
    {
        $user = auth()->user();

        if (! $user->canManageOffer($offer)) {
            abort(403);
        }
    }

    private function authorizeZipDownload(): void
    {
        if (! auth()->user()?->canDownloadOfferZip()) {
            abort(403);
        }
    }
}
