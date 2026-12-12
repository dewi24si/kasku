<?php

namespace App\Livewire;

use App\AiFunctionStatus;
use App\ChatRole;
use App\Exceptions\ReceiptImageException;
use App\Models\AiFunctionLog;
use App\Models\ChatMessage;
use App\Models\Project;
use App\Models\Transaction;
use App\Services\Ai\ChatAssistant;
use App\Services\Ai\FunctionRegistry;
use App\TransactionType;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Validate;
use Livewire\Component;
use Livewire\WithFileUploads;
use Throwable;

#[Layout('components.layouts.app')]
#[Title('Chat - Kasku')]
class Chat extends Component
{
    use WithFileUploads;

    /**
     * Quick-reply chips that send a ready-made prompt to the AI.
     *
     * @var array<string, array{label: string, icon: string, prompt: string}>
     */
    public const SUGGESTIONS = [
        'ringkasan' => ['label' => 'Ringkasan bulan ini', 'icon' => 'wallet', 'prompt' => 'Tampilkan ringkasan keuanganku bulan ini'],
        'budget' => ['label' => 'Cek budget', 'icon' => 'piggy-bank', 'prompt' => 'Cek budget bulan ini'],
        'grafik' => ['label' => 'Grafik pengeluaran', 'icon' => 'chart-pie', 'prompt' => 'Tampilkan grafik pengeluaran per kategori bulan ini'],
        'minggu_ini' => ['label' => 'Pengeluaran minggu ini', 'icon' => 'search', 'prompt' => 'Cari semua pengeluaranku minggu ini'],
    ];

    /**
     * Chips that only prefill the input so the user can complete the sentence.
     *
     * @var array<string, array{label: string, icon: string, prefill: string}>
     */
    public const PREFILLS = [
        'catat_pengeluaran' => ['label' => 'Catat pengeluaran', 'icon' => 'pencil', 'prefill' => 'Catat pengeluaran '],
        'catat_pemasukan' => ['label' => 'Catat pemasukan', 'icon' => 'banknote', 'prefill' => 'Catat pemasukan '],
    ];

    #[Validate('nullable|string|max:2000')]
    public string $message = '';

    /**
     * Batas file asli (KB). Browser biasanya sudah mengecilkan foto jauh di bawah ini;
     * batas yang sama dipasang di config/livewire.php untuk upload sementara.
     */
    public const PHOTO_MAX_KILOBYTES = 10240;

