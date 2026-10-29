<?php

namespace App\Modules\Website\Resources;

use App\Modules\Website\Services\WebsiteCatalogService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * Website sheet of a vehicle in the back-office: raw translatable values
 * ({fr, ar, en}) for editing, photos with their order, and the checklist.
 */
class WebsiteVehicleResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'                        => $this->id,
            'full_name'                 => $this->full_name,
            'registration_number'       => $this->registration_number,
            'brand'                     => $this->brand,
            'model'                     => $this->model,
            'year'                      => $this->year,
            'category'                  => $this->category,
            'fuel_type'                 => $this->fuel_type,
            'transmission'              => $this->transmission,
            'seats'                     => $this->seats,
            'status'                    => $this->status,
            'is_active'                 => $this->is_active,
            'agency'                    => $this->agency?->only(['id', 'name', 'city', 'show_on_website']),

            'show_on_website'           => $this->show_on_website,
            'website_published_at'      => $this->website_published_at?->toISOString(),
            'website_slug'              => $this->website_slug,
            'website_title'             => $this->website_title ?? [],
            'website_short_description' => $this->website_short_description ?? [],
            'website_long_description'  => $this->website_long_description ?? [],
            'doors'                     => $this->doors,
            'luggage_large'             => $this->luggage_large,
            'luggage_small'             => $this->luggage_small,
            'has_ac'                    => $this->has_ac,
            'features'                  => $this->features ?? [],
            'website_featured'          => $this->website_featured,
            'website_sort_order'        => $this->website_sort_order,

            'daily_rate'                => (float) $this->daily_rate,
            'website_price_override'    => $this->website_price_override !== null ? (float) $this->website_price_override : null,
            'website_price'             => $this->website_price,
            'deposit_amount'            => (float) $this->deposit_amount,
            'website_deposit_amount'    => $this->website_deposit_amount !== null ? (float) $this->website_deposit_amount : null,
            'min_driver_age'            => $this->min_driver_age,
            'min_license_years'         => $this->min_license_years,
            'mileage_policy'            => $this->mileage_policy,
            'mileage_limit_per_day'     => $this->mileage_limit_per_day,

            'photos'                    => $this->websitePhotos()->map(fn (Media $media) => self::photo($media))->values(),
            'checklist'                 => app(WebsiteCatalogService::class)->vehicleChecklist($this->resource),
            'public_url'                => rtrim(config('website.url'), '/') . "/fr/voitures/{$this->website_slug}",
        ];
    }

    public static function photo(Media $media): array
    {
        return [
            'id'       => $media->id,
            'url'      => $media->getFullUrl(),
            'thumb'    => $media->hasGeneratedConversion('thumb') ? $media->getFullUrl('thumb') : $media->getFullUrl(),
            'alt'      => $media->getCustomProperty('alt'),
            'is_cover' => (bool) $media->getCustomProperty('is_cover'),
            'order'    => $media->order_column,
        ];
    }
}
