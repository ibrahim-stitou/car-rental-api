<?php

namespace App\Modules\Vignette\Services;

use App\Core\Services\LinkedExpenseService;
use App\Models\Vignette;
use App\Modules\Vignette\Repositories\VignetteRepository;
use Illuminate\Pagination\LengthAwarePaginator;

class VignetteService
{
    public function __construct(
        protected VignetteRepository $repository,
        protected LinkedExpenseService $expenses,
    ) {}

    public function datatable(array $filters = [])
    {
        return $this->repository->datatable($filters, ['vehicle'], function ($dataTable) {
            $dataTable->addColumn('vehicle_name', fn($v) => $v->vehicle?->full_name ?? '—')
                ->addColumn('paid_status', fn($v) => $v->is_paid ? 'Payé' : 'Impayé')
                ->addColumn('days_until_expiry', fn($v) => $v->expiry_date ? now()->diffInDays($v->expiry_date, false) : null);
        });
    }

    public function list(array $filters = [], int $perPage = 15): LengthAwarePaginator
    {
        return $this->repository->paginate($perPage, $filters, ['vehicle', 'creator']);
    }

    public function find(string $id): Vignette
    {
        return $this->repository->findByIdOrFail($id, ['vehicle', 'creator']);
    }

    public function create(array $data): Vignette
    {
        $createExpense = (bool) ($data['create_expense'] ?? false);
        unset($data['create_expense']);
        $data['created_by'] = auth('api')->id();
        $model = $this->repository->create($data);
        $this->syncExpense($model, $createExpense);
        return $model->fresh();
    }

    public function update(string $id, array $data): Vignette
    {
        $createExpense = (bool) ($data['create_expense'] ?? false);
        unset($data['create_expense']);
        $model = $this->repository->update($id, $data);
        $this->syncExpense($model, $createExpense);
        return $model->fresh();
    }

    public function delete(string $id): bool
    {
        $this->expenses->detach($this->repository->findByIdOrFail($id));
        return $this->repository->delete($id);
    }

    /** Records (or updates) the cost of this vignette as an expense of the vehicle. */
    private function syncExpense(Vignette $model, bool $create): void
    {
        $model->loadMissing('vehicle');
        $this->expenses->sync($model, [
            'title' => 'Vignette ' . $model->year,
            'category' => 'vignette',
            'amount' => $model->amount,
            'expense_date' => $model->paid_at ?? $model->issue_date,
            'payment_method' => $model->payment_method,
        ], $create);
    }

    public function expired(int $perPage = 15): LengthAwarePaginator
    {
        return Vignette::expired()->with('vehicle')->paginate($perPage);
    }

    public function unpaid(int $perPage = 15): LengthAwarePaginator
    {
        return Vignette::unpaid()->with('vehicle')->paginate($perPage);
    }

    public function markAsPaid(string $id, array $data): Vignette
    {
        $vignette = $this->repository->findByIdOrFail($id);
        $vignette->update([
            'is_paid'           => true,
            'paid_at'           => now(),
            'payment_method'    => $data['payment_method'] ?? null,
            'payment_reference' => $data['payment_reference'] ?? null,
        ]);
        // The linked expense (if any) moves to the real payment date
        $this->syncExpense($vignette, false);
        return $vignette->fresh();
    }
}
