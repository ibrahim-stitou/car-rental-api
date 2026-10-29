<?php

namespace App\Modules\Website\Resources;

use App\Modules\Website\Services\PublicCatalogService;
use App\Modules\Website\Support\PublicMedia;
use App\Modules\Website\Support\WebsiteClient;
use Illuminate\Http\Request;

/**
 * Full vehicle sheet: gallery, long description, rental conditions and the
 * pickup agency with its delivery points.
 */
class PublicVehicleDetailResource extends PublicVehicleResource
{
    public function toArray(Request $request): array
    {
        $locale = WebsiteClient::locale($request);
        $card   = parent::toArray($request);

        return [
            ...$card,
            'description' => $this->translate('website_long_description', $locale),
            'photos'      => $this->websitePhotos()->map(fn ($media) => PublicMedia::image($media, $card['title']))->values(),
            'conditions'  => app(PublicCatalogService::class)->conditionsFor($this->resource, $locale),
            'agency'      => (new PublicAgencyResource($this->agency))->summary($request),
        ];
    }
}
