<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CloudflareAbuseReport extends Model
{
    protected $fillable = [
        'cloudflare_account_id',
        'cf_report_id',
        'domain',
        'type',
        'status',
        'reporter_kind',
        'reporter_label',
        'offer_id',
        'user_id',
        'payload',
        'notified_at',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'notified_at' => 'datetime',
        ];
    }

    public function offer(): BelongsTo
    {
        return $this->belongsTo(Offer::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @param  array<string, mixed>|null  $submitter
     * @return array{kind: string, label: string}
     */
    public static function classifySubmitter(mixed $submitter): array
    {
        if (! is_array($submitter)) {
            return ['kind' => 'anonymous', 'label' => 'анонім'];
        }

        $company = trim((string) ($submitter['company'] ?? ''));
        $name = trim((string) ($submitter['name'] ?? ''));
        $email = strtolower(trim((string) ($submitter['email'] ?? '')));
        $emailDomain = strtolower(trim((string) ($submitter['email_domain'] ?? '')));
        if ($emailDomain === '' && str_contains($email, '@')) {
            $emailDomain = ltrim((string) strrchr($email, '@'), '@');
        }

        $hay = strtolower(trim($company.' '.$name.' '.$emailDomain));
        $known = [
            'netcraft' => 'Netcraft',
            'phishtank' => 'PhishTank',
            'apwg' => 'APWG',
            'safe browsing' => 'Google',
            'opendns' => 'OpenDNS',
        ];
        foreach ($known as $needle => $label) {
            if ($hay !== '' && str_contains($hay, $needle)) {
                return ['kind' => 'company', 'label' => $label];
            }
        }
        if ($emailDomain === 'google.com' || str_contains($hay, 'google')) {
            return ['kind' => 'company', 'label' => 'Google'];
        }
        if (str_contains($hay, 'microsoft')) {
            return ['kind' => 'company', 'label' => 'Microsoft'];
        }

        if ($company !== '') {
            return ['kind' => 'company', 'label' => mb_substr($company, 0, 80)];
        }
        if ($emailDomain !== '') {
            return ['kind' => 'company', 'label' => $emailDomain];
        }
        if ($name !== '' && preg_match('/^(anonymous|redacted|unknown|n\/a)$/i', $name) !== 1) {
            return ['kind' => 'company', 'label' => mb_substr($name, 0, 80)];
        }

        return ['kind' => 'anonymous', 'label' => 'анонім'];
    }

    public function reporterLine(): string
    {
        $kind = $this->reporter_kind ?: 'anonymous';
        $label = trim((string) ($this->reporter_label ?: 'анонім'));

        if ($kind === 'company') {
            return 'компанія · '.$label;
        }

        return 'анонім';
    }

    public static function openForOffer(Offer $offer): bool
    {
        $domain = strtolower(trim((string) $offer->domain));
        if ($domain === '') {
            return false;
        }

        return self::query()
            ->where(function ($query) use ($offer, $domain): void {
                $query->where('offer_id', $offer->id)
                    ->orWhereRaw('LOWER(domain) = ?', [$domain]);
            })
            ->where('created_at', '>=', now()->subDays(7))
            ->exists();
    }
}
