<?php

namespace App\Services;

use App\Models\ProxyServer;
use App\Models\User;
use App\Models\UserSetting;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * After a proxy has been down for 10 minutes, probe SSH three more times
 * (one minute apart). If all three fail, hop onto a spare if one is warm,
 * otherwise spread across the rest of the pool.
 */
class ProxyAutoEvacuateService
{
    public const WAIT_MINUTES = 10;

    public const CONFIRM_TRIES = 3;

    public const CONFIRM_INTERVAL_SECONDS = 60;

    public function __construct(
        private readonly EdgeProxyService $edge,
        private readonly ProxyHealthMonitor $monitor,
        private readonly ProxyEvacuationService $evacuation,
        private readonly ProxyPool $pool,
        private readonly TelegramNotifier $telegram,
    ) {}

    /**
     * @return array{skipped: int, waiting: int, confirming: int, recovered: int, evacuated: int, blocked: int}
     */
    public function tick(?Carbon $now = null): array
    {
        $now = $now ?? now();
        $stats = [
            'skipped' => 0,
            'waiting' => 0,
            'confirming' => 0,
            'recovered' => 0,
            'evacuated' => 0,
            'blocked' => 0,
        ];

        foreach (ProxyServer::query()->orderBy('id')->get() as $server) {
            $stats[$this->consider($server, $now)]++;
        }

        return $stats;
    }

    /**
     * @return 'skipped'|'waiting'|'confirming'|'recovered'|'evacuated'|'blocked'
     */
    private function consider(ProxyServer $server, Carbon $now): string
    {
        if (! $server->hasSshCredentials()) {
            return 'skipped';
        }

        $health = is_array($server->health) ? $server->health : [];
        if ((string) ($health['status'] ?? '') !== 'down') {
            return 'skipped';
        }

        if (! empty($health['auto_evac_at'])) {
            return 'skipped';
        }

        $offerIds = $this->evacuation->offerIdsOn($server);
        if ($offerIds === []) {
            return 'skipped';
        }

        $downSince = $this->parseTime($health['down_since'] ?? $health['checked_at'] ?? null);
        if ($downSince === null || $downSince->gt($now->copy()->subMinutes(self::WAIT_MINUTES))) {
            return 'waiting';
        }

        $fails = (int) ($health['auto_evac_confirm_fails'] ?? 0);
        $lastConfirm = $this->parseTime($health['auto_evac_last_confirm_at'] ?? null);
        $probe = null;

        if ($fails < self::CONFIRM_TRIES) {
            if ($lastConfirm !== null && $lastConfirm->gt($now->copy()->subSeconds(self::CONFIRM_INTERVAL_SECONDS))) {
                return 'waiting';
            }

            $probe = $this->edge->checkHealth($server);
            $status = ! empty($probe['ok']) ? 'ok' : 'down';
            $message = trim((string) ($probe['message'] ?? ''));
            $this->monitor->apply($server, $status, $message !== '' ? $message : ($status === 'ok' ? 'nginx active' : 'немає відповіді'), true);
            $server->refresh();

            if ($status !== 'down') {
                return 'recovered';
            }

            $fails++;
            $this->patchHealth($server, [
                'auto_evac_confirm_fails' => $fails,
                'auto_evac_last_confirm_at' => $now->toIso8601String(),
                'auto_evac_error' => null,
            ]);

            if ($fails < self::CONFIRM_TRIES) {
                Log::info('Proxy auto-evac confirm failed', [
                    'host' => $server->host,
                    'fails' => $fails,
                    'need' => self::CONFIRM_TRIES,
                ]);

                return 'confirming';
            }
        }

        if (! $this->pool->hasEvacTarget((int) $server->id)) {
            $alreadyBlocked = ($health['auto_evac_error'] ?? '') === 'no_targets';
            $this->patchHealth($server, [
                'auto_evac_error' => 'no_targets',
                'auto_evac_last_confirm_at' => $now->toIso8601String(),
            ]);
            if (! $alreadyBlocked) {
                $this->notify($this->blockedText($server, count($offerIds), $probe));
            }

            return 'blocked';
        }

        try {
            $moved = $this->evacuation->evacuate($server);
        } catch (Throwable $e) {
            Log::error('Proxy auto-evac failed', [
                'host' => $server->host,
                'error' => $e->getMessage(),
            ]);
            $this->patchHealth($server, [
                'auto_evac_error' => $e->getMessage(),
                'auto_evac_last_confirm_at' => $now->toIso8601String(),
            ]);
            $this->notify($this->failedText($server, count($offerIds), $e->getMessage(), $probe));

            return 'blocked';
        }

        $this->patchHealth($server->fresh() ?? $server, [
            'auto_evac_at' => $now->toIso8601String(),
            'auto_evac_error' => null,
            'auto_evac_confirm_fails' => self::CONFIRM_TRIES,
        ]);
        $this->notify($this->evacuatedText($server, $moved, $probe));

        Log::info('Proxy auto-evac queued', [
            'host' => $server->host,
            'offers' => $moved['offers'] ?? 0,
            'targets' => $moved['targets'] ?? [],
        ]);

        return 'evacuated';
    }

