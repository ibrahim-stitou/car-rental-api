<?php

namespace App\Modules\Reservation\Requests;

use App\Models\Client;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreReservationRequest extends FormRequest
{
    public function authorize(): bool { return true; }

    protected bool $isMoralClient = false;

    protected function prepareForValidation(): void
    {
        if ($this->filled('client_id')) {
            $this->isMoralClient = Client::whereKey($this->client_id)->value('client_type') === 'moral';
        }
    }

    public function rules(): array
    {
        $rules = [
            'agency_id'              => 'required|uuid|exists:agencies,id',
            // The car must belong to the agency the reservation is made from
            'vehicle_id'             => [
                'required', 'uuid',
                Rule::exists('vehicles', 'id')->where('agency_id', $this->input('agency_id'))->whereNull('deleted_at'),
            ],
            'client_id'              => 'required|uuid|exists:clients,id',
            'pickup_date'            => 'required|date',
            'return_date'            => 'required|date|after:pickup_date',
            'pickup_location'        => 'required|string|max:255',
            'return_location'        => 'required|string|max:255',
            'daily_rate'             => 'nullable|numeric|min:0',
            'hourly_rate'            => 'nullable|numeric|min:0',
            'monthly_rate'           => 'nullable|numeric|min:0',
            'discount_percentage'    => 'nullable|numeric|min:0|max:100',
            'additional_fees'        => 'nullable|numeric|min:0',
            'deposit_amount'         => 'nullable|numeric|min:0',
            'payment_method'         => 'nullable|in:cash,card,bank_transfer,online',
            'fuel_level_pickup'      => 'nullable|in:empty,quarter,half,three_quarters,full',
            'initial_mileage'        => 'nullable|integer|min:0',
            'notes'                  => 'nullable|string',
            'agent_notes'            => 'nullable|string',
            // Options de la section « Loyer » du contrat LLD corporate
            'insurance_included'         => 'nullable|boolean',
            'replacement_vehicle_included' => 'nullable|boolean',
            'replacement_vehicle'        => 'nullable|string|max:255',
            'tire_replacement'           => 'nullable|string|max:255',
            'all_risk_franchise_pct'     => 'nullable|numeric|min:0|max:100',
            'fuel_included'              => 'nullable|boolean',
            'extra_km_rate'              => 'nullable|numeric|min:0',
            'return_km'                  => 'nullable|integer|min:0',
            // Optional deposit taken at the moment of booking — recorded atomically
            // as part of reservation creation (gated by create-reservation only),
            // distinct from later payments which require the manage-payment permission.
            'initial_paid_amount'    => 'nullable|numeric|min:0.01',
            'initial_payment_method' => 'nullable|in:cash,card,bank_transfer,check,online',
        ];

        if ($this->isMoralClient) {
            // Personne morale : réservation LLD uniquement, aucun conducteur additionnel.
            $rules['rental_unit']            = 'required|in:month';
            $rules['second_driver_id']       = 'prohibited';
            $rules['second_driver_name']     = 'prohibited';
            $rules['second_driver_license']  = 'prohibited';
            $rules['second_driver_phone']    = 'prohibited';
        } else {
            $rules['rental_unit']         = 'nullable|in:day,hour,month';
            $rules['second_driver_id']    = 'nullable|uuid|exists:clients,id';
            $rules['second_driver_name']  = 'nullable|string|max:255';
            $rules['second_driver_license'] = 'nullable|string|max:100';
            $rules['second_driver_phone'] = 'nullable|string|max:30';
        }

        return $rules;
    }

    public function messages(): array
    {
        return [
            'vehicle_id.exists' => "Ce véhicule n'appartient pas à l'agence choisie.",
        ];
    }
}