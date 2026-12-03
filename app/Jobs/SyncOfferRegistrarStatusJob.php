<?php

namespace App\Jobs;

use App\Models\Offer;
use App\Services\DynadotClient;
use App\Services\DynadotRegistrarSync;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

class SyncOfferRegistrarStatusJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $timeout = 40;

    public int $tries = 1;

    public int $uniqueFor = 120;

    public function __construct(public int $offerId)
    {
        $this->onQueue('dns');
    }

    public function uniqueId(): string
    {
        return 'registrar-status:'.$this->offerId;
    }

    public function handle(DynadotRegistrarSync $sync): void
    {
        $offer = Offer::query()->with('user.settings')->find($this->offerId);
        if (! $offer) {
            return;
        }

        try {
            $sync->syncOffer($offer);
        } catch (\Throwable $e) {
            Log::warning('Dynadot registrar status job failed', [
                'offer_id' => $this->offerId,
                'domain' => $offer->domain,
                'error' => DynadotClient::redactSecrets($e->getMessage()),
            ]);
        }
    }
}
