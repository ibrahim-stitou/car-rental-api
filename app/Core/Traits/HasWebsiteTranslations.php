<?php

namespace App\Core\Traits;

use App\Modules\Website\Support\Translations;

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
        $picked = Translations::pick($values, $locale);

        // An empty value saved as [] (or any non-text value) means "no translation"
        return is_string($picked) && $picked !== '' ? $picked : null;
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
