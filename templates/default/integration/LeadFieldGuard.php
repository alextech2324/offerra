<?php
declare(strict_types=1);

/**
 * Shared lander field limits — drop obvious bot payloads before CRM/Telegram.
 */
final class LeadFieldGuard
{
    public const FIRST_NAME_MAX_WORDS = 4;

    public const LAST_NAME_MAX_WORDS = 5;

    public const NAME_MIN_CHARS = 2;

    public const NAME_MAX_CHARS = 40;

    public const EMAIL_MIN_CHARS = 6;

    public const EMAIL_MAX_CHARS = 80;

    public const PHONE_MIN_DIGITS = 8;

    public const PHONE_MAX_DIGITS = 15;

    public static function error(string $firstName, string $lastName, string $email, string $phone): ?string
    {
        $firstName = trim($firstName);
        $lastName = trim($lastName);
        $email = trim($email);
        $phone = trim($phone);

        if ($firstName === '' || $lastName === '' || $email === '' || $phone === '') {
            return 'Missing required fields';
        }

        if (self::nameError($firstName, self::FIRST_NAME_MAX_WORDS) !== null) {
            return 'Invalid first name';
        }

        if (self::nameError($lastName, self::LAST_NAME_MAX_WORDS) !== null) {
            return 'Invalid last name';
        }

        if (self::emailError($email) !== null) {
            return 'Invalid email';
        }

        if (self::phoneError($phone) !== null) {
            return 'Invalid phone';
        }

        return null;
    }

    public static function nameError(string $name, int $maxWords): ?string
    {
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? $name);
        $len = self::charLen($name);
        $min = self::nameLooksCjk($name) ? 1 : self::NAME_MIN_CHARS;

        if ($len < $min || $len > self::NAME_MAX_CHARS) {
            return 'length';
        }

        if (preg_match('/\d/u', $name) === 1) {
            return 'digits';
        }

        if (preg_match('/^[\p{L}\p{M}\s.\'’-]+$/u', $name) !== 1) {
            return 'charset';
        }

        $words = preg_split('/\s+/u', $name, -1, PREG_SPLIT_NO_EMPTY);
        $words = is_array($words) ? $words : [];

        if ($words === [] || count($words) > $maxWords) {
            return 'words';
        }

