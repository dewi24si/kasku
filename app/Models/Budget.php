<?php

namespace App\Models;

use App\TransactionScope;
use App\TransactionType;
use Database\Factories\BudgetFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

#[Fillable(['user_id', 'category_id', 'amount', 'period', 'alert_threshold'])]
class Budget extends Model
{
    /** @use HasFactory<BudgetFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'alert_threshold' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /**
     * Pemakaian budget: total pengeluaran kategori ini di periodenya. Default hanya transaksi pribadi,
     * karena pengeluaran proyek/reimburse dibayar atau diganti kantor.
     */
    public function spentAmount(TransactionScope $scope = TransactionScope::Pribadi): int
    {
        $month = Carbon::createFromFormat('Y-m-d', "{$this->period}-01");

        return (int) Transaction::query()
            ->where('user_id', $this->user_id)
            ->where('category_id', $this->category_id)
            ->where('type', TransactionType::Pengeluaran)
            ->whereBetween('transaction_date', [$month->copy()->startOfMonth()->toDateString(), $month->copy()->endOfMonth()->toDateString()])
            ->inScope($scope)
            ->sum('amount');
    }

    public function usagePercentage(int $spent): float
    {
        return $this->amount > 0 ? round(($spent / $this->amount) * 100, 1) : 0.0;
    }
}
