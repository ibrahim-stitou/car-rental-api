<?php

namespace App\Modules\TechnicalInspection\Services;

use App\Core\Services\LinkedExpenseService;
use App\Models\TechnicalInspection;
use App\Modules\TechnicalInspection\Repositories\TechnicalInspectionRepository;
use Illuminate\Pagination\LengthAwarePaginator;

class TechnicalInspectionService
{
    public function __construct(
        protected TechnicalInspectionRepository $repository,
        protected LinkedExpenseService $expenses,
    ) {}

    public function list(array $filters = [], int $perPage = 15, string $sortBy = 'created_at', string $sortDir = 'desc'): LengthAwarePaginator
    {
        return $this->repository->paginate($perPage, $filters, ['vehicle', 'creator'], $sortBy, $sortDir);
    }

    public function find(string $id): TechnicalInspection
    {
        return $this->repository->findByIdOrFail($id, ['vehicle', 'creator']);
    }

    public function create(array $data): TechnicalInspection
    {
        $createExpense = (bool) ($data['create_expense'] ?? false);
        unset($data['create_expense']);
        $data['created_by'] = auth('api')->id();
        $model = $this->repository->create($data);
        $this->syncExpense($model, $createExpense);
        return $model->fresh();
    }

    public function update(string $id, array $data): TechnicalInspection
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

    /** Records (or updates) the cost of this inspection as an expense of the vehicle. */
    private function syncExpense(TechnicalInspection $model, bool $create): void
    {
        $model->loadMissing('vehicle');
        $this->expenses->sync($model, [
            'title' => 'Visite technique' . ($model->inspection_center ? ' : ' . $model->inspection_center : ''),
            'category' => 'inspection',
            'amount' => $model->cost,
            'expense_date' => $model->inspection_date,
        ], $create);
    }

    public function expired(int $perPage = 15): LengthAwarePaginator
    {
        return TechnicalInspection::expired()->with('vehicle')->paginate($perPage);
    }

    public function expiringSoon(int $days = 30, int $perPage = 15): LengthAwarePaginator
    {
        return TechnicalInspection::expiringSoon($days)->with('vehicle')->paginate($perPage);
    }

    public function datatable(array $filters = [])
    {
        return $this->repository->datatable($filters, ['vehicle'], function ($dataTable) {
            $dataTable->addColumn('vehicle_name', fn($t) => $t->vehicle?->full_name ?? '—')
                ->addColumn('result_label', fn($t) => ucfirst($t->result))
                ->addColumn('days_until_expiry', fn($t) => $t->expiry_date ? now()->diffInDays($t->expiry_date, false) : null);
        });
    }
}