        return null;
    }

    public static function emailError(string $email): ?string
    {
        $len = self::charLen($email);

        if ($len < self::EMAIL_MIN_CHARS || $len > self::EMAIL_MAX_CHARS) {
            return 'length';
        }

        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return 'format';
        }

        $at = strrpos($email, '@');
        if ($at === false) {
            return 'format';
        }

        $domain = strtolower(substr($email, $at + 1));
        if (! str_contains($domain, '.') || str_starts_with($domain, '.') || str_contains($domain, '..')) {
            return 'domain';
        }

        $tld = substr($domain, (int) strrpos($domain, '.') + 1);
        if (preg_match('/^[a-z]{2,24}$/', $tld) !== 1) {
            return 'tld';
        }

        if (in_array($tld, ['example', 'test', 'invalid', 'localhost'], true)) {
            return 'reserved';
        }

        return null;
    }

    public static function phoneError(string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', $phone) ?? '';
        $len = strlen($digits);

        if ($len < self::PHONE_MIN_DIGITS || $len > self::PHONE_MAX_DIGITS) {
            return 'length';
        }

        return null;
    }


    /**
     * Browser-like farm payloads. LeadProcessor silent-drops these.
     */
    public static function silentSpamReason(array $lead): ?string
    {
        if (in_array(self::clientIp(), self::blockedIps(), true)) {
            return 'FARM_IP';
        }

        if (self::ipCountryIsSkipped()) {
            return 'GEO_SKIP';
        }

        $first = strtolower(trim((string) ($lead['first_name'] ?? $lead['fname'] ?? '')));
        $last = strtolower(trim((string) ($lead['last_name'] ?? $lead['lname'] ?? '')));
        $email = strtolower(trim((string) ($lead['email'] ?? '')));
        $phone = (string) ($lead['phone'] ?? $lead['fullphone'] ?? '');
        $digits = preg_replace('/\D+/', '', $phone) ?? '';

        if (self::lastNameLooksDoubled($last)) {
            return 'FARM_NAME';
        }

        if ($digits !== '' && preg_match('/^(?:44)?0?201555/', $digits) === 1) {
            return 'FARM_PHONE';
        }

        if ($digits !== '' && self::isFarmPhone($digits)) {
            return 'FARM_PHONE';
        }

        $at = strrpos($email, '@');
        if ($at === false) {
            return null;
        }

        $local = substr($email, 0, $at);
        $domain = substr($email, $at + 1);

        if (self::plusTagLooksLikeHexFarm($local)) {
            return 'FARM_EMAIL';
        }

        if (in_array($domain, self::farmEmailDomains(), true)) {
            return 'FARM_EMAIL';
        }

        $localNorm = preg_replace('/[^a-z0-9]/', '', $local) ?? '';
        $lastFirstWord = preg_split('/\s+/u', $last, 2, PREG_SPLIT_NO_EMPTY)[0] ?? '';
        $nameKeys = array_values(array_unique(array_filter([
            preg_replace('/[^a-z]/', '', $first.$last) ?: '',
            preg_replace('/[^a-z]/', '', $first.$lastFirstWord) ?: '',
        ])));

        if (! in_array($domain, self::commonMailDomains(), true)) {
            foreach ($nameKeys as $nameKey) {
                if ($nameKey !== '' && strlen($nameKey) >= 6
                    && preg_match('/^'.preg_quote($nameKey, '/').'[0-9]{1,6}$/', $localNorm) === 1
                ) {
                    return 'FARM_EMAIL';
                }
            }
        }

        return null;
    }

    /** @return list<string> */
    private static function blockedIps(): array
    {
        return [
            '31.171.153.182',
            '87.120.103.249',
            '87.120.103.238',
        ];
    }

    private static function ipCountryIsSkipped(): bool
    {
        $cf = strtoupper(trim((string) ($_SERVER['HTTP_CF_IPCOUNTRY'] ?? '')));
        if ($cf === 'UK') {
            $cf = 'GB';
        }

        return in_array($cf, self::skipCountries(), true);
    }

    /** @return list<string> */
    private static function skipCountries(): array
    {
        return ['AL'];
    }

    private static function clientIp(): string
    {
        $cf = trim((string) ($_SERVER['HTTP_CF_CONNECTING_IP'] ?? ''));
        if (filter_var($cf, FILTER_VALIDATE_IP)) {
            return $cf;
        }

        $remote = trim((string) ($_SERVER['REMOTE_ADDR'] ?? ''));

        return filter_var($remote, FILTER_VALIDATE_IP) ? $remote : '';
    }

    private static function lastNameLooksDoubled(string $last): bool
    {
        $words = preg_split('/\s+/u', $last, -1, PREG_SPLIT_NO_EMPTY);
        $words = is_array($words) ? $words : [];
        if (count($words) < 2) {
            return false;
        }

        $a = $words[count($words) - 2];
        $b = $words[count($words) - 1];

        return $a !== '' && strtolower($a) === strtolower($b) && strlen($a) >= 4;
    }

    /**
     * Outlook/Gmail plus-tags that are only hex (farm click ids), not real filters like +shopping.
     */
    private static function plusTagLooksLikeHexFarm(string $local): bool
    {
        $plus = strrpos($local, '+');
        if ($plus === false) {
            return false;
        }

        $tag = substr($local, $plus + 1);

        return $tag !== ''
            && preg_match('/^[a-f0-9]{4,12}$/', $tag) === 1
            && preg_match('/[a-f]/', $tag) === 1;
    }

    private static function isFarmPhone(string $digits): bool
    {
        foreach (self::farmPhones() as $phone) {
            if ($digits === $phone || $digits === '44'.$phone || $digits === '0'.$phone) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> national numbers without country code */
    private static function farmPhones(): array
    {
        return [
            '1514533976',
            '2380016093',
            '1273115602',
        ];
    }

    /** @return list<string> */
    private static function farmEmailDomains(): array
    {
        return [
            'euploading.com',
            'yatdew.com',
            'goldenmarine.net',
            'orimi.co',
            'mdhmx.com',
            'projectmy.net',
            'ifastnet1.com',
            'mailrez.com',
            'webmai.co',
        ];
    }

    /** @return list<string> */
    private static function commonMailDomains(): array
    {
        return [
            'gmail.com', 'googlemail.com', 'outlook.com', 'hotmail.com', 'live.com',
            'yahoo.com', 'yahoo.co.uk', 'icloud.com', 'me.com', 'proton.me', 'protonmail.com',
            'gmx.com', 'gmx.net', 'yandex.ru', 'mail.ru', 'ukr.net', 'i.ua', 'meta.ua',
            'wp.pl', 'o2.pl', 'seznam.cz', 'libero.it', 'virgilio.it', 'orange.fr',
            'wanadoo.fr', 'free.fr', 'web.de', 't-online.de', 'qq.com', '163.com', '126.com',
        ];
    }

    private static function nameLooksCjk(string $name): bool
    {
        return preg_match('/[\p{Han}\p{Hiragana}\p{Katakana}\p{Hangul}]/u', $name) === 1;
    }

    private static function charLen(string $value): int
    {
        return function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
    }
}
