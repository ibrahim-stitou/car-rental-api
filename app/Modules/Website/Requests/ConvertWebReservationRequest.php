<?php

namespace App\Modules\Website\Requests;

use App\Models\WebReservation;
use App\Modules\Reservation\Requests\StoreReservationRequest;
use App\Modules\Website\Services\WebReservationService;

/**
 * Same rules as the admin reservation form. Fields not sent are taken from
 * the website request (vehicle, dates, agency, locations, agreed price…);
 * client_id stays required: link an existing client or create it first.
 */
class ConvertWebReservationRequest extends StoreReservationRequest
{
    protected function prepareForValidation(): void
    {
        $webReservation = WebReservation::find($this->route('id'));

        if ($webReservation) {
            $defaults = app(WebReservationService::class)->conversionDefaults($webReservation);
            $sent     = array_filter($this->all(), fn ($value) => $value !== null && $value !== '');

            $this->merge(array_diff_key(array_filter($defaults, fn ($value) => $value !== null), $sent));
        }

        parent::prepareForValidation();
    }
}
