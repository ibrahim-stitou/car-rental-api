<?php

namespace App\Modules\Website\Services;

use App\Models\Setting;
use App\Models\WebsiteExtra;
use App\Modules\Setting\Services\SettingService;
use App\Modules\Website\Jobs\RevalidateWebsite;
use Illuminate\Support\Facades\Cache;

/**
 * Website content, global rental conditions and extras. Texts shown on the
 * website can be a plain string or a {fr, ar, en} object.
 */
class WebsiteSettingsService
{
    public const CONTENT_KEYS = [
        'title', 'subtitle', 'hero_description', 'about_title', 'about_description',
        'contact_email', 'contact_phone', 'contact_address', 'whatsapp_number',
        'facebook_url', 'instagram_url', 'twitter_url',
        'meta_description', 'meta_keywords', 'primary_color',
        'booking_enabled', 'show_prices',
        'response_time_text', 'delivery_fee_notice', 'one_way_fee_notice',
    ];

    public const CONDITION_KEYS = [
        'min_driver_age', 'min_license_years', 'default_deposit_amount', 'mileage_policy', 'mileage_limit_per_day',
        'required_documents', 'fuel_policy', 'additional_terms',
    ];

    public function __construct(protected SettingService $settings) {}

    public function content(): array
    {
        return array_intersect_key($this->settings->getGroup('website'), array_flip(self::CONTENT_KEYS))
            + ['hero_image_url' => $this->settings->getGroup('website')['hero_image_url'] ?? null];
    }

    public function updateContent(array $data): array
    {
        $this->write('website', array_intersect_key($data, array_flip(self::CONTENT_KEYS)));
        RevalidateWebsite::dispatchAfterResponse(['site']);

        return $this->content();
    }

    public function conditions(): array
    {
        return $this->settings->getGroup('rental_conditions');
    }

    public function updateConditions(array $data): array
    {
        $this->write('rental_conditions', array_intersect_key($data, array_flip(self::CONDITION_KEYS)));
        RevalidateWebsite::dispatchAfterResponse(['site', 'vehicles']);

        return $this->conditions();
    }

    public function saveExtra(array $data, ?WebsiteExtra $extra = null): WebsiteExtra
    {
        $extra ??= new WebsiteExtra();
        $extra->fill($data)->save();
        RevalidateWebsite::dispatchAfterResponse(['site']);

        return $extra;
    }

    public function deleteExtra(WebsiteExtra $extra): void
    {
        $extra->delete();
        RevalidateWebsite::dispatchAfterResponse(['site']);
    }

    /** Stores each value with the type it is read back with (json, boolean, integer, string). */
    private function write(string $group, array $values): void
    {
        foreach ($values as $key => $value) {
            [$type, $stored] = match (true) {
                is_array($value) => ['json', json_encode($value, JSON_UNESCAPED_UNICODE)],
                is_bool($value)  => ['boolean', $value ? 'true' : 'false'],
                is_int($value)   => ['integer', (string) $value],
                default          => ['string', (string) $value],
            };

            Setting::updateOrCreate(['group' => $group, 'key' => $key], ['value' => $stored, 'type' => $type]);
        }

        Cache::forget('app_settings');
    }
}
