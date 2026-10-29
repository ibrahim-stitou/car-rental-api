<?php

namespace App\Modules\Website\Resources;

use App\Modules\Website\Services\WebReservationService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Website request as seen by the back-office.
 */
class WebReservationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $digits = preg_replace('/\D+/', '', (string) $this->phone);

        return [
            'id'                 => $this->id,
            'reference'          => $this->reference,
            'status'             => $this->status,
            'is_open'            => $this->is_open,
            'is_late'            => $this->status === 'new'
                && $this->created_at?->lt(now()->subMinutes(WebReservationService::RESPONSE_DELAY_MINUTES)),

            'first_name'         => $this->first_name,
            'last_name'          => $this->last_name,
            'full_name'          => $this->full_name,
            'email'              => $this->email,
            'phone'              => $this->phone,
            'whatsapp_url'       => $digits ? "https://wa.me/{$digits}?text=" . rawurlencode("Bonjour {$this->first_name}, concernant votre demande {$this->reference} sur Itiban Rent Car") : null,
            'driver_age'         => $this->driver_age,
            'flight_number'      => $this->flight_number,
            'locale'             => $this->locale,

            'pickup_date'        => $this->pickup_date?->toISOString(),
            'return_date'        => $this->return_date?->toISOString(),
            'days'               => $this->days,
            'is_one_way'         => $this->is_one_way,
            'delivery_requested' => $this->delivery_requested,
            'delivery_address'   => $this->delivery_address,
            'message'            => $this->message,
            'extras'             => $this->extras ?? [],
            'estimated_total'    => $this->estimated_total !== null ? (float) $this->estimated_total : null,
            'currency'           => $this->currency,

            'vehicle'            => $this->whenLoaded('vehicle', fn () => $this->vehicle ? [
                'id'                  => $this->vehicle->id,
                'full_name'           => $this->vehicle->full_name,
                'registration_number' => $this->vehicle->registration_number,
                'category'            => $this->vehicle->category,
                'website_slug'        => $this->vehicle->website_slug,
                'website_price'       => $this->vehicle->website_price,
                'photo'               => $this->vehicle->websitePhotos()->first()?->getFullUrl(),
            ] : null),
            'agency'             => $this->whenLoaded('agency', fn () => $this->agency?->only(['id', 'name', 'city'])),
            'return_agency'      => $this->whenLoaded('returnAgency', fn () => $this->returnAgency?->only(['id', 'name', 'city'])),
            'pickup_point'       => $this->whenLoaded('pickupPoint', fn () => $this->pickupPoint ? [
                'id'   => $this->pickupPoint->id,
                'name' => $this->pickupPoint->translate('name', 'fr'),
                'type' => $this->pickupPoint->type,
            ] : null),
            'client'             => $this->whenLoaded('client', fn () => $this->client ? [
                'id'        => $this->client->id,
                'full_name' => $this->client->full_name,
                'phone'     => $this->client->phone,
            ] : null),
            'reservation'        => $this->whenLoaded('reservation', fn () => $this->reservation?->only(['id', 'reservation_number', 'status', 'total_amount'])),

            'assigned_to'        => $this->whenLoaded('assignee', fn () => $this->assignee ? ['id' => $this->assignee->id, 'full_name' => $this->assignee->full_name] : null),
            'handled_by'         => $this->whenLoaded('handler', fn () => $this->handler ? ['id' => $this->handler->id, 'full_name' => $this->handler->full_name] : null),
            'contacted_at'       => $this->contacted_at?->toISOString(),
            'handled_at'         => $this->handled_at?->toISOString(),
            'rejection_code'     => $this->rejection_code,
            'rejection_reason'   => $this->rejection_reason,
            'payment_status'     => $this->payment_status,
            'utm'                => $this->utm,
            'ip_address'         => $this->ip_address,
            'created_at'         => $this->created_at?->toISOString(),

            'events'             => $this->whenLoaded('events', fn () => $this->events->map(fn ($event) => [
                'id'         => $event->id,
                'type'       => $event->type,
                'outcome'    => $event->outcome,
                'body'       => $event->body,
                'meta'       => $event->meta,
                'user'       => $event->user ? ['id' => $event->user->id, 'full_name' => $event->user->full_name] : null,
                'created_at' => $event->created_at?->toISOString(),
            ])),
        ];
    }
}
