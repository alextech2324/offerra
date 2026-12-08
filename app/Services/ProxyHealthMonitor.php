<?php

namespace App\Services;

use App\Models\ProxyServer;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

class ProxyHealthMonitor
{
    public const DOWN_ALERT_AFTER_MINUTES = 3;

    public function __construct(
        private readonly EdgeProxyService $edge,
        private readonly TelegramNotifier $telegram,
    ) {}

    /**
     * @return array{ok: bool, status: string, message: string, alert: ?string}
     */
    public function check(ProxyServer $server, bool $alert = true): array
    {
        $probe = $this->edge->checkHealth($server);
        $ok = (bool) ($probe['ok'] ?? false);
        $message = trim((string) ($probe['message'] ?? ''));
        $status = $ok ? 'ok' : 'down';

        return $this->apply($server, $status, $message !== '' ? $message : ($ok ? 'nginx active' : 'немає відповіді'), $alert);
    }

    /**
     * @return array{ok: bool, status: string, message: string, alert: ?string}
     */
    public function apply(ProxyServer $server, string $status, string $message, bool $alert = true): array
    {
        $previous = is_array($server->health) ? $server->health : [];
        $prevStatus = (string) ($previous['status'] ?? 'unchecked');
        $failStreak = (int) ($previous['fail_streak'] ?? 0);
        $now = now();
        $downSince = null;

        if ($status === 'down') {
            $failStreak++;
            $downSince = $this->unresolvedDownSince($previous, $prevStatus, $now);
        } else {
            $failStreak = 0;
        }

        $alertKind = $alert
            ? $this->decideAlert($prevStatus, $status, $failStreak, $previous, $now, $downSince)
            : null;

        $autoEvac = $status === 'down'
            ? [
                'auto_evac_confirm_fails' => (int) ($previous['auto_evac_confirm_fails'] ?? 0),
                'auto_evac_last_confirm_at' => $previous['auto_evac_last_confirm_at'] ?? null,
                'auto_evac_at' => $previous['auto_evac_at'] ?? null,
                'auto_evac_error' => $previous['auto_evac_error'] ?? null,
            ]
            : [
                'auto_evac_confirm_fails' => 0,
                'auto_evac_last_confirm_at' => null,
                'auto_evac_at' => null,
                'auto_evac_error' => null,
            ];

        $health = [
            'status' => $status,
            'checked_at' => $now->timezone('Europe/Kyiv')->format('Y-m-d H:i'),
            'fail_streak' => $failStreak,
            'down_since' => $downSince?->toIso8601String(),
            'message' => $message,
            'last_alert_at' => $previous['last_alert_at'] ?? null,
            'last_alert_kind' => $previous['last_alert_kind'] ?? null,
            ...$autoEvac,
        ];

        if ($alertKind !== null) {
            $this->notifyAdmins($server, $message, $alertKind);
            $health['last_alert_at'] = $now->toIso8601String();
            $health['last_alert_kind'] = $alertKind;
        }

        $server->health = $health;
        $server->save();

        return [
            'ok' => $status === 'ok',
            'status' => $status,
            'message' => $message,
            'alert' => $alertKind,
        ];
    }

    /**
     * @param  array<string, mixed>  $previous
     */
    public function decideAlert(
        string $prevStatus,
        string $status,
        int $failStreak,
        array $previous,
        ?Carbon $now = null,
        ?Carbon $downSince = null,
    ): ?string {
        $now ??= now();
        $lastAlertKind = (string) ($previous['last_alert_kind'] ?? '');

        if ($status === 'ok' && $prevStatus === 'down') {
            return $lastAlertKind === 'down' ? 'recovery' : null;
        }

        if ($status === 'down' && $lastAlertKind === 'down') {
            return null;
        }

        if ($status === 'down') {
            $since = $downSince ?? (! empty($previous['down_since']) ? Carbon::parse((string) $previous['down_since']) : null);
            if ($since !== null && $since->lte($now->copy()->subMinutes(self::DOWN_ALERT_AFTER_MINUTES))) {
                return 'down';
            }

            if ($since === null && $failStreak >= 3) {
                return 'down';
            }
        }

        return null;
    }

    public function alertText(ProxyServer $server, string $message, string $kind): string
    {
        $host = trim((string) $server->host);
        $label = $server->displayLabel();
        $offers = $server->offerCount();
        $detail = trim($message);

        return match ($kind) {
            'down' => implode("\n", array_filter([
                '🔴 Проксі недоступний',
                "Сервер: {$host}".($label !== $host ? " ({$label})" : ''),
                $detail !== '' ? $detail : 'SSH не відповідає',
                "Оферів на цьому проксі: {$offers}",
                '→ Перевірте VPS у хостера (Edge / Proxy servers).',
            ])),
            default => implode("\n", array_filter([
                '✅ Проксі знову доступний',
                "Сервер: {$host}".($label !== $host ? " ({$label})" : ''),
                "Оферів на цьому проксі: {$offers}",
            ])),
        };
    }

    /**
     * @param  array<string, mixed>  $previous
     */
    private function unresolvedDownSince(array $previous, string $prevStatus, Carbon $now): Carbon
    {
        if (! empty($previous['down_since'])) {
            return Carbon::parse((string) $previous['down_since']);
        }

        if ($prevStatus === 'down' && ! empty($previous['checked_at'])) {
            return Carbon::parse((string) $previous['checked_at'], 'Europe/Kyiv');
        }

        return $now->copy();
    }

    private function notifyAdmins(ProxyServer $server, string $message, string $kind): void
    {
        $text = $this->alertText($server, $message, $kind);
        $sent = false;

        $admins = User::query()->where('role', User::ROLE_ADMIN)->with('settings')->get();
        foreach ($admins as $admin) {
            $settings = $admin->settings;
            if (! $settings || ! filled($settings->tg_bot_token)) {
                continue;
            }
            if (! filled($settings->tg_chat_id) && ! filled($settings->tg_group_chat_id)) {
                continue;
            }
            $this->telegram->send($settings, $text);
            $sent = true;
        }

        if (! $sent) {
            Log::warning('Proxy health alert had no admin Telegram to send to', [
                'host' => $server->host,
                'kind' => $kind,
            ]);
        }
    }
}
