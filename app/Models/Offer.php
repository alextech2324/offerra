<?php

namespace App\Models;

use App\Services\OfferGoogleIndexInspector;
use App\Services\TemplateCatalog;
use App\Support\DomainRegistrar;
use App\Support\InfrastructureOptions;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Offer extends Model
{
    public const ARCHIVE_REASON_MANUAL = 'manual';

    public const ARCHIVE_REASON_STALE_DEAD = 'stale_dead';

    public const ARCHIVE_REASON_CF_ABUSE = 'cf_abuse';

    protected $fillable = [
        'user_id',
        'folder',
        'brand',
        'domain',
        'geo',
        'lang',
        'phone',
        'phone_countries',
        'min_deposit',
        'currency',
        'template',
        'status',
        'deploy_panel_name',
        'cloudflare_account_name',
        'dynadot_account_name',
        'cloudflare_api_token',
        'cloudflare_account_id',
        'dynadot_api_key',
        'dynadot_contact_id',
        'dynadot_sandbox',
        'registrar',
        'namesilo_api_key',
        'namesilo_account_name',
        'remote_path',
        'deployed_at',
        'deploy_error',
        'archived_at',
        'archived_by',
        'archive_reason',
        'teardown_meta',
        'submitted_for_indexing',
        'indexed_at',
        'google_index_status',
        'google_indexed_at',
        'google_index_checked_at',
        'google_index_coverage',
        'google_index_canonical',
        'verification_filename',
        'vitals_enabled',
        'from_search_team',
        'provision_infrastructure',
        'infra_status',
        'infra_error',
        'infra_meta',
        'availability_status',
        'availability_checked_at',
        'availability_error',
        'availability_fail_streak',
        'cf_abuse_at',
        'cf_abuse_reporter',
        'registrar_hold',
        'registrar_unverified',
        'registrar_disabled',
        'registrar_checked_at',
    ];

    protected function casts(): array
    {
        return [
            'deployed_at' => 'datetime',
            'archived_at' => 'datetime',
            'submitted_for_indexing' => 'boolean',
            'indexed_at' => 'datetime',
            'google_indexed_at' => 'datetime',
            'google_index_checked_at' => 'datetime',
            'availability_checked_at' => 'datetime',
            'availability_fail_streak' => 'integer',
            'cf_abuse_at' => 'datetime',
            'registrar_hold' => 'boolean',
            'registrar_unverified' => 'boolean',
            'registrar_disabled' => 'boolean',
            'registrar_checked_at' => 'datetime',
            'provision_infrastructure' => 'boolean',
            'vitals_enabled' => 'boolean',
            'from_search_team' => 'boolean',
            'dynadot_sandbox' => 'boolean',
            'cloudflare_api_token' => 'encrypted',
            'dynadot_api_key' => 'encrypted',
            'namesilo_api_key' => 'encrypted',
            'infra_meta' => 'array',
            'teardown_meta' => 'array',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function stats(): HasOne
    {
        return $this->hasOne(OfferStat::class);
    }

    public function archivedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'archived_by');
    }

    /**
     * Ensure a stats row exists (for postbacks / clicks later).
     */
    public function ensureStats(): OfferStat
    {
        return $this->stats()->firstOrCreate(
            ['offer_id' => $this->id],
            [
                'clicks_geo_count' => 0,
                'leads_count' => 0,
                'deposits_count' => 0,
                'is_protected' => false,
            ],
        );
    }

    public function isArchived(): bool
    {
        return $this->status === 'archived';
    }

    public function isArchiving(): bool
    {
        return $this->status === 'archiving';
    }

    public function isPurging(): bool
    {
        return $this->status === 'purging';
    }

    /**
     * @return list<string>
     */
    public function phoneCountriesList(): array
    {
        $raw = $this->phone_countries ?: $this->phone;

        if (! $raw) {
            return [];
        }

        return array_values(array_unique(array_filter(array_map(
            static fn (string $code) => strtolower(trim($code)),
            explode(',', strtolower((string) $raw)),
        ), static fn (string $code) => strlen($code) === 2 && ctype_alpha($code))));
    }

    /**
     * Panel hint for Dynadot hold / WHOIS verification.
     * whois | hold | disabled | null (unverified-but-still-live is banner-only)
     */
    public function registrarAlert(): ?string
    {
        if ($this->registrar_disabled) {
            return 'disabled';
        }

        if ($this->registrar_hold && $this->registrar_unverified) {
            return 'whois';
        }

        if ($this->registrar_hold) {
            return 'hold';
        }

        return null;
    }

    /**
     * DNS propagation state for the offers table.
     * na | skipped | waiting | pending | ready | hold
     */
    public function dnsStatus(): string
    {
        if (($this->registrar_hold || $this->registrar_disabled)
            && ($this->status === null || $this->status === 'deployed')
        ) {
            return 'hold';
        }

        $meta = is_array($this->infra_meta) ? $this->infra_meta : [];
        $dns = $meta['dns'] ?? null;

        // Registrar NS cutover (CF slot switch): keep the orange wait until
        // public NS actually match. dns_via=records means they already do —
        // leftover Dynadot API errors must not keep the row orange forever.
        if (($meta['dynadot_ns'] ?? '') === 'pending' && $this->provision_infrastructure) {
            if (($meta['dns_via'] ?? '') !== 'records') {
                return 'pending';
            }
        }

        if ($dns === 'done') {
            // Stale "dns=done" after a CF switch that deleted the old zone
            // before registrar NS moved — recheck must retry set_ns.
            if ($this->provision_infrastructure
                && $this->availability_status === 'down'
                && is_string($this->availability_error)
                && (
                    str_starts_with($this->availability_error, 'No A record')
                    || str_starts_with($this->availability_error, 'NXDOMAIN')
                    || (
                        str_contains($this->availability_error, 'phishing')
                        && is_array($this->infra_meta)
                        && ($this->infra_meta['edge'] ?? '') === 'proxy'
                    )
                )
            ) {
                return 'pending';
            }

            return 'ready';
        }

        if (! $this->provision_infrastructure) {
            return 'na';
        }

        $options = InfrastructureOptions::forOffer($this);

        if (! InfrastructureOptions::needsDnsWait($options)) {
            return 'skipped';
        }

        if ($dns === 'pending' || $this->infra_status === 'ready') {
            return 'pending';
        }

        return 'waiting';
    }

    public function boundEdgeIpv4(): ?string
    {
        $ip = trim((string) (is_array($this->infra_meta) ? ($this->infra_meta['edge_ip'] ?? '') : ''));

        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ?: null;
    }

    public function needsProxySslRetry(): bool
    {
        if (! $this->provision_infrastructure) {
            return false;
        }

        if (in_array($this->status, ['archived', 'archiving', 'purging', 'teardown_failed'], true)) {
            return false;
        }

        $meta = is_array($this->infra_meta) ? $this->infra_meta : [];
        if (($meta['edge'] ?? '') !== 'proxy') {
            return false;
        }

        if ((int) ($meta['edge_proxy_id'] ?? 0) < 1) {
            return false;
        }

        if (($meta['ssl'] ?? '') !== 'done') {
            return true;
        }

        // CF-era ssl=done leftover, or a bind that claimed cert=1 while nginx
        // still has only :80 — probe sees TLS/unrecognized name, keep retrying.
        $err = strtolower((string) $this->availability_error);

        return $this->availability_status === 'down'
            && (str_contains($err, 'tls')
                || str_contains($err, 'ssl')
                || str_contains($err, 'unrecognized'));
    }

    /**
     * @return array{edge: string, edge_ip: ?string, edge_label: string, edge_proxy_id: ?int}
     */
    private function panelEdgeFields(): array
    {
        $meta = is_array($this->infra_meta) ? $this->infra_meta : [];
        $edge = (string) ($meta['edge'] ?? '');
        $ip = $this->boundEdgeIpv4();
        $proxyId = (int) ($meta['edge_proxy_id'] ?? 0);

        if ($edge === 'proxy') {
            $label = $ip ?? 'проксі';
            if ($proxyId > 0) {
                $named = ProxyServer::query()->find($proxyId)?->displayLabel();
                if (is_string($named) && $named !== '') {
                    $label = $named;
                }
            }

            return [
                'edge' => 'proxy',
                'edge_ip' => $ip,
                'edge_label' => $label,
                'edge_proxy_id' => $proxyId > 0 ? $proxyId : null,
            ];
        }

        return [
            'edge' => $edge !== '' ? $edge : 'cloudflare',
            'edge_ip' => $ip,
            'edge_label' => '—',
            'edge_proxy_id' => null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toPanelArray(): array
    {
        $templateLabel = app(TemplateCatalog::class)->label($this->template);

        return [
            'id' => $this->id,
            'user_id' => $this->user_id,
            'user_name' => $this->user?->name,
            'user_email' => $this->user?->email,
            'folder' => $this->folder,
            'brand' => $this->brand,
            'domain' => $this->domain,
            'geo' => $this->geo,
            'lang' => $this->lang,
            'phone' => strtolower((string) ($this->phone ?? '')),
            'phone_countries' => $this->phoneCountriesList(),
            'min_deposit' => $this->min_deposit ?: '250',
            'currency' => strtoupper((string) ($this->currency ?: 'EUR')),
            'template' => $templateLabel,
            'template_id' => $this->template,
            'vitals_enabled' => (bool) $this->vitals_enabled,
            'status' => $this->status,
            'deploy_panel' => $this->deploy_panel_name,
            'cloudflare_account' => $this->panelCloudflareAccountName(),
            'cloudflare_slot' => $this->cloudflareSlotForPanel(),
            'cloudflare_pool_id' => $this->panelCloudflarePoolId(),
            'cloudflare_account_id' => $this->panelCloudflareAccountId(),
            'cloudflare_tried' => $this->panelCloudflareTried(),
            ...$this->panelEdgeFields(),
            ...$this->ownerCloudflarePanelFields(),
            'dynadot_account' => $this->panelRegistrarAccountName(),
            'deployed_at' => $this->deployed_at?->timezone('Europe/Kyiv')->format('Y-m-d H:i'),
            'deploy_error' => $this->deploy_error,
            'archived_at' => $this->archived_at?->timezone('Europe/Kyiv')->format('Y-m-d H:i'),
            'archive_reason' => $this->archive_reason ?: self::ARCHIVE_REASON_MANUAL,
            'archive_reason_label' => $this->archiveReasonLabel(),
            'teardown_meta' => $this->teardown_meta ?? [],
            'submitted_for_indexing' => $this->submitted_for_indexing,
            'indexed_at' => $this->indexed_at?->timezone('Europe/Kyiv')->format('Y-m-d H:i'),
            'google_index_status' => (string) ($this->google_index_status ?? ''),
            'google_index_miss' => OfferGoogleIndexInspector::isMiss($this),
            'google_indexed' => (bool) $this->google_indexed_at,
            'google_indexed_at' => $this->google_indexed_at?->timezone('Europe/Kyiv')->format('Y-m-d H:i'),
            'google_index_checked_at' => $this->google_index_checked_at?->timezone('Europe/Kyiv')->format('Y-m-d H:i'),
            'google_index_coverage' => $this->google_index_coverage,
            'google_index_canonical' => $this->google_index_canonical,
            'date' => $this->created_at?->format('Y-m-d'),
            'provision_infrastructure' => (bool) $this->provision_infrastructure,
            'infra_status' => $this->infra_status,
            'infra_error' => $this->infra_status === 'failed' ? $this->infra_error : null,
            'dns_status' => $this->dnsStatus(),
            'dns_error' => is_array($this->infra_meta) ? ($this->infra_meta['dns_error'] ?? null) : null,
            'registrar_alert' => $this->status === 'deployed' ? $this->registrarAlert() : null,
            'registrar_hold' => $this->status === 'deployed' && (bool) $this->registrar_hold,
            'registrar_unverified' => $this->status === 'deployed' && (bool) $this->registrar_unverified,
            'gsc_status' => is_array($this->infra_meta)
                ? (string) (($this->infra_meta['gsc']['status'] ?? '') ?: '')
                : '',
            'gsc_error' => is_array($this->infra_meta) ? ($this->infra_meta['gsc_error'] ?? null) : null,
            'gsc_ready' => $this->gscReadyForPanel(),
            'availability_status' => in_array($this->availability_status, ['ok', 'down'], true)
                ? $this->availability_status
                : 'unchecked',
            'availability_checked_at' => $this->availability_checked_at
                ?->timezone('Europe/Kyiv')
                ->format('Y-m-d H:i'),
            'availability_error' => $this->availability_error,
            'cf_abuse' => $this->cf_abuse_at !== null,
            'cf_abuse_reporter' => $this->cfAbuseReporterLabel(),
            'cf_abuse_kind' => $this->cfAbuseReporterKind(),
            'infra_meta' => $this->infra_meta ?? [],
        ];
    }

    private function gscReadyForPanel(): bool
    {
        if (! $this->provision_infrastructure || $this->status !== 'deployed') {
            return false;
        }

        $meta = is_array($this->infra_meta) ? $this->infra_meta : [];
        if (($meta['dns'] ?? null) !== 'done') {
            return false;
        }

        $this->loadMissing('user.settings');
        $settings = $this->user?->settings;
        if (! $settings) {
            return false;
        }

        return $settings->hasGoogleOAuth()
            && filled($settings->gsc_verification_filename)
            && filled(config('services.google.client_id'));
    }

    /**
     * Owner Cloudflare slot labels for bulk "CF акаунт" (no secrets).
     *
     * @return array{
     *     owner_cf_primary_name: string,
     *     owner_cf_primary_account_id: ?string,
     *     owner_has_cf_primary: bool
     * }
     */
    private function ownerCloudflarePanelFields(): array
    {
        $this->loadMissing('user.settings');
        $settings = $this->user?->settings;

        $primary = trim((string) ($settings?->cloudflare_account_name ?? ''));
        $primaryId = trim((string) ($settings?->cloudflare_account_id ?? ''));

        return [
            'owner_cf_primary_name' => $primary !== '' ? $primary : 'Основний CF',
            'owner_cf_primary_account_id' => $primaryId !== '' ? $primaryId : null,
            'owner_has_cf_primary' => (bool) $settings?->hasCloudflareSlot('primary'),
        ];
    }

    /**
     * Keep a short list of Cloudflare accounts this offer already sat on,
     * so the panel can show “already tried” instead of only «запасний».
     *
     * @param  array<string, mixed>  $meta
     * @return array<string, mixed>
     */
    public static function rememberCloudflareTried(
        array $meta,
        string $name,
        string $accountId,
        ?int $poolId,
        string $slot,
    ): array {
        $name = trim($name);
        $accountId = trim($accountId);
        $poolId = $poolId !== null && $poolId > 0 ? $poolId : null;
        $slot = trim($slot);

        if ($name === '' && $accountId === '' && $poolId === null) {
            return $meta;
        }

        $history = is_array($meta['cloudflare_tried'] ?? null) ? $meta['cloudflare_tried'] : [];
        $history = array_values(array_filter($history, function ($row) use ($accountId, $poolId, $name): bool {
            if (! is_array($row)) {
                return false;
            }

            $rowId = trim((string) ($row['account_id'] ?? ''));
            $rowPool = (int) ($row['pool_id'] ?? 0);
            $rowName = trim((string) ($row['name'] ?? ''));

            if ($accountId !== '' && $rowId !== '' && $rowId === $accountId) {
                return false;
            }

            if ($poolId !== null && $rowPool === $poolId) {
                return false;
            }

            if ($accountId === '' && $poolId === null && $name !== '' && strcasecmp($rowName, $name) === 0) {
                return false;
            }

            return true;
        }));

        $entry = array_filter([
            'name' => $name !== '' ? $name : null,
            'account_id' => $accountId !== '' ? $accountId : null,
            'pool_id' => $poolId,
            'slot' => $slot !== '' ? $slot : null,
        ], static fn ($value) => $value !== null && $value !== '');

        $history[] = $entry;
        $meta['cloudflare_tried'] = array_slice($history, -12);

        return $meta;
    }

    private function panelCloudflarePoolId(): ?int
    {
        $meta = is_array($this->infra_meta) ? $this->infra_meta : [];
        $poolId = (int) ($meta['cloudflare_pool_id'] ?? 0);

        return $poolId > 0 ? $poolId : null;
    }

    private function panelCloudflareAccountId(): ?string
    {
        $id = trim((string) ($this->cloudflare_account_id ?? ''));

        return $id !== '' ? $id : null;
    }

    /**
     * @return list<array{name: string, account_id: ?string, pool_id: ?int}>
     */
    private function panelCloudflareTried(): array
    {
        $meta = is_array($this->infra_meta) ? $this->infra_meta : [];
        $rows = is_array($meta['cloudflare_tried'] ?? null) ? $meta['cloudflare_tried'] : [];

        $oldPoolId = (int) ($meta['cloudflare_old_pool_id'] ?? 0);
        $oldSlot = (string) ($meta['cloudflare_old_slot'] ?? '');
        if ($oldPoolId > 0 || in_array($oldSlot, ['backup', 'spare', 'primary'], true)) {
            $rows[] = [
                'name' => CloudflareAccount::panelNameById($oldPoolId) ?? '',
                'account_id' => '',
                'pool_id' => $oldPoolId > 0 ? $oldPoolId : null,
                'slot' => $oldSlot,
            ];
        }

        $currentAccountId = trim((string) ($this->cloudflare_account_id ?? ''));
        $currentPoolId = (int) ($meta['cloudflare_pool_id'] ?? 0);
        $currentName = mb_strtolower((string) ($this->panelCloudflareAccountName() ?? ''));

        $out = [];
        $seen = [];

        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }

            $poolId = (int) ($row['pool_id'] ?? 0);
            $accountId = trim((string) ($row['account_id'] ?? ''));
            $name = trim((string) ($row['name'] ?? ''));
            if ($name === '' && $poolId > 0) {
                $name = CloudflareAccount::panelNameById($poolId) ?? '';
            }
            if ($name === '' && $accountId !== '') {
                $name = CloudflareAccount::panelNameByAccountId($accountId) ?? '';
            }
            if ($name === '') {
                continue;
            }

            if ($currentPoolId > 0 && $poolId === $currentPoolId) {
                continue;
            }
            if ($currentAccountId !== '' && $accountId !== '' && $accountId === $currentAccountId) {
                continue;
            }
            if ($currentName !== '' && mb_strtolower($name) === $currentName) {
                continue;
            }

            $key = $accountId !== ''
                ? 'a:'.$accountId
                : ($poolId > 0 ? 'p:'.$poolId : 'n:'.mb_strtolower($name));
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;

            $out[] = [
                'name' => $name,
                'account_id' => $accountId !== '' ? $accountId : null,
                'pool_id' => $poolId > 0 ? $poolId : null,
            ];
        }

        return $out;
    }

    private function panelCloudflareAccountName(): ?string
    {
        $meta = is_array($this->infra_meta) ? $this->infra_meta : [];
        $slot = $this->cloudflareSlotForPanel();
        $poolId = (int) ($meta['cloudflare_pool_id'] ?? 0);

        if ($slot === 'spare' && $poolId > 0) {
            $fromPool = CloudflareAccount::panelNameById($poolId);
            if ($fromPool !== null) {
                return $fromPool;
            }
        }

        $accountId = trim((string) ($this->cloudflare_account_id ?? ''));
        if ($accountId !== '') {
            $fromAccount = CloudflareAccount::panelNameByAccountId($accountId);
            if ($fromAccount !== null) {
                return $fromAccount;
            }
        }

        $stored = trim((string) ($this->cloudflare_account_name ?? ''));
        if ($stored !== '') {
            return $stored;
        }

        $this->loadMissing('user.settings');
        $settings = $this->user?->settings;
        if ($slot === 'backup') {
            $backup = trim((string) ($settings?->cloudflare_backup_account_name ?? ''));
            if ($backup !== '') {
                return $backup;
            }
        }

        $fallback = trim((string) ($settings?->cloudflare_account_name ?? ''));

        return $fallback !== '' ? $fallback : null;
    }

    private function panelRegistrarAccountName(): ?string
    {
        $registrar = DomainRegistrar::normalize($this->registrar ?? null);

        if ($registrar === DomainRegistrar::NAMESILO) {
            $name = trim((string) ($this->namesilo_account_name ?? ''));
            if ($name === '') {
                $this->loadMissing('user.settings');
                $name = trim((string) ($this->user?->settings?->namesilo_account_name ?? ''));
            }

            return $name !== '' ? 'NameSilo ('.$name.')' : 'NameSilo';
        }

        $name = trim((string) ($this->dynadot_account_name ?? ''));
        if ($name === '') {
            $this->loadMissing('user.settings');
            $name = trim((string) ($this->user?->settings?->dynadot_account_name ?? ''));
        }
        if ($name !== '') {
            return $name;
        }

        $this->loadMissing('user.settings');
        if (filled($this->dynadot_api_key) || filled($this->user?->settings?->dynadot_api_key)) {
            return 'Dynadot';
        }

        return null;
    }

    private function cloudflareSlotForPanel(): string
    {
        $slot = (string) (is_array($this->infra_meta) ? ($this->infra_meta['cloudflare_slot'] ?? '') : '');

        return in_array($slot, ['backup', 'spare'], true) ? $slot : 'primary';
    }

    public function archiveReasonLabel(): string
    {
        return match ($this->archive_reason) {
            self::ARCHIVE_REASON_STALE_DEAD => 'Мертвий',
            self::ARCHIVE_REASON_CF_ABUSE => $this->cfAbuseArchiveLabel(),
            default => 'Вручну',
        };
    }

    public function clearCloudflareAbuseMark(): bool
    {
        if ($this->cf_abuse_at === null && $this->cf_abuse_reporter === null) {
            return false;
        }

        $this->forceFill([
            'cf_abuse_at' => null,
            'cf_abuse_reporter' => null,
        ])->save();

        return true;
    }

    public function cfAbuseReporterLabel(): ?string
    {
        $label = trim((string) ($this->cf_abuse_reporter ?? ''));

        return $label !== '' ? $label : null;
    }

    public function cfAbuseReporterKind(): ?string
    {
        if ($this->cf_abuse_at === null && $this->archive_reason !== self::ARCHIVE_REASON_CF_ABUSE) {
            return null;
        }

        $label = $this->cfAbuseReporterLabel();
        if ($label === null || $label === 'анонім') {
            return 'anonymous';
        }

        return 'company';
    }

    private function cfAbuseArchiveLabel(): string
    {
        $label = $this->cfAbuseReporterLabel();
        if ($this->cfAbuseReporterKind() === 'company' && $label) {
            return 'CF abuse · компанія · '.$label;
        }

        return $label ? 'CF abuse · '.$label : 'CF abuse';
    }

}
