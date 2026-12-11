<?php

namespace App\Support\HumanVerification;

use App\Support\Deployment\SeoDeploymentPlanRegistry;

/** Shared SEO verification configuration. Legacy key names remain a client contract. */
final class TurnstileConfiguration
{
    private const PATH = 'site_forms.turnstile.';

    public static function siteKey(): ?string
    {
        return self::key('site_key');
    }

    public static function secretKey(): ?string
    {
        return self::key('secret_key');
    }

    public static function ready(): bool
    {
        return self::siteKey() !== null && self::secretKey() !== null;
    }

    /** @return list<string> */
    public static function missingKeys(): array
    {
        $missing = [];
        foreach (['site_key', 'secret_key'] as $key) {
            if (self::key($key) === null) {
                $missing[] = self::PATH.$key;
            }
        }
        return $missing;
    }

    public static function timeoutSeconds(): int
    {
        return max(1, (int) config(self::PATH.'timeout_seconds', 5));
    }

    public static function maxAgeSeconds(): int
    {
        return max(30, (int) config(self::PATH.'max_age_seconds', 300));
    }

    public static function declare(SeoDeploymentPlanRegistry $registry): void
    {
        $registry->register(self::class, 'human_verification', [
            ['key' => 'ENGAGE_SEO_FORMS_TURNSTILE_SITE_KEY', 'secret' => false],
            ['key' => 'ENGAGE_SEO_FORMS_TURNSTILE_SECRET_KEY', 'secret' => true],
        ], ['human_verification.turnstile_setup']);
    }

    private static function key(string $key): ?string
    {
        $value = config(self::PATH.$key);
        return is_string($value) && trim($value) !== '' ? $value : null;
    }
}