    /**
     * @param  array<string, mixed>  $patch
     */
    private function patchHealth(ProxyServer $server, array $patch): void
    {
        $health = is_array($server->health) ? $server->health : [];
        $server->health = array_merge($health, $patch);
        $server->save();
    }

    private function parseTime(mixed $value): ?Carbon
    {
        $raw = trim((string) $value);
        if ($raw === '') {
            return null;
        }

        try {
            return Carbon::parse($raw);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param  array{offers?: int, targets?: array<string, int>}|array<string, mixed>  $moved
     * @param  array<string, mixed>|null  $probe
     */
    private function evacuatedText(ProxyServer $server, array $moved, ?array $probe): string
    {
        $offers = (int) ($moved['offers'] ?? 0);
        $spread = collect($moved['targets'] ?? [])
            ->map(fn (int $count, string $host) => "{$host}: {$count}")
            ->implode(', ');
        $detail = $this->probeDetail($probe);

        return implode("\n", array_filter([
            '🚑 Автоевакуація проксі',
            "Сервер: {$server->host}".($server->displayLabel() !== $server->host ? " ({$server->displayLabel()})" : ''),
            $detail,
            'SSH мертвий 10+ хв, 3 додаткові спроби не пройшли.',
            "Оферів у черзі: {$offers}".($spread !== '' ? " → {$spread}" : ''),
            ! empty($moved['via_spare'])
                ? 'Весь трафік на запасний (тепер у пулі).'
                : 'Запасного не було — розкидано між робочими.',
            'Проксі вимкнено в пулі (is_active=false).',
        ]));
    }

    /**
     * @param  array<string, mixed>|null  $probe
     */
    private function blockedText(ProxyServer $server, int $offers, ?array $probe): string
    {
        return implode("\n", array_filter([
            '🚑 Автоевакуація проксі не вдалась',
            "Сервер: {$server->host}",
            $this->probeDetail($probe),
            "Оферів на хості: {$offers}",
            'Немає запасного і немає інших живих проксі, куди перенести офери.',
        ]));
    }

    /**
     * @param  array<string, mixed>|null  $probe
     */
    private function failedText(ProxyServer $server, int $offers, string $error, ?array $probe): string
    {
        return implode("\n", array_filter([
            '🚑 Автоевакуація проксі не вдалась',
            "Сервер: {$server->host}",
            $this->probeDetail($probe),
            "Оферів на хості: {$offers}",
            $error !== '' ? $error : null,
        ]));
    }

    /**
     * @param  array<string, mixed>|null  $probe
     */
    private function probeDetail(?array $probe): ?string
    {
        if ($probe === null) {
            return null;
        }

        $detail = trim((string) ($probe['message'] ?? ''));

        return $detail !== '' ? $detail : null;
    }

    private function notify(string $text): void
    {
        $sent = false;
        $admins = User::query()->where('role', User::ROLE_ADMIN)->with('settings')->get();
        foreach ($admins as $admin) {
            $settings = $admin->settings;
            if (! $settings instanceof UserSetting) {
                continue;
            }
            if (! filled($settings->tg_bot_token)) {
                continue;
            }
            if (! filled($settings->tg_chat_id) && ! filled($settings->tg_group_chat_id)) {
                continue;
            }
            if ($this->telegram->send($settings, $text)) {
                $sent = true;
            }
        }

        if (! $sent) {
            Log::warning('Proxy auto-evac had no admin Telegram to send to');
        }
    }
}
