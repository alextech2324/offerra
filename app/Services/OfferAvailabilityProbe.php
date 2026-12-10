<?php

namespace App\Services;

use App\Jobs\SyncOfferRegistrarStatusJob;
use App\Models\Offer;
use App\Models\ProxyServer;
use App\Support\InfrastructureDnsReadiness;
use App\Support\PublicDnsLookup;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class OfferAvailabilityProbe
{
    private const TIMEOUT_SECONDS = 8;

    private const FAIL_STREAK_TO_DOWN = 2;

    /** @var list<int> */
    private const CF_EDGE_ERRORS = [521, 522, 523, 525, 526];

    public function __construct(private readonly PublicDnsLookup $publicDns) {}

    /**
     * Probe a single offer and persist availability fields.
     *
     * @param  bool  $immediate  When true (manual UI check), mark down on first failure instead of soft-fail streak.
     * @return array{status: string, error: ?string, changed: bool}
     */
    public function checkAndUpdate(Offer $offer, bool $immediate = false): array
    {
        $result = $this->probeDomain((string) $offer->domain, $this->extraIpsFor($offer));

        return $this->applyResult($offer, $result['ok'], $result['error'], $immediate);
    }

    /**
     * @param  list<Offer>  $offers
     * @return array{ok: int, down: int, soft_fail: int}
     */
    public function checkAndUpdateMany(array $offers): array
    {
        $counts = ['ok' => 0, 'down' => 0, 'soft_fail' => 0];
        if ($offers === []) {
            return $counts;
        }

        $domains = [];
        $extraByHost = [];
        foreach ($offers as $offer) {
            $host = $this->normalizeDomain((string) $offer->domain);
            if ($host === '') {
                continue;
            }
            $domains[] = $host;
            $ip = $offer->boundEdgeIpv4();
            if ($ip !== null) {
                $extraByHost[$host][] = $ip;
            }
        }
        $results = $this->probeDomains($domains, $extraByHost);

        foreach ($offers as $offer) {
            $domain = strtolower(trim((string) $offer->domain));
            $probe = $results[$domain] ?? ['ok' => false, 'error' => 'Probe missing'];
            $applied = $this->applyResult($offer, $probe['ok'], $probe['error']);

            if ($applied['status'] === 'ok') {
                $counts['ok']++;
            } elseif ($applied['status'] === 'down') {
                $counts['down']++;
            } else {
                $counts['soft_fail']++;
            }
        }

        return $counts;
    }

    /**
     * @return array{ok: bool, error: ?string}
     */
    /**
     * @param  list<string>  $extraIps
     * @return array{ok: bool, error: ?string}
     */
    public function probeDomain(string $domain, array $extraIps = []): array
    {
        $domain = $this->normalizeDomain($domain);
        if ($domain === '') {
            return ['ok' => false, 'error' => 'Empty domain'];
        }

        $publicBlock = $this->publicDnsBlock($domain);
        if ($publicBlock !== null) {
            return ['ok' => false, 'error' => $publicBlock];
        }

        $aRecords = $this->probeIps($domain, $extraIps);
        if ($aRecords === []) {
            $aRecords = $this->publicDns->aRecords($domain);
        }

        return $this->httpProbe($domain, $aRecords);
    }

    /**
     * @param  list<string>  $domains
     * @param  array<string, list<string>>  $extraIpsByHost
     * @return array<string, array{ok: bool, error: ?string}>
     */
    public function probeDomains(array $domains, array $extraIpsByHost = []): array
    {
        $normalized = [];
        foreach ($domains as $domain) {
            $host = $this->normalizeDomain($domain);
            if ($host !== '') {
                $normalized[$host] = true;
            }
        }

        $hosts = array_keys($normalized);
        $out = [];
        $ipsByHost = [];

        foreach ($hosts as $host) {
            $publicBlock = $this->publicDnsBlock($host);
            if ($publicBlock !== null) {
                $out[$host] = ['ok' => false, 'error' => $publicBlock];

                continue;
            }

            $extra = $extraIpsByHost[$host] ?? [];
            $aRecords = $this->probeIps($host, $extra);
            if ($aRecords === []) {
                $aRecords = $this->publicDns->aRecords($host);
            }
            if ($aRecords === []) {
                $out[$host] = [
                    'ok' => false,
                    'error' => 'No A record (NS: '.implode(', ', array_slice($this->publicDns->nameservers($host), 0, 2)).')',
                ];

                continue;
            }

            $ipsByHost[$host] = $aRecords;
        }

        $httpHosts = array_keys($ipsByHost);

        foreach (array_chunk($httpHosts, 25) as $chunk) {
            try {
                $responses = Http::pool(function (Pool $pool) use ($chunk, $ipsByHost) {
                    foreach ($chunk as $host) {
                        $pool->as($host)
                            ->timeout(self::TIMEOUT_SECONDS)
                            ->connectTimeout(5)
                            ->withHeaders($this->browserHeaders())
                            ->withOptions($this->httpOptions($host, $ipsByHost[$host]))
                            ->head('https://'.$host.'/');
                    }
                });
            } catch (\Throwable $e) {
                Log::warning('Offer availability pool failed', ['error' => $e->getMessage()]);
                foreach ($chunk as $host) {
                    $out[$host] = $this->httpProbe($host, $ipsByHost[$host]);
                }

                continue;
            }

            foreach ($chunk as $host) {
                $response = $responses[$host] ?? null;
                if ($response instanceof \Throwable) {
                    $out[$host] = $this->httpProbe($host, $ipsByHost[$host]);

                    continue;
                }

                if (! $response instanceof Response) {
                    // HEAD may have thrown; fall back to GET for this host.
                    $out[$host] = $this->httpProbe($host, $ipsByHost[$host]);

                    continue;
                }

                $classified = $this->classifyHttpResponse($host, $response, usedHead: true);
                if ($classified['retry_get'] ?? false) {
                    $out[$host] = $this->httpProbe($host, $ipsByHost[$host], forceGet: true);
                } else {
                    $out[$host] = [
                        'ok' => $classified['ok'],
                        'error' => $classified['error'],
                    ];
                }
            }
        }

        return $out;
    }

    /**
     * @return array{status: string, error: ?string, changed: bool}
     */
    private function applyResult(Offer $offer, bool $ok, ?string $error, bool $immediate = false): array
    {
        $previous = (string) ($offer->availability_status ?: 'unchecked');
        $streak = (int) ($offer->availability_fail_streak ?? 0);

        if ($ok) {
            $nextStatus = 'ok';
            $streak = 0;
            $error = null;
        } else {
            $streak++;
            $hardFail = $error !== null && (
                str_contains($error, 'phishing')
                || str_contains($error, 'Parking')
            );
            if ($immediate || $hardFail || $streak >= self::FAIL_STREAK_TO_DOWN || $previous === 'down') {
                $nextStatus = 'down';
            } elseif ($previous === 'ok') {
                // Soft fail: keep green until second consecutive failure.
                $nextStatus = 'ok';
            } else {
                $nextStatus = 'unchecked';
            }
        }

        $offer->forceFill([
            'availability_status' => $nextStatus,
            'availability_checked_at' => now(),
            'availability_error' => $error !== null ? substr($error, 0, 400) : null,
            'availability_fail_streak' => min($streak, 255),
        ])->save();

        if ($nextStatus === 'down'
            && is_string($error)
            && str_starts_with($error, 'NXDOMAIN')
            && ! $offer->registrar_hold
            && ! $offer->registrar_disabled
        ) {
            SyncOfferRegistrarStatusJob::dispatch($offer->id);
        }

        if ($nextStatus === 'ok') {
            try {
                app(OfferGscSubmitter::class)->queue($offer->fresh() ?? $offer, 0);
            } catch (\Throwable $e) {
                Log::info('Auto GSC queue after availability skipped', [
                    'offer' => $offer->id,
                    'reason' => $e->getMessage(),
                ]);
            }
        }

        try {
            app(PhishingEscalationService::class)->onProbeResult($offer->fresh() ?? $offer);
        } catch (\Throwable $e) {
            Log::warning('phish_escalation.probe_hook_failed', [
                'offer' => $offer->id,
                'domain' => $offer->domain,
                'error' => $e->getMessage(),
            ]);
        }

        return [
            'status' => $nextStatus,
            'error' => $error,
            'changed' => $previous !== $nextStatus,
        ];
    }

    /**
     * @param  list<string>  $aRecords
     * @return array{ok: bool, error: ?string}
     */
    private function httpProbe(string $domain, array $aRecords, bool $forceGet = false, bool $pinIps = true): array
    {
        try {
            $request = Http::timeout(self::TIMEOUT_SECONDS)
                ->connectTimeout(5)
                ->withHeaders($this->browserHeaders())
                ->withOptions($this->httpOptions($domain, $pinIps ? $aRecords : []));

            $response = $forceGet
                ? $request->get('https://'.$domain.'/')
                : $request->head('https://'.$domain.'/');
        } catch (\Throwable $e) {
            if (! $forceGet) {
                return $this->httpProbe($domain, $aRecords, forceGet: true, pinIps: $pinIps);
            }

            // Pinned CF anycast / stale A can fail TLS from the panel even when
            // a normal HTTPS GET through the local resolver succeeds.
            if ($pinIps && $aRecords !== []) {
                return $this->httpProbe($domain, $aRecords, forceGet: true, pinIps: false);
            }

            return ['ok' => false, 'error' => $this->shortConnectError($e->getMessage())];
        }

        $classified = $this->classifyHttpResponse($domain, $response, usedHead: ! $forceGet);
        if (($classified['retry_get'] ?? false) && ! $forceGet) {
            return $this->httpProbe($domain, $aRecords, forceGet: true, pinIps: $pinIps);
        }

        if (! $classified['ok'] && $pinIps && $aRecords !== [] && $this->shouldRetryUnpinned($classified['error'] ?? '')) {
            return $this->httpProbe($domain, $aRecords, forceGet: true, pinIps: false);
        }

        return [
            'ok' => $classified['ok'],
            'error' => $classified['error'],
        ];
    }

    private function shouldRetryUnpinned(string $error): bool
    {
        $m = strtolower($error);

        return str_contains($m, 'tls')
            || str_contains($m, 'ssl')
            || str_contains($m, 'couldn\'t connect')
            || str_contains($m, 'failed to connect');
    }

    /**
     * Pin HTTPS to public A records so a stale systemd-resolved NXDOMAIN
     * on the panel cannot keep a live lander red.
     *
     * @param  list<string>  $aRecords
     * @return array<string, mixed>
     */
    private function httpOptions(string $domain, array $aRecords): array
    {
        $resolve = [];
        foreach ($aRecords as $ip) {
            $resolve[] = $domain.':443:'.$ip;
            $resolve[] = $domain.':80:'.$ip;
        }

        $options = [
            'verify' => true,
            'allow_redirects' => true,
            'http_errors' => false,
        ];

        if ($resolve !== [] && defined('CURLOPT_RESOLVE')) {
            $options['curl'] = [CURLOPT_RESOLVE => $resolve];
        }

        return $options;
    }

    /**
     * @return array{ok: bool, error: ?string, retry_get?: bool}
     */
    private function classifyHttpResponse(string $domain, Response $response, bool $usedHead): array
    {
        $status = $response->status();

        if (in_array($status, self::CF_EDGE_ERRORS, true)) {
            return ['ok' => false, 'error' => 'Cloudflare HTTP '.$status];
        }

        if ($status >= 500) {
            return ['ok' => false, 'error' => 'HTTP '.$status];
        }

        // Some origins reject HEAD — retry with GET.
        if ($usedHead && in_array($status, [403, 405, 501], true)) {
            return ['ok' => false, 'error' => 'HEAD not allowed', 'retry_get' => true];
        }

        // HEAD 2xx has no body; parking / empty-PHP pages look live until GET.
        if ($usedHead && $status >= 200 && $status < 400) {
            return ['ok' => false, 'error' => 'HEAD needs body', 'retry_get' => true];
        }

        // Cloudflare phishing interstitial is HTTP 403 with Cf-Ray. That used
        // to look like a live WAF/challenge edge and stay green.
        if ($this->looksLikePhishingInterstitial($response)) {
            return ['ok' => false, 'error' => 'Cloudflare phishing interstitial'];
        }

        if ($status >= 200 && $status < 400) {
            if ($this->looksLikeMissingPhpScript($response)) {
                return ['ok' => false, 'error' => 'Origin PHP: No input file specified'];
            }
            if ($this->looksLikeParking($response)) {
                return ['ok' => false, 'error' => 'Parking / for-sale page'];
            }

            return ['ok' => true, 'error' => null];
        }

        if ($this->looksLikeCloudflareChallenge($response)) {
            return ['ok' => true, 'error' => null];
        }

        // 403/401 from CF WAF can still mean the domain resolves; treat as down for traffic.
        if ($status === 403 || $status === 401) {
            return ['ok' => false, 'error' => 'HTTP '.$status];
        }

        if ($status === 404) {
            if ($this->looksLikeMissingPhpScript($response)) {
                return ['ok' => false, 'error' => 'Origin PHP: No input file specified'];
            }

            return ['ok' => false, 'error' => 'HTTP 404'];
        }

        if ($status === 0 || $status >= 400) {
            return ['ok' => false, 'error' => 'HTTP '.$status];
        }

        return ['ok' => false, 'error' => 'Unexpected HTTP '.$status];
    }

    private function looksLikeCloudflareChallenge(Response $response): bool
    {
        $mitigated = strtolower((string) $response->header('Cf-Mitigated'));
        if ($mitigated === 'challenge') {
            return true;
        }

        $status = $response->status();
        if (in_array($status, [401, 403], true)) {
            if (trim((string) $response->header('Cf-Ray')) !== '') {
                return true;
            }
            if (str_contains(strtolower((string) $response->header('Server')), 'cloudflare')) {
                return true;
            }
        }

        $body = strtolower((string) $response->body());
        if ($body === '') {
            return false;
        }

        return str_contains($body, 'cf-mitigated')
            || str_contains($body, 'managed_challenge')
            || str_contains($body, 'checking your browser')
            || str_contains($body, 'выполнение проверки безопасности');
    }

    private function looksLikePhishingInterstitial(Response $response): bool
    {
        $body = strtolower((string) $response->body());
        if ($body === '') {
            return false;
        }

        return str_contains($body, 'suspected phishing')
            || str_contains($body, 'reported for potential phishing')
            || str_contains($body, 'deceptive site ahead');
    }

    private function looksLikeMissingPhpScript(Response $response): bool
    {
        $body = strtolower(trim((string) $response->body()));

        return str_contains($body, 'no input file specified');
    }

    private function looksLikeParking(Response $response): bool
    {
        $body = strtolower((string) $response->body());
        if ($body === '') {
            return false;
        }

        return str_contains($body, 'domain is for sale')
            || str_contains($body, 'this domain is for sale')
            || str_contains($body, 'buy this domain')
            || str_contains($body, 'parked domain')
            || str_contains($body, 'sedo.com')
            || str_contains($body, 'dynadot parking');
    }

    /**
     * @return array<string, string>
     */
    private function browserHeaders(): array
    {
        return [
            'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/128.0.0.0 Safari/537.36',
            'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
            'Accept-Language' => 'en-US,en;q=0.9',
        ];
    }

    /**
     * Public DNS first: a live nginx vhost on the Edge IP is not enough if the
     * TLD still NXDOMAINs (registry serverHold). The user's browser cannot open
     * that name, so the row must not stay green.
     */
    private function publicDnsBlock(string $domain): ?string
    {
        if ($this->publicDns->aRecords($domain) !== []) {
            return null;
        }

        $ns = $this->publicDns->nameservers($domain);
        if ($ns === []) {
            return 'NXDOMAIN / no public DNS';
        }

        return 'No A record (NS: '.implode(', ', array_slice($ns, 0, 2)).')';
    }

    /**
     * Proxy-bound offers must be probed at the proxy IP. Preferring CF anycast
     * would keep the phishing interstitial in the probe even after a remap.
     *
     * @param  list<string>  $extraIps
     * @return list<string>
     */
    private function probeIps(string $domain, array $extraIps): array
    {
        $proxyIps = [];
        foreach ($extraIps as $ip) {
            $ip = trim((string) $ip);
            if (ProxyServer::isKnownHost($ip)) {
                $proxyIps[] = $ip;
            }
        }
        if ($proxyIps !== []) {
            // CURLOPT_RESOLVE last-wins: a stale public A (old origin / CF
            // anycast) after the proxy IP makes the probe hit the dead host.
            return $this->mergeProbeIps($proxyIps, []);
        }

        $merged = $this->mergeProbeIps($extraIps, $this->publicDns->aRecords($domain));

        return InfrastructureDnsReadiness::preferCloudflareProxyIps($merged);
    }

    private function mergeProbeIps(array $extraIps, array $publicIps): array
    {
        $ips = [];
        foreach ([...$extraIps, ...$publicIps] as $ip) {
            $ip = trim((string) $ip);
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) && ! in_array($ip, $ips, true)) {
                $ips[] = $ip;
            }
        }

        return $ips;
    }

    /**
     * @return list<string>
     */
    private function extraIpsFor(Offer $offer): array
    {
        $ip = $offer->boundEdgeIpv4();

        return $ip !== null ? [$ip] : [];
    }

    /**
     * @param  list<string>  $ips
     * @return list<string>
     */
    private function normalizeDomain(string $domain): string
    {
        $domain = strtolower(trim($domain));
        $domain = preg_replace('#^https?://#', '', $domain) ?? $domain;
        $domain = explode('/', $domain)[0] ?? $domain;
        $domain = explode(':', $domain)[0] ?? $domain;

        return rtrim($domain, '.');
    }

    private function shortConnectError(string $message): string
    {
        $message = trim(preg_replace('/\s+/', ' ', $message) ?? $message);
        if (stripos($message, 'Could not resolve') !== false || stripos($message, 'getaddrinfo') !== false) {
            return 'DNS resolve failed';
        }
        if (stripos($message, 'timed out') !== false || stripos($message, 'timeout') !== false) {
            return 'Timeout';
        }
        if (stripos($message, 'SSL') !== false || stripos($message, 'certificate') !== false) {
            return 'TLS/SSL error';
        }

        return substr($message, 0, 160);
    }
}