    #[Validate('nullable|file|mimes:jpg,jpeg,png,webp|max:'.self::PHOTO_MAX_KILOBYTES, message: [
        'photo.file' => ReceiptImageException::TOO_LARGE_MESSAGE,
        'photo.uploaded' => ReceiptImageException::TOO_LARGE_MESSAGE,
        'photo.max' => ReceiptImageException::TOO_LARGE_MESSAGE,
        'photo.mimes' => ReceiptImageException::UNSUPPORTED_FORMAT_MESSAGE,
    ], translate: false)]
    public ?UploadedFile $photo = null;

    /**
     * Session key for the chat "mode proyek", so the chosen project survives a page reload.
     */
    public const ACTIVE_PROJECT_SESSION_KEY = 'chat.active_project_id';

    /**
     * Maximum project chips shown directly on a receipt card; the rest go behind "Lainnya…".
     */
    public const QUICK_TAG_LIMIT = 4;

    /**
     * Project for "mode proyek". Locked so the browser cannot swap it; only selectProject() changes it.
     */
    #[Locked]
    public ?int $activeProjectId = null;

    public function mount(): void
    {
        $this->activeProjectId = $this->findActiveProject(session(self::ACTIVE_PROJECT_SESSION_KEY))?->id;

        if ($this->activeProjectId === null) {
            session()->forget(self::ACTIVE_PROJECT_SESSION_KEY);
        }
    }

    /**
     * @return Collection<int, Project>
     */
    #[Computed]
    public function projects(): Collection
    {
        return Project::query()->usableBy(auth()->user())->active()->orderBy('name')->get(['id', 'name', 'code', 'is_team']);
    }

    #[Computed]
    public function activeProject(): ?Project
    {
        return $this->findActiveProject($this->activeProjectId);
    }

    /**
     * Live state of the transactions shown on "Dicatat" cards, keyed by id, so the quick project
     * tags reflect the current project and lock instead of the snapshot stored in the chat message.
     *
     * @return Collection<int, Transaction>
     */
    #[Computed]
    public function cardTransactions(): Collection
    {
        $ids = $this->messages
            ->filter(fn (ChatMessage $message): bool => ($message->attachment['type'] ?? null) === 'transaction'
                && ($message->attachment['action'] ?? 'created') === 'created')
            ->flatMap(fn (ChatMessage $message): array => array_column($message->attachment['transactions'] ?? [], 'id'))
            ->filter()
            ->unique()
            ->values();

        if ($ids->isEmpty()) {
            return new Collection;
        }

        return Transaction::query()
            ->where('user_id', auth()->id())
            ->whereKey($ids)
            ->with(['project', 'reimbursement'])
            ->get()
            ->keyBy('id');
    }

    public function selectProject(int $projectId): void
    {
        $project = Project::query()->findOrFail($projectId);
        $this->authorize('use', $project);

        if (! $project->is_active) {
            $this->dispatch('toast', message: "Proyek {$project->name} sudah diarsipkan. Aktifkan lagi di halaman Reimburse.", type: 'error');

            return;
        }

        $this->activeProjectId = $project->id;
        session([self::ACTIVE_PROJECT_SESSION_KEY => $project->id]);
        unset($this->activeProject);
    }

    public function clearProject(): void
    {
        $this->activeProjectId = null;
        session()->forget(self::ACTIVE_PROJECT_SESSION_KEY);
        unset($this->activeProject);
    }

    /**
     * Quick tag from a "Dicatat" card: put an expense into a project (and so mark it reimburse)
     * with a plain Livewire action. No AI call and no chat quota is used.
     */
    public function assignProject(int $transactionId, int $projectId): void
    {
        $transaction = $this->taggableTransaction($transactionId);
        $project = Project::query()->findOrFail($projectId);
        $this->authorize('use', $project);

        if ($transaction === null) {
            return;
        }

        if (! $project->is_active) {
            $this->dispatch('toast', message: "Proyek {$project->name} sudah diarsipkan.", type: 'error');

            return;
        }

        $transaction->update(['project_id' => $project->id, 'is_reimbursable' => true]);
        $this->afterQuickTag("Masuk ke proyek {$project->name} sebagai reimburse.");
    }

    public function removeProject(int $transactionId): void
    {
        $transaction = $this->taggableTransaction($transactionId);

        if ($transaction === null) {
            return;
        }

        $transaction->update(['project_id' => null, 'is_reimbursable' => false]);
        $this->afterQuickTag('Transaksi dikeluarkan dari proyek.');
    }

    /**
     * The user's own expense, still free to change. Returns null (with a toast) when it is locked by a report.
     */
    private function taggableTransaction(int $transactionId): ?Transaction
    {
        $transaction = Transaction::query()->with('reimbursement')->findOrFail($transactionId);
        $this->authorize('update', $transaction);

        if ($transaction->type !== TransactionType::Pengeluaran) {
            $this->dispatch('toast', message: 'Hanya pengeluaran yang bisa dimasukkan ke proyek dari sini.', type: 'error');

            return null;
        }

        if ($lockReason = $transaction->reimburseLockReason()) {
            $this->dispatch('toast', message: $lockReason, type: 'error');

            return null;
        }

        return $transaction;
    }

    private function afterQuickTag(string $message): void
    {
        unset($this->cardTransactions);
        $this->dispatch('transaction-saved');
        $this->dispatch('toast', message: $message, type: 'success');
    }

    private function findActiveProject(mixed $projectId): ?Project
    {
        if (! is_numeric($projectId)) {
            return null;
        }

        return Project::query()->usableBy(auth()->user())->active()->whereKey((int) $projectId)->first();
    }

    /**
     * @return Collection<int, ChatMessage>
     */
    #[Computed]
    public function messages()
    {
        return auth()->user()->chatMessages()
            ->latest('id')
            ->limit(50)
            ->get()
            ->reverse()
            ->values();
    }

    /**
     * How many AI messages the user may still send today, counted from the
     * user-role rows in chat_messages so the number survives a cache reset.
     */
    #[Computed]
    public function remainingDailyMessages(): int
    {
        $sentToday = auth()->user()->chatMessages()
            ->where('role', ChatRole::User)
            ->where('created_at', '>=', now()->startOfDay())
            ->count();

        return max(0, $this->dailyMessageLimit() - $sentToday);
    }

    public function dailyMessageLimit(): int
    {
        return (int) config('services.anthropic.daily_message_limit');
    }

    /**
     * Dipanggil Livewire saat upload sementara gagal (melebihi batas, koneksi putus, dsb.).
     * Ganti pesan bawaan Livewire dengan pesan yang dimengerti pengguna.
     *
     * @param  string  $name
     * @param  string|null  $errorsInJson
     * @param  bool  $isMultiple
     */
    public function _uploadErrored($name, $errorsInJson, $isMultiple): void
    {
        $this->dispatch('upload:errored', name: $name)->self();

        Log::warning('Upload foto chat gagal.', [
            'user_id' => auth()->id(),
            'field' => $name,
            'validation_failed' => $errorsInJson !== null,
        ]);

        throw ValidationException::withMessages([$name => ReceiptImageException::TOO_LARGE_MESSAGE]);
    }

    public function removePhoto(): void
    {
        $this->photo = null;
    }

    public function updatedPhoto(): void
    {
        // Validate immediately on selection, before the view ever tries to render a
        // preview — Livewire's temporaryUrl() throws for non-previewable file types,
        // which would otherwise crash the render before sendMessage() can validate.
        try {
            $this->validateOnly('photo');
        } catch (ValidationException $exception) {
            $this->photo = null;

            throw $exception;
        }
    }

    public function sendMessage(): void
    {
        $this->validate();

        $text = trim($this->message);

        if ($text === '' && ! $this->photo) {
            $this->addError('message', 'Tulis pesan atau lampirkan foto struk dulu.');

            return;
        }

        if ($this->remainingDailyMessages <= 0) {
            $limit = $this->dailyMessageLimit();
            $this->addError('message', "Kuota chat AI hari ini sudah habis ({$limit} pesan). Kamu tetap bisa mencatat transaksi manual lewat tombol +. Kuota direset besok.");

            return;
        }

        $rateLimitKey = 'chat-send-message:'.auth()->id();

        if (RateLimiter::tooManyAttempts($rateLimitKey, 20)) {
            $seconds = RateLimiter::availableIn($rateLimitKey);
            $this->addError('message', "Terlalu banyak pesan. Coba lagi dalam {$seconds} detik.");

            return;
        }

        $project = $this->activeProject;

        if ($this->activeProjectId !== null && $project === null) {
            $this->clearProject();
            $this->addError('message', 'Proyek yang dipilih sudah tidak aktif, jadi mode proyek dimatikan. Kirim ulang pesanmu atau pilih proyek lain.');

            return;
        }

        RateLimiter::hit($rateLimitKey, 60);

        $photo = $this->photo;
        $this->message = '';
        $this->photo = null;

        try {
            app(ChatAssistant::class)->handle(auth()->user(), $text, $photo, $project);
        } catch (ReceiptImageException $exception) {
            Log::warning('Foto struk ditolak sebelum dikirim ke Claude.', [
                'user_id' => auth()->id(),
                'reason' => $exception->reason,
                'mime_type' => $exception->mimeType,
                'bytes' => $exception->bytes,
            ]);

            $this->message = $text;
            $this->addError('photo', $exception->userMessage());

            return;
        } catch (Throwable $exception) {
            report($exception);
            $this->dispatch('toast', message: 'Terjadi kesalahan saat menghubungi AI. Silakan coba lagi.', type: 'error');
        }

        unset($this->messages, $this->remainingDailyMessages, $this->cardTransactions);
        $this->dispatch('chat-message-added');
    }

    public function sendSuggestion(string $key): void
    {
        if (! array_key_exists($key, self::SUGGESTIONS)) {
            return;
        }

        $this->message = self::SUGGESTIONS[$key]['prompt'];
        $this->sendMessage();
    }

    public function confirmFunction(int $logId): void
    {
        $log = AiFunctionLog::query()->where('user_id', auth()->id())->findOrFail($logId);

        if ($log->status !== AiFunctionStatus::PendingConfirmation) {
            return;
        }

        $function = app(FunctionRegistry::class)->resolve($log->function_name);
        $validator = Validator::make($log->arguments, $function->rules(auth()->user(), $log->arguments));

        if ($validator->fails()) {
            $log->update([
                'status' => AiFunctionStatus::Failed,
                'result' => ['errors' => $validator->errors()->all()],
            ]);

            $this->reply($validator->errors()->first());

            return;
        }

        try {
            $result = $function->execute(auth()->user(), $validator->validated(), $log->chatMessage);
        } catch (Throwable $exception) {
            report($exception);

            $log->update(['status' => AiFunctionStatus::Failed, 'result' => ['errors' => ['Gagal memproses permintaan.']]]);
            $this->reply('Gagal memproses permintaan ini.');

            return;
        }

        $log->update([
            'status' => $result->success ? AiFunctionStatus::Confirmed : AiFunctionStatus::Failed,
            'result' => $result->logPayload,
        ]);

        $this->reply($result->message, $result->attachment);
    }

    public function cancelFunction(int $logId): void
    {
        $log = AiFunctionLog::query()->where('user_id', auth()->id())->findOrFail($logId);

        if ($log->status !== AiFunctionStatus::PendingConfirmation) {
            return;
        }

        $log->update(['status' => AiFunctionStatus::Cancelled]);

        $this->reply('Baik, dibatalkan.');
    }

    /**
     * @param  array<string, mixed>|null  $attachment
     */
    private function reply(string $content, ?array $attachment = null): void
    {
        auth()->user()->chatMessages()->create([
            'role' => ChatRole::Assistant,
            'content' => $content,
            'attachment' => $attachment,
        ]);

        unset($this->messages, $this->cardTransactions);
        $this->dispatch('chat-message-added');
    }

    public function render(): View
    {
        return view('livewire.chat');
    }
}
