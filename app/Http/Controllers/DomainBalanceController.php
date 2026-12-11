<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\DomainRegistrarGateway;
use App\Support\DomainRegistrar;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DomainBalanceController extends Controller
{
    public function show(Request $request, DomainRegistrarGateway $registrars): JsonResponse
    {
        $settings = $this->resolveSettings($request);
        $registrar = DomainRegistrar::normalize($request->string('registrar')->toString());

        if (! DomainRegistrar::settingsHaveKey($settings, $registrar)) {
            return response()->json([
                'ok' => false,
                'message' => DomainRegistrar::missingKeyMessage($registrar),
            ], 422);
        }

        try {
            $balance = $registrars->getAccountBalance($settings, $registrar);

            return response()->json([
                'ok' => true,
                'registrar' => $registrar,
                'balance' => $balance,
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'ok' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    private function resolveSettings(Request $request)
    {
        $authUser = $request->user();
        $userId = $request->integer('user_id') ?: $authUser->id;

        if ($userId !== $authUser->id && ! $authUser->isAdmin()) {
            abort(403);
        }

        $targetUser = $userId === $authUser->id
            ? $authUser
            : User::query()->findOrFail($userId);

        return $targetUser->settings;
    }
}
