<?php

namespace App\Core\Services;

use App\Models\Expense;
use Illuminate\Database\Eloquent\Model;

/**
 * Keeps the Expense linked to a cost record (insurance, vignette, technical
 * inspection) in step with it, so every cost shows up once in the expenses,
 * the vehicle balance and the cash dashboards.
 *
 * The source model needs an `expense_id` column and a `vehicle` relation.
 */
class LinkedExpenseService
{
    /**
     * @param  bool  $create   create the expense when none is linked yet (the
     *                         "record as an expense" option of the form)
     * @param  array $expense  title, category, amount, expense_date, payment_method
     */
    public function sync(Model $source, array $expense, bool $create): void
    {
        $amount = (float) ($expense['amount'] ?? 0);

        if ($source->expense_id) {
            // A cost brought down to zero no longer weighs on the balance
            if ($amount <= 0) {
                $this->detach($source);
                return;
            }
            Expense::whereKey($source->expense_id)->update($this->attributes($source, $expense));
            return;
        }

        if (! $create || $amount <= 0) {
            return;
        }

        $created = Expense::create($this->attributes($source, $expense) + ['recorded_by' => auth('api')->id()]);
        $source->forceFill(['expense_id' => $created->id])->saveQuietly();
    }

    /** Removes the linked expense (the source is deleted or no longer costs anything). */
    public function detach(Model $source): void
    {
        if (! $source->expense_id) {
            return;
        }
        Expense::whereKey($source->expense_id)->delete();
        $source->forceFill(['expense_id' => null])->saveQuietly();
    }

    private function attributes(Model $source, array $expense): array
    {
        return array_filter([
            'agency_id'      => $source->vehicle?->agency_id,
            'vehicle_id'     => $source->vehicle_id,
            'title'          => $expense['title'],
            'category'       => $expense['category'],
            'amount'         => $expense['amount'],
            'expense_date'   => $expense['expense_date'] ?? now(),
            'payment_method' => $expense['payment_method'] ?? null,
        ], fn ($value) => $value !== null);
    }
}
