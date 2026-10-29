<?php

namespace App\Modules\Website\Resources;

use App\Modules\Website\Services\WebsiteCatalogService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * Website presentation of an agency in the back-office.
 */
class WebsiteAgencyResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'                  => $this->id,
            'name'                => $this->name,
            'city'                => $this->city,
            'address'             => $this->address,
            'phone'               => $this->phone,
            'email'               => $this->email,
            'is_active'           => $this->is_active,

            'show_on_website'     => $this->show_on_website,
            'slug'                => $this->slug,
            'website_description' => $this->website_description ?? [],
            'latitude'            => $this->latitude !== null ? (float) $this->latitude : null,
            'longitude'           => $this->longitude !== null ? (float) $this->longitude : null,
            'google_maps_url'     => $this->google_maps_url,
            'whatsapp'            => $this->whatsapp,
            'opening_hours'       => $this->opening_hours ?? [],
            'services'            => $this->services ?? [],
            'website_sort_order'  => $this->website_sort_order,
            'published_vehicles_count' => $this->published_vehicles_count ?? null,

            'photos'              => $this->getMedia('photos')->sortBy('order_column')->map(fn (Media $media) => WebsiteVehicleResource::photo($media))->values(),
            'pickup_points'       => $this->pickupPoints->map(fn ($point) => [
                'id'         => $point->id,
                'name'       => $point->name,
                'type'       => $point->type,
                'address'    => $point->address,
                'latitude'   => $point->latitude !== null ? (float) $point->latitude : null,
                'longitude'  => $point->longitude !== null ? (float) $point->longitude : null,
                'is_active'  => $point->is_active,
                'sort_order' => $point->sort_order,
            ])->values(),
            'checklist'           => app(WebsiteCatalogService::class)->agencyChecklist($this->resource),
            'public_url'          => rtrim(config('website.url'), '/') . "/fr/agences/{$this->slug}",
        ];
    }
}
