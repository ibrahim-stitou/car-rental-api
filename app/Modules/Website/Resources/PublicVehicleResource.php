<?php

namespace App\Modules\Website\Resources;

use App\Modules\Website\Services\PublicCatalogService;
use App\Modules\Website\Support\PublicMedia;
use App\Modules\Website\Support\WebsiteClient;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Vehicle card on the public website. Whitelist only: never the registration
 * number, VIN, internal id, mileage or internal notes.
 */
class PublicVehicleResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $locale = WebsiteClient::locale($request);
        $title  = $this->translate('website_title', $locale) ?: trim("{$this->brand} {$this->model}");
        $cover  = $this->websitePhotos()->first();

        return [
            'slug'              => $this->website_slug,
            'title'             => $title,
            'brand'             => $this->brand,
            'model'             => $this->model,
            'year'              => $this->year,
            'category'          => $this->category,
            'fuel_type'         => $this->fuel_type,
            'transmission'      => $this->transmission,
            'seats'             => $this->seats,
            'doors'             => $this->doors,
            'luggage_large'     => $this->luggage_large,
            'luggage_small'     => $this->luggage_small,
            'has_ac'            => $this->has_ac,
            'features'          => array_values($this->features ?? []),
            'short_description' => $this->translate('website_short_description', $locale),
            'price_per_day'     => app(PublicCatalogService::class)->showPrices() ? $this->website_price : null,
            'currency'          => 'MAD',
            'featured'          => $this->website_featured,
            'cover'             => PublicMedia::image($cover, $title),
            'agency'            => $this->whenLoaded('agency', fn () => [
                'slug' => $this->agency->slug,
                'name' => $this->agency->name,
                'city' => $this->agency->city,
            ]),
            // Present only when the search was made on a period
            'available'         => $this->when(
                array_key_exists('has_reservation_conflict', $this->resource->getAttributes()),
                fn () => ! $this->has_reservation_conflict && ! $this->has_maintenance_conflict && $this->status !== 'out_of_service'
            ),
        ];
    }
}
