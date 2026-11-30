<?php

namespace App\Livewire;

use App\Models\Category;
use App\Models\Project;
use App\Models\Transaction;
use App\Services\Budget\BudgetAlertChecker;
use App\TransactionSource;
use App\TransactionType;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Component;

class TransactionForm extends Component
{
    public bool $showForm = false;

    public ?int $editingTransactionId = null;

    public string $type = 'pengeluaran';

    public ?int $categoryId = null;

    public ?int $amount = null;

    public string $description = '';

    public string $transactionDate = '';

    public bool $isReimbursable = false;

    public ?int $projectId = null;

    /**
     * @return array<string, mixed>
     */
    protected function rules(): array
    {
        return [
            'type' => ['required', Rule::enum(TransactionType::class)],
            'categoryId' => [
                'required',
                'integer',
                Rule::exists('categories', 'id')
                    ->where(fn ($query) => $query->where(fn ($query) => $query->whereNull('user_id')->orWhere('user_id', auth()->id()))
                        ->where('type', $this->type)),
            ],
            'amount' => ['required', 'integer', 'min:1', 'max:999999999999'],
            'description' => ['nullable', 'string', 'max:255'],
            'transactionDate' => ['required', 'date_format:Y-m-d'],
            'isReimbursable' => ['boolean'],
            'projectId' => [
                'nullable',
                'integer',
                Rule::in($this->projects->modelKeys()),
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function validationAttributes(): array
    {
        return [
            'type' => 'tipe',
            'categoryId' => 'kategori',
            'amount' => 'jumlah',
            'description' => 'deskripsi',
            'transactionDate' => 'tanggal',
            'isReimbursable' => 'reimburse',
            'projectId' => 'proyek',
        ];
    }

    /**
     * @return Collection<int, Category>
     */
    #[Computed]
    public function categories(): Collection
    {
        return Category::query()
            ->where(fn ($query) => $query->whereNull('user_id')->orWhere('user_id', auth()->id()))
            ->where('type', $this->type)
            ->orderBy('name')
            ->get();
    }

    /**
     * Proyek aktif yang boleh dipakai (pribadi + proyek tim tempat user jadi anggota). Proyek yang sudah terpasang di
     * transaksi yang sedang diubah tetap muncul walau sudah diarsipkan atau user sudah dikeluarkan dari proyek timnya.
     *
     * @return Collection<int, Project>
     */
    #[Computed]
    public function projects(): Collection
    {
        $currentProjectId = $this->currentProjectId();

        return Project::query()
            ->where(fn ($query) => $query
                ->where(fn ($query) => $query->usableBy(auth()->user())->active())
                ->orWhere('id', $currentProjectId))
            ->orderBy('name')
            ->get();
    }

    /**
     * Alasan transaksi yang sedang diubah dikunci oleh pengajuan reimburse, atau null.
     */
    #[Computed]
    public function reimburseLockReason(): ?string
    {
        if ($this->editingTransactionId === null) {
            return null;
        }

        return Transaction::query()
            ->where('user_id', auth()->id())
            ->find($this->editingTransactionId)
            ?->reimburseLockReason();
    }

    /**
     * Proyek yang sudah terpasang di transaksi yang sedang diubah (boleh proyek arsip).
     */
    private function currentProjectId(): ?int
    {
        if ($this->editingTransactionId === null) {
            return null;
        }

        return Transaction::query()
            ->where('user_id', auth()->id())
            ->whereKey($this->editingTransactionId)
            ->value('project_id');
    }

    /**
     * Transaksi yang sedang diubah beserta barang struknya, kalau transaksi itu berasal dari foto struk.
     * Null untuk transaksi baru, manual, atau dari chat teks biasa.
     */
    #[Computed]
    public function receipt(): ?Transaction
    {
        if ($this->editingTransactionId === null) {
            return null;
        }

        $transaction = Transaction::query()
            ->where('user_id', auth()->id())
            ->with(['items' => fn ($query) => $query->orderBy('id')])
            ->find($this->editingTransactionId);

        if (! $transaction || (! $transaction->hasReceiptPhoto() && $transaction->items->isEmpty())) {
            return null;
        }

        return $transaction;
    }

    #[On('open-transaction-form')]
    public function open(?int $transactionId = null): void
    {
        $this->resetValidation();

        if ($transactionId === null) {
            $this->authorize('create', Transaction::class);

            $this->editingTransactionId = null;
            $this->type = TransactionType::Pengeluaran->value;
            $this->categoryId = null;
            $this->amount = null;
            $this->description = '';
            $this->transactionDate = Carbon::today()->format('Y-m-d');
            $this->isReimbursable = false;
            $this->projectId = null;
        } else {
            $transaction = $this->findOwnedTransaction($transactionId);
            $this->authorize('update', $transaction);

            $this->editingTransactionId = $transaction->id;
            $this->type = $transaction->type->value;
            $this->categoryId = $transaction->category_id;
            $this->amount = $transaction->amount;
            $this->description = $transaction->description ?? '';
            $this->transactionDate = $transaction->transaction_date->format('Y-m-d');
            $this->isReimbursable = $transaction->is_reimbursable;
            $this->projectId = $transaction->project_id;
        }

        unset($this->categories, $this->receipt, $this->projects, $this->reimburseLockReason);
        $this->showForm = true;
        $this->dispatch('transaction-form-opened');
    }

    public function updatedType(): void
    {
        $this->categoryId = null;
        unset($this->categories);
    }

    /**
     * Pengeluaran yang diberi proyek otomatis untuk reimburse.
     */
    public function updatedProjectId(): void
    {
        if ($this->projectId !== null && $this->type === TransactionType::Pengeluaran->value) {
            $this->isReimbursable = true;
        }
    }

    public function close(): void
    {
        $this->showForm = false;
    }

    public function save(BudgetAlertChecker $budgetAlertChecker): void
    {
        $transaction = $this->editingTransactionId
            ? $this->findOwnedTransaction($this->editingTransactionId)
            : null;

        $this->authorize($transaction ? 'update' : 'create', $transaction ?? Transaction::class);

        $validated = $this->validate();

        $isExpense = $validated['type'] === TransactionType::Pengeluaran->value;

        $attributes = [
            'type' => $validated['type'],
            'category_id' => $validated['categoryId'],
            'amount' => $validated['amount'],
            'description' => filled($validated['description']) ? $validated['description'] : null,
            'transaction_date' => $validated['transactionDate'],
            'project_id' => $validated['projectId'] ?? null,
            'is_reimbursable' => $isExpense && ($validated['isReimbursable'] || filled($validated['projectId'] ?? null)),
        ];

        if ($transaction && ($lockReason = $transaction->reimburseLockReason()) && $transaction->changesLockedReimburseAttributes($attributes)) {
            $this->addError('amount', $lockReason);
            $this->dispatch('toast', message: $lockReason, type: 'error');

            return;
        }

        if ($transaction) {
            $transaction->update($attributes);
        } else {
            $transaction = Transaction::query()->create([
                ...$attributes,
                'user_id' => auth()->id(),
                'source' => TransactionSource::Manual,
            ]);
        }

        $transaction->load('category');
        $this->showForm = false;

        $this->dispatch('transaction-saved');
        $this->dispatch('toast', message: $this->editingTransactionId ? 'Transaksi berhasil diubah.' : 'Transaksi berhasil dicatat.', type: 'success');

        if ($warning = $budgetAlertChecker->check($transaction)) {
            $this->dispatch(
                'toast',
                message: "Budget {$warning['category']} sudah terpakai {$warning['percentage']}% (batas peringatan {$warning['threshold']}%).",
                type: 'warning',
            );
        }
    }

    public function delete(): void
    {
        if (! $this->editingTransactionId) {
            return;
        }

        $transaction = $this->findOwnedTransaction($this->editingTransactionId);
        $this->authorize('delete', $transaction);

        if ($lockReason = $transaction->reimburseLockReason()) {
            $this->dispatch('toast', message: $lockReason, type: 'error');

            return;
        }

        $transaction->delete();

        $this->showForm = false;
        $this->editingTransactionId = null;

        $this->dispatch('transaction-saved');
        $this->dispatch('toast', message: 'Transaksi dihapus.', type: 'success');
    }

    private function findOwnedTransaction(int $transactionId): Transaction
    {
        return Transaction::query()->where('user_id', auth()->id())->findOrFail($transactionId);
    }

    public function render(): View
    {
        return view('livewire.transaction-form');
    }
}
