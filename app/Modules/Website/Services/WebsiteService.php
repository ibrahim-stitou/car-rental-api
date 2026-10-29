<?php

namespace App\Modules\Website\Services;

use App\Models\Client;
use App\Models\Reservation;
use App\Models\Vehicle;
use App\Models\WebReservation;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;

class WebsiteService
{
    // ─── Admin ───────────────────────────────────────────────────────────────

    public function listWebReservations(array $filters = [], int $perPage = 15): LengthAwarePaginator
    {
        return WebReservation::with('vehicle')
            ->when($filters['status'] ?? null, fn($q, $v) => $q->where('status', $v))
            ->when($filters['vehicle_id'] ?? null, fn($q, $v) => $q->where('vehicle_id', $v))
            ->latest()
            ->paginate($perPage);
    }

    public function findWebReservation(string $id): WebReservation
    {
        return WebReservation::with(['vehicle', 'reservation'])->findOrFail($id);
    }

    public function approve(string $id, array $extra = []): WebReservation
    {
        return DB::transaction(function () use ($id, $extra) {
            $webRes = WebReservation::findOrFail($id);

            if (! $webRes->is_open) {
                abort(422, 'Cette demande ne peut plus être approuvée.');
            }

            // Find or create client
            $client = Client::firstOrCreate(
                ['email' => $webRes->email],
                [
                    'agency_id'  => $webRes->vehicle->agency_id,
                    'first_name' => $webRes->first_name,
                    'last_name'  => $webRes->last_name,
                    'phone'      => $webRes->phone,
                    'is_active'  => true,
                ]
            );

            $vehicle  = $webRes->vehicle;
            $days     = $webRes->days;
            $price    = $vehicle->website_price_override ?? $vehicle->daily_rate;
            $total    = $price * $days;

            // Create reservation
            $reservation = Reservation::create([
                'agency_id'      => $vehicle->agency_id,
                'vehicle_id'     => $webRes->vehicle_id,
                'client_id'      => $client->id,
                'pickup_date'    => $webRes->pickup_date,
                'return_date'    => $webRes->return_date,
                'pickup_location'=> $webRes->pickup_location ?? '',
                'return_location'=> $webRes->pickup_location ?? '',
                'daily_rate'     => $price,
                'total_days'     => $days,
                'subtotal'       => $total,
                'total_amount'   => $total,
                'status'         => 'confirmed',
                'payment_status' => 'pending',
                'notes'          => 'Réservation web — ' . ($webRes->message ?? ''),
                ...$extra,
            ]);

            $webRes->update([
                'status'         => WebReservation::STATUS_CONVERTED,
                'reservation_id' => $reservation->id,
            ]);

            return $webRes->fresh(['vehicle', 'reservation']);
        });
    }

    public function reject(string $id, string $reason): WebReservation
    {
        $webRes = WebReservation::findOrFail($id);

        if (! $webRes->is_open) {
            abort(422, 'Cette demande ne peut plus être rejetée.');
        }

        $webRes->update(['status' => WebReservation::STATUS_REJECTED, 'rejection_reason' => $reason]);
        return $webRes;
    }

    public function websiteVehicles(array $filters = [], int $perPage = 15): LengthAwarePaginator
    {
        return Vehicle::query()
            ->when($filters['agency_id'] ?? null, fn($q, $v) => $q->where('agency_id', $v))
            ->when(isset($filters['show_on_website']), fn($q) => $q->where('show_on_website', $filters['show_on_website']))
            ->with('agency:id,name')
            ->latest()
            ->paginate($perPage);
    }

    public function updateVehicleWebsite(string $id, array $data): Vehicle
    {
        $vehicle = Vehicle::findOrFail($id);
        $vehicle->update($data);
        return $vehicle->fresh();
    }

    public function stats(): array
    {
        return [
            'total_requests'     => WebReservation::count(),
            'new'                => WebReservation::where('status', WebReservation::STATUS_NEW)->count(),
            'contacted'          => WebReservation::where('status', WebReservation::STATUS_CONTACTED)->count(),
            'rejected'           => WebReservation::where('status', WebReservation::STATUS_REJECTED)->count(),
            'converted'          => WebReservation::where('status', WebReservation::STATUS_CONVERTED)->count(),
            'vehicles_on_site'   => Vehicle::where('show_on_website', true)->where('is_active', true)->count(),
            'today_requests'     => WebReservation::whereDate('created_at', today())->count(),
        ];
    }
}
