<?php

namespace App\Modules\Analytics\Services;

use App\Models\Vehicle;
use Carbon\CarbonImmutable;
use Carbon\CarbonPeriod;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Money figures of the fleet, with one definition everywhere:
 *  - cash in    = reservation payments, on their payment date (migrated history included);
 *  - cash out   = expenses, on their expense date (maintenances, claims, insurances,
 *                 vignettes and inspections are recorded as expenses);
 *  - investment = vehicle purchases, on their purchase date;
 *  - payback    = (cash in − cash out) of a vehicle ÷ its purchase price.
 */
class FinanceAnalyticsService
{
    /** Reservations that occupy the vehicle (days rented, occupancy). */
    private const RENTED_STATUSES = ['active', 'completed'];

    /** Reservations that still count as business (booked revenue, receivables). */
    private const LIVE_STATUSES = ['pending', 'confirmed', 'active', 'completed'];

    // ─── Queries ───────────────────────────────────────────────────────────

    private function payments(?string $agencyId): Builder
    {
        return DB::table('reservation_payments as p')
            ->join('reservations as r', 'r.id', '=', 'p.reservation_id')
            ->whereNull('r.deleted_at')
            ->when($agencyId, fn ($q) => $q->where('r.agency_id', $agencyId));
    }

    private function expenses(?string $agencyId): Builder
    {
        return DB::table('expenses as e')
            ->whereNull('e.deleted_at')
            ->when($agencyId, fn ($q) => $q->where('e.agency_id', $agencyId));
    }

    private function vehicles(?string $agencyId): Builder
    {
        return DB::table('vehicles as v')
            ->whereNull('v.deleted_at')
            ->when($agencyId, fn ($q) => $q->where('v.agency_id', $agencyId));
    }

    /** Days of [from, to] covered by each rented reservation, summed per group. */
    private function rentedDaysSql(CarbonImmutable $from, CarbonImmutable $to, ?string $sinceColumn = null): string
    {
        $f = $from->startOfDay()->toDateTimeString();
        $t = $to->endOfDay()->toDateTimeString();
        // Per vehicle, days before it joined the fleet are not counted (same window as its available days)
        $start = $sinceColumn ? "GREATEST(r.pickup_date, '{$f}', {$sinceColumn})" : "GREATEST(r.pickup_date, '{$f}')";

        return "SUM(GREATEST(0, TIMESTAMPDIFF(HOUR, {$start}, LEAST(COALESCE(r.actual_return_date, r.return_date), '{$t}'))) / 24)";
    }

    // ─── Fleet: one line per vehicle ──────────────────────────────────────

