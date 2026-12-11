<?php

namespace App\Support;

use App\Models\UserSetting;
use RuntimeException;

final class DomainRegistrar
{
    public const DYNADOT = 'dynadot';

    public const NAMESILO = 'namesilo';

    /**
     * @return list<string>
     */
    public static function ids(): array
    {
        return [self::DYNADOT, self::NAMESILO];
    }

    public static function normalize(?string $value): string
    {
        $value = strtolower(trim((string) $value));

        return $value === self::NAMESILO ? self::NAMESILO : self::DYNADOT;
    }

    public static function label(string $registrar): string
    {
        return match (self::normalize($registrar)) {
            self::NAMESILO => 'NameSilo',
            default => 'Dynadot',
        };
    }

    public static function settingsHaveKey(?UserSetting $settings, string $registrar): bool
    {
        if ($settings === null) {
            return false;
        }

        return match (self::normalize($registrar)) {
            self::NAMESILO => filled($settings->namesilo_api_key),
            default => filled($settings->dynadot_api_key),
        };
    }

    public static function missingKeyMessage(string $registrar): string
    {
        return match (self::normalize($registrar)) {
            self::NAMESILO => 'Збережіть NameSilo API key у налаштуваннях.',
            default => 'Збережіть Dynadot API key у налаштуваннях.',
        };
    }

    public static function assertReadyToBuy(UserSetting $settings, string $registrar): void
    {
        $registrar = self::normalize($registrar);

        if (! self::settingsHaveKey($settings, $registrar)) {
            throw new RuntimeException(self::missingKeyMessage($registrar));
        }

        if ($registrar === self::DYNADOT && ! filled($settings->dynadot_contact_id)) {
            throw new RuntimeException(
                'Вкажіть Dynadot Contact ID у налаштуваннях (Мои домены → Контактные записи).',
            );
        }
    }

    public static function other(string $registrar): string
    {
        return self::normalize($registrar) === self::NAMESILO ? self::DYNADOT : self::NAMESILO;
    }

    public static function isNotInAccountError(?string $message): bool
    {
        if ($message === null || $message === '') {
            return false;
        }

        $normalized = strtolower($message);

        return str_contains($normalized, 'not in your account')
            || str_contains($normalized, 'could not find')
            || str_contains($normalized, 'не в цьому акаунті')
            || str_contains($normalized, 'no such domain')
            || str_contains($normalized, 'is not active');
    }
}
