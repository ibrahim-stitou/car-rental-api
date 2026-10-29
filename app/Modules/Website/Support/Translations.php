<?php

namespace App\Modules\Website\Support;

class Translations
{
    /**
     * Picks a locale from a {fr, ar, en} value, falling back to French then to
     * the first non-empty value. Plain strings are returned as-is.
     */
    public static function pick(mixed $values, string $locale): mixed
    {
        if (! is_array($values) || ! self::isTranslatable($values)) {
            return $values;
        }

        foreach ([$locale, config('website.default_locale', 'fr')] as $candidate) {
            if (filled($values[$candidate] ?? null)) {
                return $values[$candidate];
            }
        }

        return collect($values)->first(fn ($value) => filled($value));
    }

    /** True for an array keyed only by website locales. */
    public static function isTranslatable(array $values): bool
    {
        return $values !== [] && array_diff(array_keys($values), config('website.locales', ['fr', 'ar', 'en'])) === [];
    }
}