    /**
     * Profitability of every vehicle: all-time balance against the purchase
     * price, and activity over [from, to].
     */
    public function fleet(CarbonImmutable $from, CarbonImmutable $to, ?string $agencyId = null): array
    {
        // The agency selects the vehicles; each one then counts all its payments and expenses,
        // even when a reservation was made from another agency
        $vehicles = $this->vehicles($agencyId)
            ->leftJoin('agencies as a', 'a.id', '=', 'v.agency_id')
            ->select('v.id', 'v.brand', 'v.model', 'v.year', 'v.registration_number', 'v.category', 'v.status',
                'v.purchase_date', 'v.purchase_price', 'v.daily_rate', 'v.created_at', 'v.agency_id', 'a.name as agency_name')
            ->orderBy('v.brand')->orderBy('v.model')
            ->get();

        $revenueAll = $this->payments(null)->groupBy('r.vehicle_id')->selectRaw('r.vehicle_id, SUM(p.amount) as total')->pluck('total', 'vehicle_id');
        $expenseAll = $this->expenses(null)->whereNotNull('e.vehicle_id')->groupBy('e.vehicle_id')->selectRaw('e.vehicle_id, SUM(e.amount) as total')->pluck('total', 'vehicle_id');
        // Period figures of a vehicle only count from the day it joined the fleet (same window as its days)
        $since = 'COALESCE(pv.purchase_date, DATE(pv.created_at))';
        $revenuePeriod = $this->payments(null)->join('vehicles as pv', 'pv.id', '=', 'r.vehicle_id')
            ->whereBetween('p.payment_date', [$from->toDateString(), $to->toDateString()])->whereRaw("p.payment_date >= {$since}")
            ->groupBy('r.vehicle_id')->selectRaw('r.vehicle_id, SUM(p.amount) as total')->pluck('total', 'vehicle_id');
        $expensePeriod = $this->expenses(null)->join('vehicles as pv', 'pv.id', '=', 'e.vehicle_id')
            ->whereBetween('e.expense_date', [$from->toDateString(), $to->toDateString()])->whereRaw("e.expense_date >= {$since}")
            ->groupBy('e.vehicle_id')->selectRaw('e.vehicle_id, SUM(e.amount) as total')->pluck('total', 'vehicle_id');
        $rentedDays = DB::table('reservations as r')
            ->join('vehicles as rv', 'rv.id', '=', 'r.vehicle_id')
            ->whereNull('r.deleted_at')
            ->whereIn('r.status', self::RENTED_STATUSES)
            ->where('r.pickup_date', '<=', $to->endOfDay())
            ->whereRaw('COALESCE(r.actual_return_date, r.return_date) >= ?', [$from->startOfDay()])
            ->groupBy('r.vehicle_id')
            ->selectRaw('r.vehicle_id, ' . $this->rentedDaysSql($from, $to, 'COALESCE(rv.purchase_date, DATE(rv.created_at))') . ' as days')
            ->pluck('days', 'vehicle_id');
        // Average monthly result over the last 6 months, to estimate when the car pays back
        $recentFrom = CarbonImmutable::now()->subMonths(6)->toDateString();
        $recentIn = $this->payments(null)->where('p.payment_date', '>=', $recentFrom)->groupBy('r.vehicle_id')->selectRaw('r.vehicle_id, SUM(p.amount) as total')->pluck('total', 'vehicle_id');
        $recentOut = $this->expenses(null)->whereNotNull('e.vehicle_id')->where('e.expense_date', '>=', $recentFrom)->groupBy('e.vehicle_id')->selectRaw('e.vehicle_id, SUM(e.amount) as total')->pluck('total', 'vehicle_id');

        $periodDays = (int) max(1, round($from->startOfDay()->diffInDays($to->endOfDay()->addSecond(), true)));

        $rows = $vehicles->map(function ($v) use ($revenueAll, $expenseAll, $revenuePeriod, $expensePeriod, $rentedDays, $recentIn, $recentOut, $from, $to, $periodDays) {
            $revenue  = (float) ($revenueAll[$v->id] ?? 0);
            $expenses = (float) ($expenseAll[$v->id] ?? 0);
            $net      = $revenue - $expenses;
            $price    = $v->purchase_price !== null ? (float) $v->purchase_price : null;

            // Days the car could be rented in the period: not before it joined the fleet
            $since = CarbonImmutable::parse($v->purchase_date ?? $v->created_at)->startOfDay();
            $availableDays = $since->greaterThan($to) ? 0 : (int) max(1, round(($since->greaterThan($from) ? $since : $from->startOfDay())->diffInDays($to->endOfDay()->addSecond(), true)));
            $days = round((float) ($rentedDays[$v->id] ?? 0), 1);
            $periodRevenue = (float) ($revenuePeriod[$v->id] ?? 0);
            $monthlyNet = ((float) ($recentIn[$v->id] ?? 0) - (float) ($recentOut[$v->id] ?? 0)) / 6;
            $remaining = $price !== null ? max(0, $price - $net) : null;

            return [
                'id'                  => $v->id,
                'name'                => trim("{$v->brand} {$v->model} {$v->year}"),
                'registration_number' => $v->registration_number,
                'category'            => $v->category,
                'status'              => $v->status,
                'agency'              => ['id' => $v->agency_id, 'name' => $v->agency_name],
                'purchase_date'       => $v->purchase_date,
                'purchase_price'      => $price,
                'revenue'             => round($revenue, 2),
                'expenses'            => round($expenses, 2),
                'net'                 => round($net, 2),
                'result_after_purchase' => $price !== null ? round($net - $price, 2) : null,
                'payback_percent'     => $price ? round($net / $price * 100, 1) : null,
                'remaining_to_payback' => $remaining !== null ? round($remaining, 2) : null,
                'months_to_payback'   => $remaining > 0 && $monthlyNet > 0 ? (int) ceil($remaining / $monthlyNet) : null,
                'period' => [
                    'revenue'         => round($periodRevenue, 2),
                    'expenses'        => round((float) ($expensePeriod[$v->id] ?? 0), 2),
                    'rented_days'     => $days,
                    'available_days'  => $availableDays,
                    'occupancy'       => $availableDays > 0 ? round(min(100, $days / $availableDays * 100), 1) : null,
                    'revenue_per_day' => $days > 0 ? round($periodRevenue / $days, 2) : null,
                ],
            ];
        })->values();

        $invested = $rows->sum(fn ($r) => $r['purchase_price'] ?? 0);
        $withPrice = $rows->filter(fn ($r) => $r['purchase_price'] !== null);

        return [
            'period'   => ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'days' => $periodDays],
            'summary'  => [
                'vehicles'            => $rows->count(),
                'with_purchase_price' => $withPrice->count(),
                'invested'            => round($invested, 2),
                'revenue'             => round($rows->sum('revenue'), 2),
                'expenses'            => round($rows->sum('expenses'), 2),
                'net'                 => round($rows->sum('net'), 2),
                'paid_back'           => $withPrice->filter(fn ($r) => $r['payback_percent'] >= 100)->count(),
                'loss_making'         => $rows->filter(fn ($r) => $r['net'] < 0)->count(),
                'payback_percent'     => $invested > 0 ? round($withPrice->sum('net') / $invested * 100, 1) : null,
                'occupancy'           => $this->average($rows->pluck('period.occupancy')),
            ],
            'vehicles' => $rows,
        ];
    }

    // ─── One vehicle in detail ─────────────────────────────────────────────

    public function vehicle(Vehicle $vehicle): array
    {
        // Same figures as its line in the fleet table (activity over the last 90 days)
        $line = collect($this->fleet(CarbonImmutable::now()->subDays(89)->startOfDay(), CarbonImmutable::now(), $vehicle->agency_id)['vehicles'])
            ->firstWhere('id', $vehicle->id) ?? ['revenue' => 0, 'expenses' => 0, 'net' => 0];

        $expensesByCategory = $this->expenses(null)->where('e.vehicle_id', $vehicle->id)
            ->groupBy('e.category')->selectRaw('e.category, SUM(e.amount) as total, COUNT(*) as count')
            ->orderByDesc('total')->get()
            ->map(fn ($row) => ['category' => $row->category, 'total' => round((float) $row->total, 2), 'count' => (int) $row->count]);

        $outstanding = (float) DB::table('reservations as r')
            ->whereNull('r.deleted_at')->where('r.vehicle_id', $vehicle->id)->whereIn('r.status', self::LIVE_STATUSES)
            ->selectRaw('SUM(GREATEST(0, r.total_amount - COALESCE((SELECT SUM(p.amount) FROM reservation_payments p WHERE p.reservation_id = r.id), 0))) as due')
            ->value('due');

        // Monthly cash of the car since it joined the fleet (at most 36 months)
        $start = CarbonImmutable::parse($vehicle->purchase_date ?? $vehicle->created_at)->startOfMonth()->max(CarbonImmutable::now()->subMonths(35)->startOfMonth());
        $in  = $this->payments(null)->where('r.vehicle_id', $vehicle->id)->where('p.payment_date', '>=', $start)
            ->groupByRaw("DATE_FORMAT(p.payment_date, '%Y-%m')")->selectRaw("DATE_FORMAT(p.payment_date, '%Y-%m') as month, SUM(p.amount) as total")->pluck('total', 'month');
        $out = $this->expenses(null)->where('e.vehicle_id', $vehicle->id)->where('e.expense_date', '>=', $start)
            ->groupByRaw("DATE_FORMAT(e.expense_date, '%Y-%m')")->selectRaw("DATE_FORMAT(e.expense_date, '%Y-%m') as month, SUM(e.amount) as total")->pluck('total', 'month');
        // Cumulative balance starts with what was earned and spent before the chart window
        $before = (float) $this->payments(null)->where('r.vehicle_id', $vehicle->id)->where('p.payment_date', '<', $start)->sum('p.amount')
            - (float) $this->expenses(null)->where('e.vehicle_id', $vehicle->id)->where('e.expense_date', '<', $start)->sum('e.amount');

        $cumulative = $before;
        $months = collect(CarbonPeriod::create($start, '1 month', CarbonImmutable::now()->startOfMonth()))->map(function ($month) use ($in, $out, &$cumulative) {
            $key = $month->format('Y-m');
            $cashIn = (float) ($in[$key] ?? 0);
            $cashOut = (float) ($out[$key] ?? 0);
            $cumulative += $cashIn - $cashOut;

            return ['month' => $key, 'cash_in' => round($cashIn, 2), 'cash_out' => round($cashOut, 2), 'net' => round($cashIn - $cashOut, 2), 'cumulative' => round($cumulative, 2)];
        })->values();

        $movements = $this->payments(null)->where('r.vehicle_id', $vehicle->id)
            ->selectRaw("'in' as direction, p.payment_date as date, p.amount, CONCAT('Paiement ', r.reservation_number) as label, p.payment_method as detail, r.id as reservation_id")
            ->unionAll(
                $this->expenses(null)->where('e.vehicle_id', $vehicle->id)
                    ->selectRaw("'out' as direction, e.expense_date as date, e.amount, e.title as label, e.category as detail, NULL as reservation_id")
            )
            ->orderByDesc('date')->limit(100)->get()
            ->map(fn ($m) => ['direction' => $m->direction, 'date' => $m->date, 'amount' => round((float) $m->amount, 2), 'label' => $m->label, 'detail' => $m->detail, 'reservation_id' => $m->reservation_id]);

        return [
            'vehicle' => [
                'id' => $vehicle->id,
                'name' => trim("{$vehicle->brand} {$vehicle->model} {$vehicle->year}"),
                'purchase_date' => $vehicle->purchase_date?->toDateString(),
                'purchase_price' => $vehicle->purchase_price !== null ? (float) $vehicle->purchase_price : null,
            ],
            'balance' => $line + ['outstanding' => round($outstanding, 2), 'expenses_by_category' => $expensesByCategory],
            'months' => $months,
            'movements' => $movements,
        ];
    }

    // ─── Dashboard ─────────────────────────────────────────────────────────

    public function overview(CarbonImmutable $from, CarbonImmutable $to, ?string $agencyId = null): array
    {
        $length = (int) round($from->startOfDay()->diffInDays($to->endOfDay()->addSecond(), true));
        $prevTo = $from->subDay();
        $prevFrom = $prevTo->subDays(max(0, $length - 1));

        $current = $this->cash($from, $to, $agencyId);
        $previous = $this->cash($prevFrom, $prevTo, $agencyId);
        $fleet = $this->fleet($from, $to, $agencyId);

        return [
            'period'      => ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'previous_from' => $prevFrom->toDateString(), 'previous_to' => $prevTo->toDateString()],
            'cash'        => $current + ['previous' => $previous],
            'monthly'     => $this->monthly($to, $agencyId),
            'receivables' => $this->receivables($agencyId),
            'upcoming'    => $this->upcoming($agencyId),
            'activity'    => $this->activity($from, $to, $agencyId) + ['previous' => $this->activity($prevFrom, $prevTo, $agencyId)],
            'expenses'    => $this->expenseBreakdown($from, $to, $agencyId),
            'revenue'     => $this->revenueBreakdown($from, $to, $agencyId),
            'fleet'       => [
                'summary'       => $fleet['summary'],
                'top_profitable' => collect($fleet['vehicles'])->sortByDesc('period.revenue')->take(5)->values(),
                'top_costly'    => collect($fleet['vehicles'])->sortByDesc('period.expenses')->filter(fn ($v) => $v['period']['expenses'] > 0)->take(5)->values(),
            ],
            'alerts'      => $this->alerts($fleet, $agencyId),
        ];
    }

    private function cash(CarbonImmutable $from, CarbonImmutable $to, ?string $agencyId): array
    {
        $in  = (float) $this->payments($agencyId)->whereBetween('p.payment_date', [$from->toDateString(), $to->toDateString()])->sum('p.amount');
        $out = (float) $this->expenses($agencyId)->whereBetween('e.expense_date', [$from->toDateString(), $to->toDateString()])->sum('e.amount');
        $investments = (float) $this->vehicles($agencyId)->whereBetween('v.purchase_date', [$from->toDateString(), $to->toDateString()])->sum('v.purchase_price');

        return [
            'cash_in'     => round($in, 2),
            'cash_out'    => round($out, 2),
            'investments' => round($investments, 2),
            'operating'   => round($in - $out, 2),
            'net'         => round($in - $out - $investments, 2),
        ];
    }

    /** 12 months ending with the month of $to. */
    private function monthly(CarbonImmutable $to, ?string $agencyId): array
    {
        $start = $to->startOfMonth()->subMonths(11);
        $fmt = fn (string $col) => "DATE_FORMAT({$col}, '%Y-%m')";
        $in  = $this->payments($agencyId)->where('p.payment_date', '>=', $start)->where('p.payment_date', '<=', $to)
            ->groupByRaw($fmt('p.payment_date'))->selectRaw($fmt('p.payment_date') . ' as month, SUM(p.amount) as total')->pluck('total', 'month');
        $out = $this->expenses($agencyId)->where('e.expense_date', '>=', $start)->where('e.expense_date', '<=', $to)
            ->groupByRaw($fmt('e.expense_date'))->selectRaw($fmt('e.expense_date') . ' as month, SUM(e.amount) as total')->pluck('total', 'month');
        $inv = $this->vehicles($agencyId)->where('v.purchase_date', '>=', $start)->where('v.purchase_date', '<=', $to)
            ->groupByRaw($fmt('v.purchase_date'))->selectRaw($fmt('v.purchase_date') . ' as month, SUM(v.purchase_price) as total')->pluck('total', 'month');

        $cumulative = 0.0;
        return collect(CarbonPeriod::create($start, '1 month', $to->startOfMonth()))->map(function ($month) use ($in, $out, $inv, &$cumulative) {
            $key = $month->format('Y-m');
            $cashIn = (float) ($in[$key] ?? 0);
            $cashOut = (float) ($out[$key] ?? 0);
            $investments = (float) ($inv[$key] ?? 0);
            $cumulative += $cashIn - $cashOut - $investments;

            return ['month' => $key, 'cash_in' => round($cashIn, 2), 'cash_out' => round($cashOut, 2), 'investments' => round($investments, 2),
                'net' => round($cashIn - $cashOut - $investments, 2), 'cumulative' => round($cumulative, 2)];
        })->values()->all();
    }

    /** What clients still owe, by age of the rental's return date. */
    private function receivables(?string $agencyId): array
    {
        $rows = DB::table('reservations as r')
            ->whereNull('r.deleted_at')
            ->whereIn('r.status', self::LIVE_STATUSES)
            ->when($agencyId, fn ($q) => $q->where('r.agency_id', $agencyId))
            ->selectRaw('r.id, r.return_date, r.total_amount - COALESCE((SELECT SUM(p.amount) FROM reservation_payments p WHERE p.reservation_id = r.id), 0) as due')
            ->havingRaw('due > 0.01')
            ->get();

        $buckets = ['current' => 0.0, 'd30' => 0.0, 'd60' => 0.0, 'd90' => 0.0, 'over90' => 0.0];
        foreach ($rows as $row) {
            $age = CarbonImmutable::parse($row->return_date)->diffInDays(now(), false);
            $key = match (true) { $age <= 0 => 'current', $age <= 30 => 'd30', $age <= 60 => 'd60', $age <= 90 => 'd90', default => 'over90' };
            $buckets[$key] += (float) $row->due;
        }

        return ['total' => round($rows->sum('due'), 2), 'count' => $rows->count(), 'buckets' => array_map(fn ($v) => round($v, 2), $buckets)];
    }

    /** Known outgoings of the next 30 days (renewals priced like the current contract). */
    private function upcoming(?string $agencyId): array
    {
        $today = CarbonImmutable::today();
        $limit = $today->addDays(30);
        $scope = fn ($q) => $q->join('vehicles as v', 'v.id', '=', 'x.vehicle_id')->whereNull('v.deleted_at')
            ->when($agencyId, fn ($q) => $q->where('v.agency_id', $agencyId));

        $items = collect()
            ->merge(DB::table('insurances as x')->tap($scope)->whereNull('x.deleted_at')->whereBetween('x.end_date', [$today, $limit])
                ->selectRaw("'insurance' as type, x.end_date as date, x.premium_amount as amount, CONCAT(v.brand, ' ', v.model, ' · ', v.registration_number) as vehicle")->get())
            ->merge(DB::table('vignettes as x')->tap($scope)->whereNull('x.deleted_at')->whereBetween('x.expiry_date', [$today, $limit])
                ->selectRaw("'vignette' as type, x.expiry_date as date, x.amount, CONCAT(v.brand, ' ', v.model, ' · ', v.registration_number) as vehicle")->get())
            ->merge(DB::table('technical_inspections as x')->tap($scope)->whereNull('x.deleted_at')->whereBetween('x.next_inspection_date', [$today, $limit])
                ->selectRaw("'inspection' as type, x.next_inspection_date as date, x.cost as amount, CONCAT(v.brand, ' ', v.model, ' · ', v.registration_number) as vehicle")->get())
            ->merge(DB::table('maintenances as x')->tap($scope)->whereNull('x.deleted_at')->where('x.status', 'scheduled')->whereBetween('x.maintenance_date', [$today, $limit])
                ->selectRaw("'maintenance' as type, x.maintenance_date as date, x.cost as amount, CONCAT(v.brand, ' ', v.model, ' · ', v.registration_number) as vehicle")->get())
            ->map(fn ($i) => ['type' => $i->type, 'date' => substr((string) $i->date, 0, 10), 'amount' => round((float) $i->amount, 2), 'vehicle' => $i->vehicle])
            ->sortBy('date')->values();

        return ['total' => round($items->sum('amount'), 2), 'items' => $items->take(50)->all()];
    }

    private function activity(CarbonImmutable $from, CarbonImmutable $to, ?string $agencyId): array
    {
        $base = DB::table('reservations as r')->whereNull('r.deleted_at')
            ->when($agencyId, fn ($q) => $q->where('r.agency_id', $agencyId))
            ->whereBetween('r.pickup_date', [$from->startOfDay(), $to->endOfDay()]);

        $live = (clone $base)->whereIn('r.status', self::LIVE_STATUSES);
        $count = (clone $live)->count();
        $cancelled = (clone $base)->where('r.status', 'cancelled')->count();
        $booked = (float) (clone $live)->sum('r.total_amount');
        $bookedDays = (float) (clone $live)->sum('r.total_days');

        $rentedDays = (float) DB::table('reservations as r')->whereNull('r.deleted_at')
            ->whereIn('r.status', self::RENTED_STATUSES)
            ->when($agencyId, fn ($q) => $q->where('r.agency_id', $agencyId))
            ->where('r.pickup_date', '<=', $to->endOfDay())
            ->whereRaw('COALESCE(r.actual_return_date, r.return_date) >= ?', [$from->startOfDay()])
            ->selectRaw($this->rentedDaysSql($from, $to) . ' as days')->value('days');
        $fleetSize = $this->vehicles($agencyId)->where('v.is_active', true)->count();
        $periodDays = (int) max(1, round($from->startOfDay()->diffInDays($to->endOfDay()->addSecond(), true)));

        return [
            'reservations'      => $count,
            'cancelled'         => $cancelled,
            'cancellation_rate' => $count + $cancelled > 0 ? round($cancelled / ($count + $cancelled) * 100, 1) : 0,
            'booked_revenue'    => round($booked, 2),
            'rented_days'       => round($rentedDays, 1),
            'occupancy'         => $fleetSize > 0 ? round(min(100, $rentedDays / ($fleetSize * $periodDays) * 100), 1) : 0,
            'average_daily_price' => $bookedDays > 0 ? round($booked / $bookedDays, 2) : null,
            'average_duration'  => $count > 0 ? round($bookedDays / $count, 1) : null,
            'new_clients'       => DB::table('clients')->whereNull('deleted_at')->whereBetween('created_at', [$from->startOfDay(), $to->endOfDay()])->count(),
        ];
    }

    private function expenseBreakdown(CarbonImmutable $from, CarbonImmutable $to, ?string $agencyId): array
    {
        $period = fn () => $this->expenses($agencyId)->whereBetween('e.expense_date', [$from->toDateString(), $to->toDateString()]);

        return [
            'by_category' => $period()->groupBy('e.category')->selectRaw('e.category as key_, SUM(e.amount) as total')->orderByDesc('total')->get()
                ->map(fn ($r) => ['category' => $r->key_, 'total' => round((float) $r->total, 2)])->all(),
            'by_agency'   => $period()->leftJoin('agencies as a', 'a.id', '=', 'e.agency_id')->groupBy('e.agency_id', 'a.name')
                ->selectRaw('e.agency_id, a.name, SUM(e.amount) as total')->orderByDesc('total')->get()
                ->map(fn ($r) => ['agency_id' => $r->agency_id, 'name' => $r->name ?? 'Sans agence', 'total' => round((float) $r->total, 2)])->all(),
            'unassigned'  => round((float) $period()->whereNull('e.vehicle_id')->sum('e.amount'), 2),
        ];
    }

    private function revenueBreakdown(CarbonImmutable $from, CarbonImmutable $to, ?string $agencyId): array
    {
        $period = fn () => $this->payments($agencyId)->whereBetween('p.payment_date', [$from->toDateString(), $to->toDateString()]);

        return [
            'by_agency'   => $period()->leftJoin('agencies as a', 'a.id', '=', 'r.agency_id')->groupBy('r.agency_id', 'a.name')
                ->selectRaw('r.agency_id, a.name, SUM(p.amount) as total')->orderByDesc('total')->get()
                ->map(fn ($r) => ['agency_id' => $r->agency_id, 'name' => $r->name, 'total' => round((float) $r->total, 2)])->all(),
            'by_category' => $period()->join('vehicles as v', 'v.id', '=', 'r.vehicle_id')->groupBy('v.category')
                ->selectRaw('v.category, SUM(p.amount) as total')->orderByDesc('total')->get()
                ->map(fn ($r) => ['category' => $r->category, 'total' => round((float) $r->total, 2)])->all(),
            'by_method'   => $period()->groupBy('p.payment_method')->selectRaw('p.payment_method, SUM(p.amount) as total')->orderByDesc('total')->get()
                ->map(fn ($r) => ['method' => $r->payment_method, 'total' => round((float) $r->total, 2)])->all(),
            'top_clients' => $period()->join('clients as c', 'c.id', '=', 'r.client_id')
                ->groupBy('r.client_id', 'c.first_name', 'c.last_name', 'c.company_name')
                ->selectRaw('r.client_id, c.first_name, c.last_name, c.company_name, SUM(p.amount) as total, COUNT(DISTINCT r.id) as reservations')
                ->orderByDesc('total')->limit(5)->get()
                ->map(fn ($r) => ['client_id' => $r->client_id, 'name' => $r->company_name ?: trim("{$r->first_name} {$r->last_name}"), 'total' => round((float) $r->total, 2), 'reservations' => (int) $r->reservations])->all(),
        ];
    }

    private function alerts(array $fleet, ?string $agencyId): array
    {
        $vehicles = collect($fleet['vehicles']);

        return [
            'low_occupancy' => $vehicles->filter(fn ($v) => $v['status'] !== 'maintenance' && $v['period']['available_days'] >= 14 && ($v['period']['occupancy'] ?? 0) < 20)
                ->sortBy('period.occupancy')->take(10)->values(),
            'loss_making'   => $vehicles->filter(fn ($v) => $v['net'] < 0)->sortBy('net')->take(10)->values(),
            'missing_purchase_price' => $vehicles->whereNull('purchase_price')->count(),
            'old_receivables' => DB::table('reservations as r')->whereNull('r.deleted_at')->whereIn('r.status', self::LIVE_STATUSES)
                ->when($agencyId, fn ($q) => $q->where('r.agency_id', $agencyId))
                ->where('r.return_date', '<', now()->subDays(60))
                ->whereRaw('r.total_amount - COALESCE((SELECT SUM(p.amount) FROM reservation_payments p WHERE p.reservation_id = r.id), 0) > 0.01')
                ->count(),
        ];
    }

    private function average(Collection $values): ?float
    {
        $values = $values->filter(fn ($v) => $v !== null);
        return $values->isEmpty() ? null : round($values->avg(), 1);
    }
}
