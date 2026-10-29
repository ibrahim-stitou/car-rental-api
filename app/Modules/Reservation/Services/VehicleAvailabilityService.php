<?php

namespace App\Modules\Reservation\Services;

use App\Models\Maintenance;
use App\Models\Reservation;
use App\Models\Vehicle;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * Single source of truth for "is this vehicle free on [pickup, return)?",
 * shared by the admin reservation form, the public website and the
 * conversion of website requests.
 */
class VehicleAvailabilityService
{
    /** Reservation statuses that no longer hold the vehicle. */
    public const RELEASED_STATUSES = ['cancelled', 'no_show', 'completed'];

    /** Maintenance statuses that keep the vehicle in the garage. */
    public const BLOCKING_MAINTENANCE_STATUSES = ['scheduled', 'in_progress'];

    public function conflictingReservation(string $vehicleId, $pickupDate, $returnDate, ?string $excludeId = null, array $with = []): ?Reservation
    {
        return Reservation::query()
            ->where('vehicle_id', $vehicleId)
            ->where(fn (Builder $q) => $this->overlappingReservations($q, $pickupDate, $returnDate))
            ->when($excludeId, fn ($q) => $q->where('id', '!=', $excludeId))
            ->when($with, fn ($q) => $q->with($with))
            ->first();
    }

    public function isAvailable(Vehicle $vehicle, $pickupDate, $returnDate, ?string $excludeReservationId = null): bool
    {
        if ($vehicle->status === 'out_of_service' || ! $vehicle->is_active) {
            return false;
        }

        return ! $this->conflictingReservation($vehicle->id, $pickupDate, $returnDate, $excludeReservationId)
            && ! Maintenance::query()
                ->where('vehicle_id', $vehicle->id)
                ->where(fn (Builder $q) => $this->overlappingMaintenances($q, $pickupDate, $returnDate))
                ->exists();
    }

    /** Restrict a vehicles query to the ones free on the period. */
    public function scopeAvailable(Builder $vehicles, $pickupDate, $returnDate): Builder
    {
        return $vehicles
            ->where('status', '!=', 'out_of_service')
            ->whereDoesntHave('reservations', fn (Builder $q) => $this->overlappingReservations($q, $pickupDate, $returnDate))
            ->whereDoesntHave('maintenances', fn (Builder $q) => $this->overlappingMaintenances($q, $pickupDate, $returnDate));
    }

    /** Adds a boolean `is_available_on_period` column to a vehicles query. */
    public function withAvailabilityFlag(Builder $vehicles, $pickupDate, $returnDate): Builder
    {
        return $vehicles->withExists([
            'reservations as has_reservation_conflict' => fn (Builder $q) => $this->overlappingReservations($q, $pickupDate, $returnDate),
            'maintenances as has_maintenance_conflict' => fn (Builder $q) => $this->overlappingMaintenances($q, $pickupDate, $returnDate),
        ]);
    }

    private function overlappingReservations(Builder $query, $pickupDate, $returnDate): Builder
    {
        return $query
            ->whereNotIn('status', self::RELEASED_STATUSES)
            ->where('pickup_date', '<', $returnDate)
            ->where('return_date', '>', $pickupDate);
    }

    /**
     * A maintenance occupies [maintenance_date, completion_date], or only its
     * start day when no completion date is planned yet.
     */
    private function overlappingMaintenances(Builder $query, $pickupDate, $returnDate): Builder
    {
        $pickupDay = Carbon::parse($pickupDate)->toDateString();
        $returnDay = Carbon::parse($returnDate)->toDateString();

        return $query
            ->whereIn('status', self::BLOCKING_MAINTENANCE_STATUSES)
            ->whereDate('maintenance_date', '<', $returnDay)
            ->where(fn (Builder $q) => $q
                ->whereDate('completion_date', '>=', $pickupDay)
                ->orWhere(fn (Builder $q) => $q->whereNull('completion_date')->whereDate('maintenance_date', '>=', $pickupDay)));
    }
}
