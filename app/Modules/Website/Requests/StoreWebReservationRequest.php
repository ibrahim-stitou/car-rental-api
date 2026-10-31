<?php

namespace App\Modules\Website\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Reservation request sent from the public website. Business rules
 * (availability, lead time, driver age…) are checked in ReservationRequestService.
 */
class StoreWebReservationRequest extends FormRequest
{
    public function authorize(): bool { return true; }

    public function rules(): array
    {
        return [
            'vehicle'            => 'required|string|max:255',
            'return_agency'      => 'nullable|string|max:255',
            'pickup_point_id'    => 'nullable|uuid',
            'delivery_requested' => 'nullable|boolean',
            // A delivery needs either one of the agency's pickup points or a free address
            'delivery_address'   => [
                'nullable',
                Rule::requiredIf(fn () => $this->boolean('delivery_requested') && blank($this->input('pickup_point_id'))),
                'string',
                'max:255',
            ],
            'pickup_at'          => 'required|date',
            'return_at'          => 'required|date|after:pickup_at',
            'first_name'         => 'required|string|max:100',
            'last_name'          => 'required|string|max:100',
            'email'              => 'required|email|max:200',
            'phone'              => ['required', 'string', 'max:30', 'regex:/^\+?[0-9\s().\-]{8,25}$/'],
            'driver_age'         => 'required|integer|min:18|max:99',
            'flight_number'      => 'nullable|string|max:20',
            'message'            => 'nullable|string|max:1000',
            'extras'             => 'nullable|array|max:20',
            'extras.*.code'      => 'required|string|max:50|distinct',
            'extras.*.quantity'  => 'nullable|integer|min:1|max:10',
            'locale'             => 'nullable|in:fr,ar,en',
            'consent'            => 'accepted',
            'turnstile_token'    => 'nullable|string|max:4096',
            'utm'                => 'nullable|array:source,medium,campaign,term,content',
            'utm.*'              => 'nullable|string|max:150',
            // Honeypot: hidden field that humans leave empty
            'website'            => 'prohibited',
        ];
    }

    public function messages(): array
    {
        return [
            'website.prohibited' => 'bot_detected',
            'consent.accepted'   => 'consent_required',
            'delivery_address.required' => 'delivery_address_required',
        ];
    }
}
