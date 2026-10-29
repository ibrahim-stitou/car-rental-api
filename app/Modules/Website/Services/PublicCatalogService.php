<?php

namespace App\Modules\Website\Services;

use App\Models\Agency;
use App\Models\Vehicle;
use App\Models\WebsiteExtra;
use App\Modules\Reservation\Services\VehicleAvailabilityService;
use App\Modules\Setting\Services\SettingService;
use App\Modules\Website\Support\Translations;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;

/**
 * Read side of the public website: catalogue, agencies, conditions, quotes.
 */
class PublicCatalogService
{
    /** Same rule as Vehicle::website_price (an override of 0 means "none"). */
    public const PRICE_SQL = 'COALESCE(NULLIF(vehicles.website_price_override, 0), vehicles.daily_rate)';

    public const SORTS = ['recommended', 'price_asc', 'price_desc', 'newest'];

    public function __construct(
        protected SettingService $settings,
        protected VehicleAvailabilityService $availability,
    ) {}

    // ─── Vehicles ───────────────────────────────────────────────────────────

    public function searchVehicles(array $filters, int $perPage = 12): LengthAwarePaginator
    {
        $query = Vehicle::published()
            ->with(['agency:id,slug,name,city', 'media'])
            ->when($filters['agency'] ?? null, fn (Builder $q, $slug) => $q->whereHas('agency', fn ($a) => $a->where('slug', $slug)))
            ->when($filters['category'] ?? null, fn (Builder $q, $v) => $q->whereIn('category', (array) $v))
            ->when($filters['transmission'] ?? null, fn (Builder $q, $v) => $q->where('transmission', $v))
            ->when($filters['fuel_type'] ?? null, fn (Builder $q, $v) => $q->whereIn('fuel_type', (array) $v))
            ->when($filters['seats'] ?? null, fn (Builder $q, $v) => $q->where('seats', '>=', (int) $v))
            ->when($filters['price_min'] ?? null, fn (Builder $q, $v) => $q->whereRaw(self::PRICE_SQL . ' >= ?', [(float) $v]))
            ->when($filters['price_max'] ?? null, fn (Builder $q, $v) => $q->whereRaw(self::PRICE_SQL . ' <= ?', [(float) $v]))
            ->when(! empty($filters['featured']), fn (Builder $q) => $q->where('website_featured', true));

        if ($this->hasPeriod($filters)) {
            [$pickup, $return] = [$filters['pickup_at'], $filters['return_at']];

            ! empty($filters['available_only'])
                ? $this->availability->scopeAvailable($query, $pickup, $return)
                : $this->availability->withAvailabilityFlag($query, $pickup, $return);
        }

        match ($filters['sort'] ?? 'recommended') {
            'price_asc'  => $query->orderByRaw(self::PRICE_SQL . ' asc'),
            'price_desc' => $query->orderByRaw(self::PRICE_SQL . ' desc'),
            'newest'     => $query->orderByDesc('year')->orderByDesc('created_at'),
            default      => $query->orderByDesc('website_featured')->orderBy('website_sort_order')->orderByDesc('created_at'),
        };

        return $query->paginate(min(max($perPage, 1), 48));
    }

    public function findVehicle(string $slug): Vehicle
    {
        return Vehicle::published()
            ->where('website_slug', $slug)
            ->with(['agency' => fn ($q) => $q->with(['pickupPoints' => fn ($p) => $p->active()]), 'media'])
            ->firstOrFail();
    }

    public function similarVehicles(Vehicle $vehicle, int $limit = 4): Collection
    {
        return Vehicle::published()
            ->where('id', '!=', $vehicle->id)
            ->where('category', $vehicle->category)
            ->with(['agency:id,slug,name,city', 'media'])
            ->orderByDesc('website_featured')
            ->orderByRaw('ABS(' . self::PRICE_SQL . ' - ?)', [$vehicle->website_price])
            ->limit($limit)
            ->get();
    }

    public function isAvailable(Vehicle $vehicle, $pickupAt, $returnAt): bool
    {
        return $this->availability->isAvailable($vehicle, $pickupAt, $returnAt);
    }

    // ─── Agencies ───────────────────────────────────────────────────────────

    public function agencies(): Collection
    {
        return $this->agencyQuery()->orderBy('website_sort_order')->orderBy('name')->get();
    }

    public function findAgency(string $slug): Agency
    {
        return $this->agencyQuery()->where('slug', $slug)->firstOrFail();
    }

    private function agencyQuery(): Builder
    {
        return Agency::published()
            ->with(['pickupPoints' => fn ($q) => $q->active(), 'media'])
            ->withCount(['vehicles as published_vehicles_count' => fn ($q) => $q->where('is_active', true)->where('show_on_website', true)]);
    }

    // ─── Settings ───────────────────────────────────────────────────────────

    public function extras(): Collection
    {
        return WebsiteExtra::active()->get();
    }

    public function siteSettings(string $locale): array
    {
        $public  = $this->settings->getPublicSettings();
        $website = $this->localize($public['website'] ?? [], $locale);

        return [
            'company'    => $public['company'] ?? [],
            'website'    => $website,
            'conditions' => $this->localize($this->settings->getGroup('rental_conditions'), $locale),
            'locales'    => config('website.locales'),
        ];
    }

