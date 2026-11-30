<?php

namespace App\Services;

use App\Models\SecurityEvent;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

class SecurityAudit
{
    /**
     * @param  array<string, mixed>  $meta
     */
    public function record(string $event, Request $request, ?User $user = null, array $meta = []): void
    {
        $email = $user?->email ?? (isset($meta['email']) ? (string) $meta['email'] : null);
        unset($meta['password'], $meta['token'], $meta['code']);

        try {
            SecurityEvent::query()->create([
                'user_id' => $user?->id,
                'email' => $email !== null && $email !== '' ? mb_substr($email, 0, 190) : null,
                'event' => $event,
                'ip' => $request->ip(),
                'user_agent' => mb_substr((string) $request->userAgent(), 0, 255),
                'meta' => $meta === [] ? null : $meta,
                'created_at' => now(),
            ]);
        } catch (Throwable $e) {
            Log::warning('security.audit_write_failed', [
                'event' => $event,
                'error' => $e->getMessage(),
            ]);
        }

        Log::info('security.'.$event, [
            'user_id' => $user?->id,
            'email' => $email,
            'ip' => $request->ip(),
        ]);
    }
}
