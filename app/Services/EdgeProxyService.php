<?php

namespace App\Services;

use App\Models\CloudflareAccount;
use App\Models\Offer;
use App\Models\ProxyServer;
use App\Models\UserSetting;
use App\Support\CloudflareZoneCutover;
use App\Support\DomainRegistrar;
use App\Support\OriginSsh;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class EdgeProxyService
{
    public function __construct(
        private readonly CloudflareClient $cloudflare,
        private readonly OriginHostService $origin,
        private readonly OriginSsh $ssh,
        private readonly DynadotClient $dynadot,
        private readonly DomainRegistrarGateway $registrars,
    ) {}

    /**
     * Put the offer behind the proxy: LE cert, nginx vhost, public A → proxy IP.
     * Prefers a grey Cloudflare zone; if CF refuses the domain, Dynadot hosts DNS.
     */
    public function attach(Offer $offer, ProxyServer $proxy): void
    {
        $offer->loadMissing('user.settings');
        $settings = $offer->user?->settings;
        if ($settings === null) {
            throw new RuntimeException('Немає налаштувань користувача.');
        }

        $domain = $this->normalizedDomain($offer);
        $originIp = $this->origin->originIpForOffer($offer, $settings);
        $cf = $this->cloudflareSettingsFor($offer, $settings);
        $token = CloudflareClient::normalizeApiToken((string) $cf->cloudflare_api_token);
        $dyn = $this->registrarSettingsFor($offer, $settings);

        $meta = is_array($offer->infra_meta) ? $offer->infra_meta : [];
        $meta = Offer::rememberCloudflareTried(
            $meta,
            trim((string) ($offer->cloudflare_account_name ?? '')),
            trim((string) ($offer->cloudflare_account_id ?? '')),
            isset($meta['cloudflare_pool_id']) ? (int) $meta['cloudflare_pool_id'] : null,
            CloudflareZoneCutover::slotFromMeta($meta),
        );
        $zoneId = trim((string) ($meta['cloudflare_zone_id'] ?? ''));
        $nameservers = is_array($meta['nameservers'] ?? null) ? $meta['nameservers'] : [];
        $useCloudflare = ($meta['dns_provider'] ?? '') !== 'dynadot'
            && ($meta['cloudflare'] ?? '') !== 'blocked'
            && $token !== ''
            && trim((string) $cf->cloudflare_account_id) !== '';

        if ($useCloudflare && $zoneId !== '') {
            $owned = null;
            try {
                $owned = $this->cloudflare->findZone($cf, $domain);
            } catch (\Throwable) {
            }
            $ownedId = trim((string) ($owned['zone_id'] ?? ''));
            if ($ownedId === '') {
                $zoneId = '';
                unset($meta['cloudflare_zone_id']);
            } elseif ($ownedId !== $zoneId) {
                $zoneId = $ownedId;
                $nameservers = is_array($owned['nameservers'] ?? null) ? $owned['nameservers'] : $nameservers;
                $meta['cloudflare_zone_id'] = $zoneId;
                $meta['nameservers'] = $nameservers;
            } elseif ($nameservers === [] && is_array($owned['nameservers'] ?? null)) {
                $nameservers = $owned['nameservers'];
                $meta['nameservers'] = $nameservers;
            }
        }

        if ($useCloudflare && $zoneId === '') {
            try {
                $zone = $this->cloudflare->ensureZone($cf, $domain);
                $zoneId = trim((string) ($zone['zone_id'] ?? ''));
                $nameservers = is_array($zone['nameservers'] ?? null) ? $zone['nameservers'] : [];
                if ($zoneId === '') {
                    throw new RuntimeException('Cloudflare не повернув zone id для '.$domain);
                }
                $meta['cloudflare'] = 'done';
                $meta['cloudflare_zone_id'] = $zoneId;
                $meta['nameservers'] = $nameservers;
                unset($meta['dns_provider']);
                $offer->forceFill(['infra_meta' => $meta])->save();
            } catch (\Throwable $e) {
                if (! CloudflareClient::isDomainBlockedOnAllAccounts($e->getMessage())) {
                    throw $e;
                }
                $useCloudflare = false;
                $zoneId = '';
                $meta['cloudflare'] = 'blocked';
                $meta['dns_provider'] = 'dynadot';
                unset($meta['cloudflare_zone_id']);
            }
        }

        if ($useCloudflare && $zoneId !== '') {
            $this->cloudflare->setRootARecords($cf, $zoneId, $domain, $proxy->host, false);
            $this->greyProxyOnOtherOwnedZones($offer, $settings, $cf, $zoneId, $domain, $proxy->host);

            if ($nameservers !== []) {
                try {
                    $this->registrars->setNameservers($dyn, $domain, $nameservers, $offer);
                    $meta['dynadot_ns'] = 'done';
                    unset($meta['dynadot_ns_error']);
                } catch (\Throwable $e) {
                    $meta['dynadot_ns'] = 'pending';
                    $meta['dynadot_ns_error'] = $e->getMessage();
                }
            }
        } else {
            if (DomainRegistrar::normalize($offer->registrar ?? null) === DomainRegistrar::NAMESILO) {
                throw new RuntimeException(
                    'NameSilo: потрібна зона Cloudflare. Hosted DNS цього реєстратора панель не ставить.',
                );
            }
            $this->publishViaDynadotDns($dyn, $domain, $proxy->host, $meta);
        }

        $previousProxy = $this->proxyFromMeta($meta);

        $cfIni = ($useCloudflare && $token !== '') ? $token : null;
        try {
            $hasCert = $this->bindOnProxy($proxy, $domain, $originIp, $cfIni);
            if ($hasCert) {
                $meta['ssl'] = 'done';
                unset($meta['ssl_error'], $meta['ssl_retry_at']);
            } else {
                $meta['ssl'] = 'pending';
                $meta['ssl_retry_at'] = time();
            }
        } catch (\Throwable $e) {
            $meta['ssl'] = 'pending';
            $meta['ssl_error'] = $e->getMessage();
            $meta['ssl_retry_at'] = time();
            try {
                $this->bindOnProxy($proxy, $domain, $originIp, null);
            } catch (\Throwable $http) {
                $meta['ssl_error'] = $e->getMessage().' | http-bind: '.$http->getMessage();
            }
        }

        if ($previousProxy !== null && (int) $previousProxy->id !== (int) $proxy->id) {
            try {
                $this->unbindOnProxy($previousProxy, $domain);
            } catch (\Throwable) {
            }
        }

        $meta['edge'] = 'proxy';
        $meta['edge_proxy_id'] = $proxy->id;
        $meta['edge_ip'] = $proxy->host;
        $meta['dns'] = 'pending';
        $options = is_array($meta['options'] ?? null) ? $meta['options'] : [];
        $options['edge'] = 'proxy';
        $options['edge_proxy_id'] = (int) $proxy->id;
        $meta['options'] = $options;
        unset($meta['dns_error'], $meta['edge_error']);

        $offer->update([
            'infra_meta' => $meta,
            'infra_error' => null,
            'infra_status' => $offer->infra_status === 'failed' ? 'ready' : $offer->infra_status,
        ]);
    }

    /**
     * Restore orange-cloud Cloudflare in front of the origin.
     */
    public function detach(Offer $offer): void
    {
        $offer->loadMissing('user.settings');
        $settings = $offer->user?->settings;
        if ($settings === null) {
            throw new RuntimeException('Немає налаштувань користувача.');
        }

        $domain = $this->normalizedDomain($offer);
        $originIp = $this->origin->originIpForOffer($offer, $settings);
        $meta = is_array($offer->infra_meta) ? $offer->infra_meta : [];
        $zoneId = trim((string) ($meta['cloudflare_zone_id'] ?? ''));
        $token = CloudflareClient::normalizeApiToken((string) ($offer->cloudflare_api_token ?: $settings->cloudflare_api_token));
        $proxy = $this->proxyFromMeta($meta);

        if ($zoneId !== '' && $token !== '') {
            $this->cloudflare->setRootARecords($this->cfSettings($settings, $token), $zoneId, $domain, $originIp, true);
        }

        if ($proxy !== null) {
            try {
                $this->unbindOnProxy($proxy, $domain);
            } catch (\Throwable $e) {
                // DNS already back on CF; leftover nginx site is harmless.
            }
        }

        unset($meta['edge_proxy_id'], $meta['edge_ip'], $meta['dns_error'], $meta['edge_error']);
        $meta['edge'] = 'cloudflare';
        $meta['dns'] = 'pending';
        $offer->update([
            'infra_meta' => $meta,
            'infra_error' => null,
        ]);
    }

    /**
     * Origin moved while the offer stays on the proxy: update upstream only.
     */
    public function retargetOrigin(Offer $offer, string $originIp): void
    {
        $offer->loadMissing('user.settings');
        $meta = is_array($offer->infra_meta) ? $offer->infra_meta : [];
        $proxy = $this->proxyFromMeta($meta);
        if ($proxy === null) {
            throw new RuntimeException('Немає проксі, щоб перепривʼязати origin.');
        }

        $originIp = trim($originIp);
        if (filter_var($originIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            throw new RuntimeException('Невалідний origin IP для проксі.');
        }

        $domain = $this->normalizedDomain($offer);
        $this->bindOnProxy($proxy, $domain, $originIp, null);

        $settings = $offer->user?->settings;
        $zoneId = trim((string) ($meta['cloudflare_zone_id'] ?? ''));
        if ($settings !== null && $zoneId !== '') {
            try {
                $cf = $this->cloudflareSettingsFor($offer, $settings);
                $this->cloudflare->setRootARecords($cf, $zoneId, $domain, $proxy->host, false);
                $this->greyProxyOnOtherOwnedZones($offer, $settings, $cf, $zoneId, $domain, $proxy->host);
            } catch (\Throwable $e) {
                Log::warning('Proxy origin retarget could not grey Cloudflare A', [
                    'offer' => $offer->id,
                    'domain' => $domain,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $meta['deploy_host'] = $originIp;
        $meta['edge'] = 'proxy';
        $meta['edge_ip'] = $proxy->host;
        unset($meta['dns_error']);
        $offer->update([
            'infra_meta' => $meta,
            'deploy_panel_name' => $originIp,
        ]);
    }

    /**
     * @return array{ok: bool, message: string}
     */
    public function checkHealth(ProxyServer $proxy): array
    {
        if (! $proxy->hasSshCredentials()) {
            return ['ok' => false, 'message' => 'Немає SSH-креденшалів'];
        }

        try {
            $this->ensureHelperOnProxy($proxy);
            $out = $this->ssh->exec(
                (string) $proxy->host,
                (int) ($proxy->port ?: 22),
                (string) $proxy->username,
                (string) $proxy->password,
                'offerra-edge health',
                45,
            );
            $ok = str_contains($out, 'RESULT: OK') && str_contains($out, 'nginx=active');

            return [
                'ok' => $ok,
                'message' => $ok ? 'nginx active' : trim(preg_replace('/\s+/', ' ', $out) ?? $out),
            ];
        } catch (\Throwable $e) {
            return ['ok' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * @return array{ok: bool, message: string}
     */
    public function applyRatelimit(ProxyServer $proxy): array
    {
        if (! $proxy->hasSshCredentials()) {
            return ['ok' => false, 'message' => 'Немає SSH-креденшалів'];
        }

        try {
            $this->ensureHelperOnProxy($proxy);
            $out = $this->ssh->exec(
                (string) $proxy->host,
                (int) ($proxy->port ?: 22),
                (string) $proxy->username,
                (string) $proxy->password,
                'offerra-edge ratelimit',
                45,
            );
            $ok = str_contains($out, 'RESULT: OK') && str_contains($out, 'ratelimit=on');

            return [
                'ok' => $ok,
                'message' => $ok ? 'ratelimit on' : trim(preg_replace('/\s+/', ' ', $out) ?? $out),
            ];
        } catch (\Throwable $e) {
            return ['ok' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Origin IP currently in this offer's Edge nginx vhost, or null when
     * the site is not on a proxy / the vhost is missing.
     */
    public function nginxUpstreamIp(Offer $offer): ?string
    {
        $meta = is_array($offer->infra_meta) ? $offer->infra_meta : [];
        if (($meta['edge'] ?? '') !== 'proxy') {
            return null;
        }

        $proxy = $this->proxyFromMeta($meta);
        if ($proxy === null || ! $proxy->hasSshCredentials()) {
            return null;
        }

        $domain = $this->normalizedDomain($offer);
        try {
            $out = trim($this->ssh->exec(
                (string) $proxy->host,
                (int) ($proxy->port ?: 22),
                (string) $proxy->username,
                (string) $proxy->password,
                'awk \'/proxy_pass http:\\/\\//{print; exit}\' '.escapeshellarg('/etc/nginx/sites-available/offerra-'.$domain.'.conf').' 2>/dev/null',
                15,
            ));
        } catch (\Throwable) {
            return null;
        }

        if (preg_match('/proxy_pass\s+http:\/\/(\d{1,3}(?:\.\d{1,3}){3})/', $out, $m) !== 1) {
            return null;
        }

        return $m[1];
    }

    public function dropSite(Offer $offer): void
    {
        $meta = is_array($offer->infra_meta) ? $offer->infra_meta : [];
        if (($meta['edge'] ?? '') !== 'proxy') {
            return;
        }
        $proxy = $this->proxyFromMeta($meta);
        if ($proxy === null) {
            return;
        }
        try {
            $this->unbindOnProxy($proxy, $this->normalizedDomain($offer));
        } catch (\Throwable) {
        }
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    private function publishViaDynadotDns(UserSetting $settings, string $domain, string $proxyIp, array &$meta): void
    {
        $nameservers = DynadotClient::PARKING_NAMESERVERS;
        $meta['dns_provider'] = 'dynadot';
        $meta['nameservers'] = $nameservers;

        // .online/.cfd can go serverHold on an empty Dynadot set_ns. If they
        // already use ns1.dynadot.com from registration, set_dns2 is enough.
        if (! DynadotClient::parkingDropsFromTld($domain)) {
            try {
                $this->dynadot->setNameservers($settings, $domain, $nameservers);
                $meta['dynadot_ns'] = 'done';
                unset($meta['dynadot_ns_error']);
            } catch (\Throwable $e) {
                $meta['dynadot_ns'] = 'pending';
                $meta['dynadot_ns_error'] = $e->getMessage();
            }
        } else {
            $meta['dynadot_ns'] = 'skipped_parking_tld';
        }

        try {
            $this->dynadot->setHostedARecords($settings, $domain, $proxyIp);
            $meta['dynadot_dns'] = 'done';
            unset($meta['dynadot_dns_error']);
        } catch (\Throwable $e) {
            $meta['dynadot_dns'] = 'pending';
            $meta['dynadot_dns_error'] = $e->getMessage();
        }
    }

    private function bindOnProxy(ProxyServer $proxy, string $domain, string $originIp, ?string $cfToken): bool
    {
        return $this->withProxyLock($proxy, function () use ($proxy, $domain, $originIp, $cfToken): bool {
            return $this->bindOnProxyUnlocked($proxy, $domain, $originIp, $cfToken);
        });
    }

    public static function helperScript(): string
    {
        $boot = file_get_contents(base_path('server/bootstrap-edge-proxy.sh'));
        $boot = $boot === false ? false : str_replace("\r\n", "\n", $boot);
        if ($boot === false
            || preg_match("/install -m 755 \\/dev\\/stdin \\/usr\\/local\\/bin\\/offerra-edge <<'EOF'\\n(.*)\\nEOF\\n\\nlog \"firewall\"/s", $boot, $m) !== 1) {
            throw new RuntimeException('Немає offerra-edge у bootstrap-edge-proxy.sh.');
        }

        return $m[1]."\n";
    }

    private function bindOnProxyUnlocked(ProxyServer $proxy, string $domain, string $originIp, ?string $cfToken): bool
    {
        $this->assertProxy($proxy);
        $originIp = trim($originIp);
        if (filter_var($originIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            throw new RuntimeException('Невалідний origin IP для проксі.');
        }

        $this->ensureHelperOnProxy($proxy);

        $remoteIni = '';
        $cmd = 'offerra-edge bind '.escapeshellarg($domain).' '.escapeshellarg($originIp);

        if (filled($cfToken)) {
            $local = tempnam(sys_get_temp_dir(), 'offerra-cfini-');
            if ($local === false) {
                throw new RuntimeException('Не вдалося створити тимчасовий файл для Cloudflare token.');
            }
            file_put_contents($local, "dns_cloudflare_api_token = {$cfToken}\n");
            $remoteIni = '/tmp/offerra-acme-'.$domain.'.ini';
            try {
                $this->ssh->upload(
                    (string) $proxy->host,
                    (int) ($proxy->port ?: 22),
                    (string) $proxy->username,
                    (string) $proxy->password,
                    $local,
                    $remoteIni,
                    30,
                );
            } finally {
                @unlink($local);
            }
            $cmd .= ' '.escapeshellarg($remoteIni);
        }

        $rm = 'rm -f '.escapeshellarg($remoteIni !== '' ? $remoteIni : '/tmp/offerra-acme-none.ini');
        $out = $this->ssh->exec(
            (string) $proxy->host,
            (int) ($proxy->port ?: 22),
            (string) $proxy->username,
            (string) $proxy->password,
            $cmd.' 2>&1; ec=$?; '.$rm.'; exit $ec',
            240,
        );

        if (! preg_match_all('/BOUND\s+\S+.*?cert=(\d+)/', $out, $matches) || $matches[1] === []) {
            throw new RuntimeException('Проксі не підтвердив bind: '.trim($out));
        }

        return end($matches[1]) === '1';
    }

    private function ensureHelperOnProxy(ProxyServer $proxy): void
    {
        $script = self::helperScript();
        $hash = hash('sha256', $script);
        $remote = trim($this->ssh->exec(
            (string) $proxy->host,
            (int) ($proxy->port ?: 22),
            (string) $proxy->username,
            (string) $proxy->password,
            "sha256sum /usr/local/bin/offerra-edge 2>/dev/null | awk '{print \$1}'",
            15,
        ));
        if ($remote === $hash) {
            return;
        }

        $local = tempnam(sys_get_temp_dir(), 'offerra-edge-');
        if ($local === false) {
            throw new RuntimeException('Не вдалося записати offerra-edge.');
        }
        file_put_contents($local, $script);
        try {
            $this->ssh->upload(
                (string) $proxy->host,
                (int) ($proxy->port ?: 22),
                (string) $proxy->username,
                (string) $proxy->password,
                $local,
                '/usr/local/bin/offerra-edge',
                30,
            );
        } finally {
            @unlink($local);
        }
        $this->ssh->exec(
            (string) $proxy->host,
            (int) ($proxy->port ?: 22),
            (string) $proxy->username,
            (string) $proxy->password,
            'chmod 755 /usr/local/bin/offerra-edge',
            15,
        );
    }

    private function unbindOnProxy(ProxyServer $proxy, string $domain): void
    {
        $this->withProxyLock($proxy, function () use ($proxy, $domain): void {
            $this->assertProxy($proxy);
            $this->ssh->exec(
                (string) $proxy->host,
                (int) ($proxy->port ?: 22),
                (string) $proxy->username,
                (string) $proxy->password,
                'offerra-edge unbind '.escapeshellarg($domain),
                40,
            );
        });
    }

    /**
     * Certbot and nginx -t cannot run two binds on the same box at once.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function withProxyLock(ProxyServer $proxy, callable $callback): mixed
    {
        $lock = Cache::lock('edge-proxy-'.$proxy->id, 360);

        try {
            $lock->block(25);
        } catch (LockTimeoutException) {
            throw new RuntimeException('Проксі зараз зайнятий іншим доменом — повторіть.');
        }

        try {
            return $callback();
        } finally {
            $lock->release();
        }
    }

    private function assertProxy(ProxyServer $proxy): void
    {
        if (! $proxy->is_active) {
            throw new RuntimeException('Проксі вимкнений.');
        }
        if (! $proxy->hasSshCredentials()) {
            throw new RuntimeException('У проксі немає SSH-креденшалів.');
        }
    }

    private function proxyFromMeta(array $meta): ?ProxyServer
    {
        $id = (int) ($meta['edge_proxy_id'] ?? 0);
        if ($id > 0) {
            $row = ProxyServer::query()->find($id);
            if ($row) {
                return $row;
            }
        }
        $ip = trim((string) ($meta['edge_ip'] ?? ''));
        if ($ip === '') {
            return null;
        }

        return ProxyServer::query()->where('host', $ip)->first();
    }

    /**
     * Spare-zone attach must also grey the still-live previous CF zone, otherwise
     * public NS stay on orange anycast and the phishing interstitial remains.
     */
    private function greyProxyOnOtherOwnedZones(
        Offer $offer,
        UserSetting $settings,
        UserSetting $preferred,
        string $skipZoneId,
        string $domain,
        string $proxyIp,
    ): void {
        $preferredToken = CloudflareClient::normalizeApiToken((string) $preferred->cloudflare_api_token);
        $sets = [];

        $offerToken = CloudflareClient::normalizeApiToken((string) ($offer->cloudflare_api_token ?: $settings->cloudflare_api_token));
        if ($offerToken !== '' && $offerToken !== $preferredToken) {
            $sets[] = $this->cfSettings($settings, $offerToken);
        }

        $primary = $settings->cloudflareSlotCredentials('primary');
        $primaryToken = CloudflareClient::normalizeApiToken((string) ($primary['token'] ?? ''));
        if ($primaryToken !== '' && $primaryToken !== $preferredToken && $primaryToken !== $offerToken) {
            $sets[] = $this->cfSettings($settings, $primaryToken);
        }

        foreach ($sets as $probe) {
            try {
                $zone = $this->cloudflare->findZone($probe, $domain);
            } catch (\Throwable) {
                continue;
            }
            $zid = trim((string) ($zone['zone_id'] ?? ''));
            if ($zid === '' || $zid === $skipZoneId) {
                continue;
            }
            try {
                $this->cloudflare->setRootARecords($probe, $zid, $domain, $proxyIp, false);
            } catch (\Throwable) {
            }
        }
    }

    private function cfSettings(UserSetting $settings, string $token): UserSetting
    {
        $probe = $settings->replicate();
        $probe->cloudflare_api_token = $token;

        return $probe;
    }

    private function cloudflareSettingsFor(Offer $offer, UserSetting $settings): UserSetting
    {
        $meta = is_array($offer->infra_meta) ? $offer->infra_meta : [];
        $poolId = (int) ($meta['cloudflare_pool_id'] ?? 0);
        if ($poolId > 0) {
            $account = CloudflareAccount::query()->find($poolId);
            if ($account instanceof CloudflareAccount && $account->isUsable()) {
                $creds = $account->credentials();
                $cf = $settings->replicate();
                $cf->cloudflare_api_token = $creds['token'];
                $cf->cloudflare_account_id = $creds['account_id'];
                $cf->cloudflare_account_name = $creds['name'];

                return $cf;
            }
        }

        $cf = $settings->replicate();
        $token = CloudflareClient::normalizeApiToken((string) ($offer->cloudflare_api_token ?: $settings->cloudflare_api_token));
        $accountId = trim((string) ($offer->cloudflare_account_id ?: $settings->cloudflare_account_id));
        $accountName = trim((string) ($offer->cloudflare_account_name ?: $settings->cloudflare_account_name));
        $cf->cloudflare_api_token = $token;
        if ($accountId !== '') {
            $cf->cloudflare_account_id = $accountId;
        }
        if ($accountName !== '') {
            $cf->cloudflare_account_name = $accountName;
        }

        return $cf;
    }

    private function registrarSettingsFor(Offer $offer, UserSetting $settings): UserSetting
    {
        return $this->registrars->settingsForOffer($offer, $settings) ?? $settings;
    }

    private function normalizedDomain(Offer $offer): string
    {
        $domain = strtolower(trim((string) $offer->domain));
        if ($domain === '' || ! preg_match('/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$/', $domain)) {
            throw new RuntimeException('Невалідний домен для проксі.');
        }

        return $domain;
    }
}
