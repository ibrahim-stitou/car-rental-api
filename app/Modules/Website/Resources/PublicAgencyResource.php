<?php

namespace App\Modules\Website\Resources;

use App\Modules\Website\Support\PublicMedia;
use App\Modules\Website\Support\WebsiteClient;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Agency on the public website. Fiscal (ICE, RC, IF…) and bank fields are
 * never exposed.
 */
class PublicAgencyResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $locale = WebsiteClient::locale($request);

        return [
            ...$this->summary($request),
            'description'    => $this->translate('website_description', $locale),
            'email'          => $this->email,
            'phone2'         => $this->phone2,
            'country'        => $this->country,
            'google_maps_url' => $this->google_maps_url,
            'opening_hours'  => $this->opening_hours,
            'services'       => array_values($this->services ?? []),
            'logo'           => $this->getFirstMediaUrl('logo') ?: null,
            'photos'         => $this->getMedia('photos')->map(fn ($media) => PublicMedia::image($media, $this->name, ['medium', 'large']))->values(),
            'vehicles_count' => $this->published_vehicles_count ?? null,
        ];
    }

    /** Short form, embedded in a vehicle sheet. */
    public function summary(Request $request): array
    {
        $locale = WebsiteClient::locale($request);

        return [
            'slug'          => $this->slug,
            'name'          => $this->name,
            'city'          => $this->city,
            'address'       => $this->address,
            'phone'         => $this->phone,
            'whatsapp'      => $this->whatsapp,
            'latitude'      => $this->latitude !== null ? (float) $this->latitude : null,
            'longitude'     => $this->longitude !== null ? (float) $this->longitude : null,
            'pickup_points' => $this->pickupPoints
                ->where('is_active', true)
                ->map(fn ($point) => [
                    'id'      => $point->id,
                    'name'    => $point->translate('name', $locale),
                    'type'    => $point->type,
                    'address' => $point->address,
                ])->values(),
        ];
    }
}
