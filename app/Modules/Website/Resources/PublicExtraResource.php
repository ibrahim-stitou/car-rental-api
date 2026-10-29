<?php

namespace App\Modules\Website\Resources;

use App\Modules\Website\Services\PublicCatalogService;
use App\Modules\Website\Support\WebsiteClient;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PublicExtraResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $locale = WebsiteClient::locale($request);

        return [
            'code'         => $this->code,
            'label'        => $this->translate('label', $locale),
            'description'  => $this->translate('description', $locale),
            'pricing'      => $this->pricing,
            'price'        => app(PublicCatalogService::class)->showPrices() ? (float) $this->price : null,
            'max_quantity' => $this->max_quantity,
        ];
    }
}
