<?php

namespace App\Jobs;

use App\Models\Offer;
use App\Services\OfferAvailabilityProbe;
use App\Services\PhishingEscalationService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

class EvaluatePhishingEscalationJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 180;

    public int $tries = 1;

    public function __construct(public int $offerId)
    {
        $this->onQueue('dns');
    }

    public function handle(PhishingEscalationService $escalation, OfferAvailabilityProbe $probe): void
    {
        $offer = Offer::query()->with('user.settings')->find($this->offerId);
        if ($offer === null) {
            return;
        }

        try {
            $escalation->evaluate($offer, $probe);
        } catch (\Throwable $e) {
            Log::error('phish_escalation.evaluate_failed', [
                'offer_id' => $this->offerId,
                'domain' => $offer->domain,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
