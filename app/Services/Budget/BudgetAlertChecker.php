<?php

namespace App\Services\Budget;

use App\Models\Budget;
use App\Models\Transaction;
use App\TransactionType;

class BudgetAlertChecker
{
    /**
     * @return array{category: string, period: string, amount: int, spent: int, percentage: float, threshold: int}|null
     */
    public function check(Transaction $transaction): ?array
    {
        // Pengeluaran proyek/reimburse dibayar atau diganti kantor, jadi tidak memakai budget pribadi.
        if ($transaction->type !== TransactionType::Pengeluaran || $transaction->isProjectRelated()) {
            return null;
        }

        $period = $transaction->transaction_date->format('Y-m');

        $budget = Budget::query()
            ->where('user_id', $transaction->user_id)
            ->where('category_id', $transaction->category_id)
            ->where('period', $period)
            ->first();

        if (! $budget) {
            return null;
        }

        $spent = $budget->spentAmount();
        $percentage = $budget->usagePercentage($spent);

        if ($percentage < $budget->alert_threshold) {
            return null;
        }

        return [
            'category' => $transaction->category->name,
            'period' => $period,
            'amount' => $budget->amount,
            'spent' => $spent,
            'percentage' => $percentage,
            'threshold' => $budget->alert_threshold,
        ];
    }
}
