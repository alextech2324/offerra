<?php

namespace App\Http\Controllers;

use App\Http\Requests\SearchDomainsRequest;
use App\Services\DomainRegistrarGateway;
use App\Support\DomainRegistrar;
use Illuminate\Http\JsonResponse;

class DomainSearchController extends Controller
{
    public function store(SearchDomainsRequest $request, DomainRegistrarGateway $registrars): JsonResponse
    {
        $settings = $request->user()->settings;
        $registrar = DomainRegistrar::normalize($request->string('registrar')->toString());

        if (! DomainRegistrar::settingsHaveKey($settings, $registrar)) {
            return response()->json([
                'ok' => false,
                'message' => DomainRegistrar::missingKeyMessage($registrar),
            ], 422);
        }

        try {
            $query = trim($request->string('query')->toString());
            $results = array_map(static function (array $row) use ($registrar): array {
                $row['registrar'] = $registrar;

                return $row;
            }, $registrars->search($settings, $query, $registrar));

            return response()->json([
                'ok' => true,
                'query' => $query,
                'registrar' => $registrar,
                'results' => $results,
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'ok' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }
}
