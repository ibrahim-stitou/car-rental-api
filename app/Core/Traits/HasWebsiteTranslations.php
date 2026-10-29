<?php

namespace App\Core\Traits;

/**
 * Reads translatable JSON attributes stored as {fr, ar, en}.
 * Falls back to French, then to the first non-empty value.
 */
trait HasWebsiteTranslations
{
    public const WEBSITE_LOCALES  = ['fr', 'ar', 'en'];
    public const FALLBACK_LOCALE  = 'fr';

    public function translate(string $attribute, ?string $locale = null): ?string
    {
        $values = $this->getAttribute($attribute);

        if (! is_array($values)) {
            return filled($values) ? (string) $values : null;
        }

        $locale = in_array($locale, self::WEBSITE_LOCALES, true) ? $locale : self::FALLBACK_LOCALE;

        foreach ([$locale, self::FALLBACK_LOCALE] as $candidate) {
            if (filled($values[$candidate] ?? null)) {
                return $values[$candidate];
            }
        }

        return collect($values)->first(fn ($value) => filled($value));
    }

    /** Locales for which the attribute has no value. */
    public function missingTranslations(string $attribute): array
    {
        $values = $this->getAttribute($attribute);

        return array_values(array_filter(
            self::WEBSITE_LOCALES,
            fn ($locale) => ! is_array($values) || blank($values[$locale] ?? null)
        ));
    }
}
