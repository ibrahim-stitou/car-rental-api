<?php

namespace App\Modules\Insurance\Services;

use App\Core\Services\LinkedExpenseService;
use App\Models\Insurance;
use App\Modules\Insurance\Repositories\InsuranceRepository;
use Illuminate\Pagination\LengthAwarePaginator;

class InsuranceService
{
    public function __construct(
        protected InsuranceRepository $repository,
        protected LinkedExpenseService $expenses,
    ) {}

    public function datatable(array $filters = [])
    {
        return $this->repository->datatable($filters, ['vehicle'], function ($dataTable) {
            $dataTable->addColumn('vehicle_name', fn($i) => $i->vehicle?->full_name ?? '—')
                ->addColumn('days_until_expiry', fn($i) => $i->end_date ? now()->diffInDays($i->end_date, false) : null)
                ->addColumn('is_active_status', fn($i) => $i->is_active ? 'Actif' : 'Inactif');
        });
    }

    public function list(array $filters = [], int $perPage = 15): LengthAwarePaginator
    {
        return $this->repository->paginate($perPage, $filters, ['vehicle', 'creator']);
    }

    public function find(string $id): Insurance
    {
        return $this->repository->findByIdOrFail($id, ['vehicle', 'creator']);
    }

    public function create(array $data): Insurance
    {
        $createExpense = (bool) ($data['create_expense'] ?? false);
        unset($data['create_expense']);
        $data['created_by'] = auth('api')->id();
        $model = $this->repository->create($data);
        $this->syncExpense($model, $createExpense);
        return $model->fresh();
    }

    public function update(string $id, array $data): Insurance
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

    /** Records (or updates) the cost of this insurance as an expense of the vehicle. */
    private function syncExpense(Insurance $model, bool $create): void
    {
        $model->loadMissing('vehicle');
        $this->expenses->sync($model, [
            'title' => 'Assurance : ' . trim($model->insurance_company . ' ' . $model->policy_number),
            'category' => 'insurance',
            'amount' => $model->premium_amount,
            'expense_date' => $model->start_date,
        ], $create);
    }

    public function expired(int $perPage = 15): LengthAwarePaginator
    {
        return Insurance::expired()->with('vehicle')->paginate($perPage);
    }

    public function expiringSoon(int $days = 30, int $perPage = 15): LengthAwarePaginator
    {
        return Insurance::expiringSoon($days)->with('vehicle')->paginate($perPage);
    }
}
