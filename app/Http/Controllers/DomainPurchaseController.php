<?php

namespace App\Http\Controllers;

use App\Http\Requests\PurchaseDomainRequest;
use App\Services\DomainRegistrarGateway;
use App\Support\DomainRegistrar;
use Illuminate\Http\JsonResponse;

class DomainPurchaseController extends Controller
{
    public function store(PurchaseDomainRequest $request, DomainRegistrarGateway $registrars): JsonResponse
    {
        $settings = $request->user()->settings;
        $registrar = DomainRegistrar::normalize($request->string('registrar')->toString());

        if (! $settings || ! DomainRegistrar::settingsHaveKey($settings, $registrar)) {
            return response()->json([
                'ok' => false,
                'message' => DomainRegistrar::missingKeyMessage($registrar),
            ], 422);
        }

        try {
            DomainRegistrar::assertReadyToBuy($settings, $registrar);
            $domain = trim($request->string('domain')->toString());
            $years = null;
            $result = $registrars->register($settings, $domain, $registrar, $years);

            if (! $result['ok']) {
                return response()->json([
                    'ok' => false,
                    'message' => $result['message'] ?? 'Не вдалося зареєструвати домен.',
                    'result' => $result,
                ], 422);
            }

            return response()->json([
                'ok' => true,
                'message' => 'Домен зареєстровано.',
                'result' => $result,
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'ok' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }
}