    public function showPrices(): bool
    {
        return $this->websiteFlag('show_prices');
    }

    public function bookingEnabled(): bool
    {
        return $this->websiteFlag('booking_enabled');
    }

    /** Website on/off setting, enabled when missing ("false" strings included). */
    private function websiteFlag(string $key): bool
    {
        $value = $this->settings->getGroup('website')[$key] ?? true;

        return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? true;
    }

    /** Global rental conditions overridden by the vehicle's own values. */
    public function conditionsFor(Vehicle $vehicle, string $locale): array
    {
        $global = $this->settings->getGroup('rental_conditions');

        $policy = $vehicle->mileage_policy ?? ($global['mileage_policy'] ?? 'unlimited');

        return [
            'min_driver_age'        => $vehicle->min_driver_age ?? (int) ($global['min_driver_age'] ?? 21),
            'min_license_years'     => $vehicle->min_license_years ?? (int) ($global['min_license_years'] ?? 2),
            'deposit_amount'        => $this->depositFor($vehicle, $global),
            'mileage_policy'        => $policy,
            'mileage_limit_per_day' => $policy === 'limited'
                ? ($vehicle->mileage_limit_per_day ?? ((int) ($global['mileage_limit_per_day'] ?? 0) ?: null))
                : null,
            'required_documents'    => Translations::pick($global['required_documents'] ?? null, $locale),
            'fuel_policy'           => Translations::pick($global['fuel_policy'] ?? null, $locale),
            'additional_terms'      => Translations::pick($global['additional_terms'] ?? null, $locale) ?: null,
        ];
    }

    // ─── Quote ──────────────────────────────────────────────────────────────

    /**
     * Server-side estimate (never trusted from the browser). Same day rule as
     * Reservation::calculateTotal(): any started 24h period is due in full.
     * Delivery and one-way fees are not priced: they "may apply".
     *
     * @param array<string,int> $extras code => quantity
     */
    public function quote(Vehicle $vehicle, $pickupAt, $returnAt, array $extras, string $locale, bool $delivery = false, bool $oneWay = false): array
    {
        $pickup = Carbon::parse($pickupAt);
        $return = Carbon::parse($returnAt);
        $days   = max(1, (int) ceil($pickup->diffInSeconds($return) / 86400));
        $rate   = $vehicle->website_price;

        $lines = WebsiteExtra::active()->whereIn('code', array_keys($extras))->get()
            ->map(function (WebsiteExtra $extra) use ($extras, $days, $locale) {
                $quantity = max(1, min((int) $extras[$extra->code], $extra->max_quantity));

                return [
                    'code'       => $extra->code,
                    'label'      => $extra->translate('label', $locale),
                    'pricing'    => $extra->pricing,
                    'quantity'   => $quantity,
                    'unit_price' => (float) $extra->price,
                    'total'      => $extra->totalFor($days, $quantity),
                ];
            })->values();

        $rentalTotal = round($rate * $days, 2);
        $extrasTotal = round($lines->sum('total'), 2);
        $website     = $this->settings->getGroup('website');

        return [
            'days'            => $days,
            'price_per_day'   => $rate,
            'rental_total'    => $rentalTotal,
            'extras'          => $lines->all(),
            'extras_total'    => $extrasTotal,
            'estimated_total' => round($rentalTotal + $extrasTotal, 2),
            'deposit_amount'  => $this->depositFor($vehicle),
            'currency'        => 'MAD',
            'fees_may_apply'  => ['delivery' => $delivery, 'one_way' => $oneWay],
            'notices'         => array_values(array_filter([
                $delivery ? Translations::pick($website['delivery_fee_notice'] ?? null, $locale) : null,
                $oneWay ? Translations::pick($website['one_way_fee_notice'] ?? null, $locale) : null,
            ])),
        ];
    }

    /** Hides amounts from a quote when prices are disabled on the website. */
    public function forDisplay(array $quote): array
    {
        if (! $this->showPrices()) {
            foreach (['price_per_day', 'rental_total', 'extras_total', 'estimated_total'] as $key) {
                $quote[$key] = null;
            }
            $quote['extras'] = array_map(fn ($line) => [...$line, 'unit_price' => null, 'total' => null], $quote['extras']);
        }

        return $quote;
    }

    // ─── Helpers ────────────────────────────────────────────────────────────

    public function hasPeriod(array $filters): bool
    {
        return ! empty($filters['pickup_at']) && ! empty($filters['return_at']);
    }

    private function depositFor(Vehicle $vehicle, ?array $global = null): float
    {
        $global ??= $this->settings->getGroup('rental_conditions');

        foreach ([$vehicle->website_deposit_amount, $vehicle->deposit_amount, $global['default_deposit_amount'] ?? 0] as $amount) {
            if ((float) $amount > 0) {
                return (float) $amount;
            }
        }

        return 0.0;
    }

    private function localize(array $values, string $locale): array
    {
        return array_map(fn ($value) => Translations::pick($value, $locale), $values);
    }
}
