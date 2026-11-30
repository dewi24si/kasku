<?php

namespace App\Services\Ai\Functions;

use App\Models\Category;
use App\Models\ChatMessage;
use App\Models\Project;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Ai\AiFunctionResult;
use App\Services\Ai\Contracts\RequiresConfirmation;
use App\Services\Ai\Functions\Concerns\FormatsTransactions;
use App\Services\Ai\Functions\Concerns\RejectsFutureDates;
use App\Services\Ai\Functions\Concerns\ScopesToUser;
use App\Services\Budget\BudgetAlertChecker;
use App\TransactionType;
use Closure;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class UbahTransaksiFunction implements RequiresConfirmation
{
    use FormatsTransactions, RejectsFutureDates, ScopesToUser;

    public function __construct(private BudgetAlertChecker $budgetAlertChecker) {}

    public function name(): string
    {
        return 'ubah_transaksi';
    }

    public function rules(User $user, array $args): array
    {
        $changes = is_array($args['changes'] ?? null) ? $args['changes'] : [];
        $transaction = $this->ownedTransactionFor($user, $args['transaction_id'] ?? null);
        [, $projectExists] = $this->activeProjectRule($user, $transaction?->project_id);

        return [
            'transaction_id' => [
                'bail',
                'required',
                ...$this->ownedTransactionRule($user),
                function (string $attribute, mixed $value, Closure $fail) use ($transaction, $changes): void {
                    $lockReason = $transaction?->reimburseLockReason();

                    if ($lockReason !== null && $transaction->changesLockedReimburseAttributes($this->attributesFrom($changes))) {
                        $fail($lockReason);
                    }
                },
            ],
            'changes' => ['required', 'array', 'min:1'],
            'changes.type' => ['sometimes', Rule::in(['pemasukan', 'pengeluaran'])],
            'changes.category_id' => ['sometimes', ...$this->categoryRule($user)],
            'changes.amount' => ['sometimes', 'integer', 'min:1'],
            'changes.description' => ['sometimes', 'nullable', 'string', 'max:255'],
            'changes.transaction_date' => ['bail', 'sometimes', 'date_format:Y-m-d', $this->notInFutureRule()],
            'changes.reimbursable' => ['sometimes', 'boolean'],
            'changes.project_id' => [
                'sometimes',
                'nullable',
                'integer',
                function (string $attribute, mixed $value, Closure $fail) use ($projectExists): void {
                    if ((int) $value !== 0) {
                        $projectExists($attribute, $value, $fail);
                    }
                },
            ],
        ];
    }

    public function preview(User $user, array $args): array
    {
        $transaction = Transaction::query()
            ->where('user_id', $user->id)
            ->with(['category', 'project'])
            ->findOrFail($args['transaction_id']);

        $before = $this->transactionCard($transaction);
        $after = array_merge($before, $args['changes'] ?? []);
        unset($after['reimbursable']);

        if (isset($args['changes']['category_id'])) {
            $after['category'] = $this->categoryCard((int) $args['changes']['category_id']);
        }

        if (array_key_exists('project_id', $args['changes'] ?? [])) {
            $after['project'] = $this->projectCard($this->attributesFrom($args['changes'])['project_id'] === null
                ? null
                : Project::query()->where('user_id', $user->id)->find($args['changes']['project_id']));
            unset($after['project_id']);
        }

        if (array_key_exists('reimbursable', $args['changes'] ?? [])) {
            $after['is_reimbursable'] = (bool) $args['changes']['reimbursable'];
        }

        // Aturan model: pemasukan tidak pernah reimburse, pengeluaran berproyek selalu reimburse.
        $after['is_reimbursable'] = ($after['type'] ?? null) === TransactionType::Pengeluaran->value
            && (($after['is_reimbursable'] ?? false) || ($after['project'] ?? null) !== null);

        return ['before' => $before, 'after' => $after];
    }

    /**
     * Ubah argumen AI menjadi kolom transaksi: reimbursable menjadi is_reimbursable, project_id 0 berarti lepas proyek.
     *
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private function attributesFrom(array $changes): array
    {
        if (array_key_exists('reimbursable', $changes)) {
            $changes['is_reimbursable'] = (bool) $changes['reimbursable'];
            unset($changes['reimbursable']);
        }

        if (array_key_exists('project_id', $changes)) {
            $changes['project_id'] = (int) $changes['project_id'] === 0 ? null : (int) $changes['project_id'];
        }

        return $changes;
    }

    private function ownedTransactionFor(User $user, mixed $transactionId): ?Transaction
    {
        if (! is_int($transactionId) && ! ctype_digit((string) $transactionId)) {
            return null;
        }

        return Transaction::query()->where('user_id', $user->id)->find((int) $transactionId);
    }

    public function execute(User $user, array $args, ChatMessage $triggerMessage): AiFunctionResult
    {
        $transaction = Transaction::query()
            ->where('user_id', $user->id)
            ->findOrFail($args['transaction_id']);

        Gate::forUser($user)->authorize('update', $transaction);

        $transaction->fill($this->attributesFrom($args['changes'] ?? []));
        $transaction->save();
        $transaction->load(['category', 'project']);

        $warning = $transaction->type === TransactionType::Pengeluaran
            ? $this->budgetAlertChecker->check($transaction)
            : null;

        $message = 'Transaksi berhasil diubah: '.$this->transactionSummary($transaction).'.';

        if ($warning) {
            $message .= "\nPeringatan: Budget {$warning['category']} ({$warning['period']}) sudah terpakai {$warning['percentage']}% (batas peringatan {$warning['threshold']}%).";
        }

        return AiFunctionResult::success(
            message: $message,
            attachment: [
                'type' => 'transaction',
                'action' => 'updated',
                'transactions' => [$this->transactionCard($transaction)],
                'budget_warning' => $warning,
            ],
            logPayload: ['transaction_id' => $transaction->id],
        );
    }

    private function transactionSummary(Transaction $transaction): string
    {
        return "{$transaction->category->name}, ".$this->formatRupiah($transaction->amount).' pada '.$transaction->transaction_date->translatedFormat('d M Y');
    }

    private function categoryCard(int $categoryId): ?array
    {
        $category = Category::find($categoryId);

        return $category ? ['id' => $category->id, 'name' => $category->name, 'icon' => $category->icon, 'color' => $category->color] : null;
    }
}
