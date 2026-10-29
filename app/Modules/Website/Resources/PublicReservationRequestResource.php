<?php

namespace App\Modules\Website\Resources;

use App\Models\WebReservation;
use App\Modules\Website\Support\PublicMedia;
use App\Modules\Website\Support\WebsiteClient;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * What the visitor sees of their own request (confirmation and tracking page).
 * Reachable only with the secret tracking token: minimal personal data.
 */
class PublicReservationRequestResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $locale = WebsiteClient::locale($request);
        $title  = $this->vehicle?->translate('website_title', $locale) ?: $this->vehicle?->full_name;

        return [
            'reference'          => $this->reference,
            'tracking_token'     => $this->tracking_token,
            'status'             => $this->status,
            'can_cancel'         => in_array($this->status, WebReservation::OPEN_STATUSES, true),
            'first_name'         => $this->first_name,
            'pickup_at'          => $this->pickup_date?->toIso8601String(),
            'return_at'          => $this->return_date?->toIso8601String(),
            'days'               => $this->days,
            'vehicle'            => $this->vehicle ? [
                'slug'  => $this->vehicle->website_slug,
                'title' => $title,
                'cover' => PublicMedia::image($this->vehicle->websitePhotos()->first(), $title, ['thumb', 'medium']),
            ] : null,
            'agency'             => $this->agency ? [
                'slug'     => $this->agency->slug,
                'name'     => $this->agency->name,
                'city'     => $this->agency->city,
                'phone'    => $this->agency->phone,
                'whatsapp' => $this->agency->whatsapp,
            ] : null,
            'return_agency'      => $this->returnAgency ? [
                'slug' => $this->returnAgency->slug,
                'name' => $this->returnAgency->name,
                'city' => $this->returnAgency->city,
            ] : null,
            'pickup_point'       => $this->pickupPoint?->translate('name', $locale),
            'delivery_requested' => $this->delivery_requested,
            'extras'             => $this->extras ?? [],
            'estimated_total'    => $this->estimated_total !== null ? (float) $this->estimated_total : null,
            'currency'           => $this->currency,
            'payment_status'     => $this->payment_status,
            'created_at'         => $this->created_at?->toIso8601String(),
        ];
    }
}
