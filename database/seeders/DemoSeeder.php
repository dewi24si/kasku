<?php

namespace Database\Seeders;

use App\AiFunctionStatus;
use App\ChatRole;
use App\Models\AiFunctionLog;
use App\Models\Budget;
use App\Models\Category;
use App\Models\ChatMessage;
use App\Models\Project;
use App\Models\RecurringTransaction;
use App\Models\Reimbursement;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Ai\Contracts\AiFunction;
use App\Services\Ai\Functions\CekBudgetFunction;
use App\Services\Ai\Functions\RingkasanFunction;
use App\Services\Ai\Functions\TambahTransaksiFunction;
use App\Services\Recurring\RecurringTransactionScheduler;
use App\Services\Reimburse\ReimbursementManager;
use App\SettlementType;
use App\TransactionSource;
use App\TransactionType;
use App\UserRole;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Mengisi akun demo@kasku.test dengan data realistis untuk presentasi seminar, ditambah akun super admin demo
 * (admin@kasku.test) dan anggota kedua (demo2@kasku.test) untuk dua proyek tim. Semua data fiktif.
 *
 * Jalankan manual: php artisan db:seed --class=DemoSeeder (tidak dipanggil dari DatabaseSeeder).
 * Aman dijalankan berulang: data lama akun demo dihapus dulu, data pengguna lain tidak disentuh.
 * Periode data: awal bulan dua bulan lalu sampai kemarin (tiga bulan kalender), semua relatif terhadap hari ini.
 * Foto struk contoh digambar sendiri dan disimpan di disk privat dengan awalan nama file demo-struk-.
 */
class DemoSeeder extends Seeder
{
    public const DEMO_EMAIL = 'demo@kasku.test';

    /**
     * Akun super admin demo (fiktif). Password dari DEMO_ADMIN_PASSWORD.
     */
    public const ADMIN_EMAIL = 'admin@kasku.test';

    /**
     * Anggota kedua proyek tim ("Rekan Demo").
     */
    public const PARTNER_EMAIL = 'demo2@kasku.test';

    /**
     * Seed tetap supaya data demo sama setiap kali seeder dijalankan pada tanggal yang sama.
     */
    private const RANDOM_SEED = 2026;

    private const ALERT_THRESHOLD = 80;

    /**
     * Awalan nama file foto struk contoh, supaya bisa dibersihkan saat seeder dijalankan ulang.
     */
    private const DEMO_RECEIPT_PREFIX = 'demo-struk-';

    private Randomizer $random;

    /** @var Collection<string, Category> */
    private Collection $expenseCategories;

    /** @var Collection<string, Category> */
    private Collection $incomeCategories;

    /** @var list<array<string, mixed>> */
    private array $rows = [];

    public function run(): void
    {
        $this->random = new Randomizer(new Mt19937(self::RANDOM_SEED));
        $this->loadDefaultCategories();

        $today = Carbon::today();

        DB::transaction(function () use ($today): void {
            $admin = $this->resetAdminUser();
            $user = $this->resetDemoUser();
            $partner = $this->resetPartnerUser();

            [$commandCenter, $cctv] = $this->seedTeamProjects($admin, [$user, $partner]);

            $this->seedHistory($user, $today);
            $this->seedWeeklySpike($user, $today);
            $this->seedTripPersonalExpenses($user, $today);
            $this->insertRows();
            $this->seedReimburse($user, $today, $commandCenter, $cctv);
            $this->seedBudgets($user, $today);
            $this->seedRecurringTransactions($user, $today);
            $this->seedChatConversation($user, $today, $commandCenter);
            $this->seedPartner($partner, $today, $commandCenter, $cctv);
        });
    }

    /**
     * Akun super admin demo. Password dari DEMO_ADMIN_PASSWORD, atau acak dan ditampilkan sekali kalau kosong.
     * Peran diisi lewat forceFill karena kolom role sengaja tidak fillable.
     */
    private function resetAdminUser(): User
    {
        $password = $this->passwordFor('app.demo_admin_password', 'DEMO_ADMIN_PASSWORD', self::ADMIN_EMAIL);

        $admin = User::query()->updateOrCreate(
            ['email' => self::ADMIN_EMAIL],
            ['name' => 'Admin Demo Kasku', 'password' => $password, 'company_name' => 'PT Contoh Teknologi', 'position' => 'Manajer Proyek (contoh)'],
        );
        $admin->forceFill(['role' => UserRole::SuperAdmin, 'email_verified_at' => now(), 'onboarding_dismissed_at' => now()])->save();

        $this->wipePersonalData($admin);

        return $admin;
    }

    /**
     * Akun anggota kedua ("Rekan Demo"). Memakai DEMO_PASSWORD yang sama dengan akun demo utama.
     */
    private function resetPartnerUser(): User
    {
        $password = $this->passwordFor('app.demo_password', 'DEMO_PASSWORD', self::PARTNER_EMAIL);

        $partner = User::query()->updateOrCreate(
            ['email' => self::PARTNER_EMAIL],
            ['name' => 'Rekan Demo', 'password' => $password, 'company_name' => 'PT Contoh Teknologi', 'position' => 'Teknisi Lapangan (contoh)', 'supervisor_name' => 'Bapak Pembimbing'],
        );
        $partner->forceFill(['role' => UserRole::User, 'email_verified_at' => now(), 'onboarding_dismissed_at' => now(), 'team_notice_seen_at' => null])->save();

        $this->wipePersonalData($partner);

        return $partner;
    }

    /**
     * Proyek "Command Center Lanud" dan "Integrasi CCTV Hanggar" sebagai proyek tim milik admin demo, dengan anggota
     * akun demo dan rekan demo. Dibuat dengan updateOrCreate supaya idempoten dan anggota lain (kalau ada) tidak dihapus.
     *
     * @param  list<User>  $members
     * @return array{0: Project, 1: Project}
     */
    private function seedTeamProjects(User $admin, array $members): array
    {
        return array_map(function (array $project) use ($admin, $members): Project {
            [$name, $code] = $project;

            $teamProject = Project::query()->updateOrCreate(
                ['user_id' => $admin->id, 'name' => $name],
                ['client' => 'TNI AU (contoh)', 'code' => $code, 'is_active' => true, 'is_team' => true, 'created_by' => $admin->id],
            );
            $teamProject->members()->syncWithoutDetaching(array_map(fn (User $member): int => $member->id, $members));

            return $teamProject;
        }, [['Command Center Lanud', 'DEMO-AU-01'], ['Integrasi CCTV Hanggar', 'DEMO-AU-02']]);
    }

    /**
     * Rekan Demo: transaksi di kedua proyek tim (satu laporan Command Center sudah diajukan, belanja CCTV belum
     * diajukan), ditambah data pribadi (transaksi, proyek pribadi, budget, chat) yang tidak boleh terlihat admin.
     */
    private function seedPartner(User $partner, Carbon $today, Project $commandCenter, Project $cctv): void
    {
        $manager = app(ReimbursementManager::class);
        $daysAgo = fn (int $days): Carbon => $today->copy()->subDays($days);

        $ids = [$this->officeIncome($partner, $commandCenter, $daysAgo(12), 'Uang pegangan teknisi Command Center Lanud', 2_000_000)->id];

        foreach ([
            [11, 'Transport', 'Bensin motor ke lokasi', 60_000, null],
            [11, 'Belanja', 'Patch cord fiber optik 4 buah', 340_000, [['Patch cord FO 3 m', 4, 85_000]]],
            [10, 'Makan & Minum', 'Makan siang teknisi 2 orang', 90_000, [['Nasi campur', 2, 35_000], ['Es teh', 2, 10_000]]],
            [10, 'Belanja', 'Label kabel dan spidol', 45_000, null],
        ] as [$days, $category, $description, $amount, $items]) {
            $ids[] = $this->officeExpense($partner, $commandCenter, $category, $daysAgo($days), $description, $amount, $items)->id;
        }

        $manager->submit($partner, $ids, $daysAgo(9)->setTime(9, 0));

        foreach ([
            [4, 'Belanja', 'Kamera dome cadangan', 650_000, [['Kamera dome 2 MP', 1, 650_000]]],
            [3, 'Transport', 'Parkir area hanggar', 10_000, null],
        ] as [$days, $category, $description, $amount, $items]) {
            $this->officeExpense($partner, $cctv, $category, $daysAgo($days), $description, $amount, $items);
        }

        $personalProject = Project::query()->create([
            'user_id' => $partner->id, 'created_by' => $partner->id, 'is_team' => false,
            'name' => 'Servis Laptop Tetangga', 'client' => 'Pribadi (contoh)', 'code' => 'PRIBADI-01',
        ]);
        $this->officeExpense($partner, $personalProject, 'Belanja', $daysAgo(6), 'SSD pengganti laptop tetangga', 420_000, null);

        foreach ([
            [TransactionType::Pemasukan, 'Gaji', $today->copy()->startOfMonth(), 'Gaji bulanan rekan', 4_500_000],
            [TransactionType::Pengeluaran, 'Makan & Minum', $daysAgo(2), 'Martabak manis pribadi', 45_000],
            [TransactionType::Pengeluaran, 'Hiburan', $daysAgo(5), 'Langganan musik pribadi', 55_000],
        ] as [$type, $categoryName, $date, $description, $amount]) {
            $categories = $type === TransactionType::Pemasukan ? $this->incomeCategories : $this->expenseCategories;

            Transaction::query()->create([
                'user_id' => $partner->id,
                'category_id' => $categories->get($categoryName)->id,
                'type' => $type,
                'amount' => $amount,
                'description' => $description,
                'transaction_date' => $date->toDateString(),
                'source' => TransactionSource::Manual,
            ]);
        }

        Budget::query()->create([
            'user_id' => $partner->id,
            'category_id' => $this->expenseCategories->get('Makan & Minum')->id,
            'amount' => 750_000,
            'period' => $today->format('Y-m'),
            'alert_threshold' => self::ALERT_THRESHOLD,
        ]);

        $sentAt = $daysAgo(2)->setTime(19, 0);
        (new ChatMessage)->forceFill(['user_id' => $partner->id, 'role' => ChatRole::User, 'content' => 'beli martabak manis 45rb, pribadi', 'created_at' => $sentAt, 'updated_at' => $sentAt])->save();
    }

    /**
     * Password akun demo dari config, atau acak (ditampilkan sekali di output seeder) kalau kosong.
     */
    private function passwordFor(string $configKey, string $envName, string $email): string
    {
        $password = config($configKey);

        if (blank($password)) {
            $password = Str::password(12, symbols: false);
            $this->command?->warn("{$envName} kosong, password acak dibuat untuk {$email}: {$password}");

            return $password;
        }

        $this->command?->info("Akun demo {$email} memakai password dari {$envName}.");

        return (string) $password;
    }

    /**
     * Hapus data milik akun demo (bukan proyek tim, dan bukan data pengguna lain).
     */
    private function wipePersonalData(User $user): void
    {
        ChatMessage::query()->where('user_id', $user->id)->delete();
        AiFunctionLog::query()->where('user_id', $user->id)->delete();
        Reimbursement::query()->where('user_id', $user->id)->delete();
        Transaction::withTrashed()->where('user_id', $user->id)->forceDelete();
        Project::query()->personalOf($user)->delete();
        Budget::query()->where('user_id', $user->id)->delete();
        RecurringTransaction::query()->where('user_id', $user->id)->delete();
        Category::query()->where('user_id', $user->id)->delete();
        $this->deleteDemoReceipts($user);
    }

    private function loadDefaultCategories(): void
    {
        if (Category::query()->whereNull('user_id')->doesntExist()) {
            $this->call(CategorySeeder::class);
        }

        $defaults = Category::query()->whereNull('user_id')->get();

        $this->expenseCategories = $defaults->where('type', TransactionType::Pengeluaran)->keyBy('name');
        $this->incomeCategories = $defaults->where('type', TransactionType::Pemasukan)->keyBy('name');
    }

    private function resetDemoUser(): User
    {
        $password = $this->passwordFor('app.demo_password', 'DEMO_PASSWORD', self::DEMO_EMAIL);

        $user = User::query()->updateOrCreate(
            ['email' => self::DEMO_EMAIL],
            [
                'name' => 'Demo Kasku',
                'password' => $password,
                'company_name' => 'PT Contoh Teknologi',
                'position' => 'Staf IT (Magang)',
                'supervisor_name' => 'Bapak Pembimbing',
            ],
        );
        $user->forceFill(['role' => UserRole::User, 'email_verified_at' => now(), 'onboarding_dismissed_at' => now(), 'team_notice_seen_at' => null])->save();

        $this->wipePersonalData($user);

        return $user;
    }

    private function deleteDemoReceipts(User $user): void
    {
        $disk = Storage::disk(Transaction::RECEIPT_DISK);
        $demoReceipts = array_filter(
            $disk->files("receipts/{$user->id}"),
            fn (string $path): bool => str_starts_with(basename($path), self::DEMO_RECEIPT_PREFIX),
        );

        $disk->delete($demoReceipts);
    }

    /**
     * Transaksi harian sampai kemarin.
     */
    private function seedHistory(User $user, Carbon $today): void
    {
        $date = $today->copy()->subMonthsNoOverflow(2)->startOfMonth();
        $middleMonth = $today->copy()->subMonthNoOverflow()->format('Y-m');

        while ($date->lt($today)) {
            $this->seedMonthlyItems($user, $date, $middleMonth);
            $this->seedMeals($user, $date);
            $this->seedTransport($user, $date);
            $this->seedLifestyle($user, $date);

            $date->addDay();
        }
    }

    private function seedMonthlyItems(User $user, Carbon $date, string $middleMonth): void
    {
        switch ($date->day) {
            case 1:
                $this->income($user, $date, 'Uang Saku', 'Uang saku bulanan dari orang tua', 3_000_000, TransactionSource::Manual);
                $this->expense($user, $date, 'Tagihan', 'Bayar kos bulanan', 800_000, TransactionSource::Manual);
                break;
            case 3:
                $this->income($user, $date, 'Gaji', 'Uang saku magang dari kantor', 1_500_000, TransactionSource::Manual);
                break;
            case 5:
                $this->expense($user, $date, 'Tagihan', 'Paket internet bulanan', 100_000);
                break;
            case 8:
                $this->expense($user, $date, 'Pendidikan', $this->pick(['Beli buku referensi', 'Modul praktikum']), $this->amount(75_000, 120_000, 5_000));
                break;
            case 12:
                $this->income($user, $date, 'Lainnya', 'Freelance desain poster', $this->amount(450_000, 750_000, 50_000));
                break;
            case 15:
                $this->expense($user, $date, 'Hiburan', 'Langganan Spotify', 34_990);
                break;
            case 18:
                $this->expense($user, $date, 'Hiburan', 'Langganan Netflix', 54_000);
                break;
            case 20:
                $this->expense($user, $date, 'Tagihan', 'Isi pulsa', 50_000);

                if ($date->format('Y-m') === $middleMonth) {
                    $this->income($user, $date, 'Bonus', 'Hadiah juara lomba esai', 300_000, TransactionSource::Manual);
                }
                break;
            case 26:
                if ($date->month % 2 === 0) {
                    $this->income($user, $date, 'Lainnya', 'Jasa edit video', $this->amount(300_000, 500_000, 50_000));
                }
                break;
        }
    }

    private function seedMeals(User $user, Carbon $date): void
    {
        if ($this->chance(50)) {
            $this->expense($user, $date, 'Makan & Minum', $this->pick(['Nasi uduk', 'Bubur ayam', 'Roti dan susu', 'Lontong sayur']), $this->amount(7_000, 12_000));
        }

        if ($this->chance(90)) {
            $this->expense($user, $date, 'Makan & Minum', $this->pick(['Nasi padang', 'Ayam geprek', 'Makan di warteg', 'Mie ayam', 'Soto ayam']), $this->amount(13_000, 25_000));
        }

        if ($this->chance(75)) {
            $this->expense($user, $date, 'Makan & Minum', $this->pick(['Nasi goreng', 'Pecel lele', 'Bakso', 'Seblak', 'Martabak telur']), $this->amount(13_000, 28_000));
        }

        if ($this->chance(25)) {
            $this->expense($user, $date, 'Makan & Minum', $this->pick(['Kopi susu', 'Es teh dan camilan', 'Boba']), $this->amount(12_000, 22_000));
        }
    }

    private function seedTransport(User $user, Carbon $date): void
    {
        if ($date->isWeekday()) {
            $this->expense($user, $date, 'Transport', 'Ojek online ke kampus', $this->amount(8_000, 14_000));

            if ($this->chance(70)) {
                $this->expense($user, $date, 'Transport', 'Ojek online pulang', $this->amount(8_000, 14_000));
            }
        } elseif ($this->chance(40)) {
            $this->expense($user, $date, 'Transport', $this->pick(['Ojek online ke mal', 'Bus kota']), $this->amount(5_000, 25_000));
        }
    }

    private function seedLifestyle(User $user, Carbon $date): void
    {
        if ($date->isSunday()) {
            $this->expense($user, $date, 'Belanja', $this->pick(['Belanja mingguan di minimarket', 'Sabun, sampo, dan odol']), $this->amount(50_000, 120_000));
        }

        if ($date->isSaturday() && $this->chance(65)) {
            $this->expense($user, $date, 'Hiburan', $this->pick(['Nongkrong di kafe', 'Nonton bioskop', 'Karaoke bareng teman']), $this->amount(40_000, 85_000));
        }

        if ($date->isWednesday()) {
            $this->expense($user, $date, 'Lainnya', 'Laundry kiloan', $this->amount(25_000, 35_000));
        }

        if ($date->isWeekday() && $this->chance(20)) {
            $this->expense($user, $date, 'Pendidikan', 'Print dan fotokopi tugas', $this->amount(3_000, 15_000, 500));
        }

        if ($this->chance(4)) {
            $this->expense($user, $date, 'Kesehatan', $this->pick(['Obat flu', 'Vitamin C', 'Obat sakit kepala']), $this->amount(20_000, 45_000));
        }
    }

    /**
     * Belanja besar beberapa hari terakhir (masih di bulan ini), supaya insight "naik minggu ini"
     * dan peringatan budget Belanja muncul di dashboard.
     */
    private function seedWeeklySpike(User $user, Carbon $today): void
    {
        $spikeDate = $today->copy()->subDays(2)->max($today->copy()->startOfMonth());

        $this->expense($user, $spikeDate, 'Belanja', 'Sepatu kuliah baru', 349_000, TransactionSource::Manual);
        $this->expense($user, $spikeDate, 'Belanja', 'Checkout keranjang belanja online', 128_000, TransactionSource::Chat);
    }

    /**
     * Data reimburse kantor (sistem uang pegangan) bernuansa proyek instalasi sistem untuk klien TNI AU.
     * SEMUA FIKTIF (repo publik): tidak memakai nama satuan/pangkalan, orang, jabatan, atau kode proyek sungguhan.
     * Semua tanggal relatif terhadap hari seeder dijalankan dan tidak pernah di masa depan.
     *
     * - Pemeliharaan Ruang Server (diarsipkan): laporan lama, sisa uang pegangan dikembalikan ke kantor.
     * Command Center Lanud dan Integrasi CCTV Hanggar adalah proyek tim (milik admin demo), dua lainnya proyek pribadi.
     *
     * - Command Center Lanud: laporan ±2 bulan lalu dibatalkan lalu diajukan ulang, selesai dengan sisa dibawa.
     *   Beberapa hari terakhir ada uang pegangan baru dan perjalanan dinas 5 hari yang belum diajukan.
     * - Integrasi CCTV Hanggar: pakai uang pribadi. Laporan ±1 bulan lalu kekurangannya diganti kantor, belanja
     *   material terbaru belum diajukan (SISA negatif).
     * - Upgrade Radio Komunikasi: laporan terbaru sudah diajukan dan belum diselesaikan (SISA positif kecil).
     */
    private function seedReimburse(User $user, Carbon $today, Project $commandCenter, Project $cctv): void
    {
        $serverRoom = $this->demoProject($user, 'Pemeliharaan Ruang Server', 'DEMO-AU-03');
        $radio = $this->demoProject($user, 'Upgrade Radio Komunikasi', 'DEMO-AU-04');

        $manager = app(ReimbursementManager::class);
        $daysAgo = fn (int $days): Carbon => $today->copy()->subDays($days);

        $this->seedServerRoomReport($user, $serverRoom, $manager, $today->copy()->subMonthsNoOverflow(2)->startOfMonth());
        $this->seedCommandCenterLastPeriod($user, $commandCenter, $manager, $today->copy()->subMonthsNoOverflow(2));
        $this->seedCctvLastPeriod($user, $cctv, $manager, $daysAgo(38));
        $this->seedRadioSubmission($user, $radio, $manager, $daysAgo(14));

        foreach ([
            [9, 'Belanja', 'Kabel LAN Cat6 100 m', 385_000, [['Kabel LAN Cat6 100 m', 1, 385_000]]],
            [9, 'Belanja', 'Konektor RJ45 dan boot', 95_000, [['Konektor RJ45 isi 100', 1, 65_000], ['Boot RJ45 isi 50', 1, 30_000]]],
            [8, 'Belanja', 'Cable tie dan klem kabel', 48_000, [['Cable tie 20 cm', 2, 15_000], ['Klem kabel 8 mm', 2, 9_000]]],
            [8, 'Belanja', 'Bracket kamera dinding 6 unit', 330_000, [['Bracket kamera dinding', 6, 55_000]]],
            [7, 'Belanja', 'Adaptor 12V 2A 6 unit', 270_000, [['Adaptor 12V 2A', 6, 45_000]]],
            [7, 'Transport', 'Grab ke hanggar', 58_000, []],
            [7, 'Transport', 'Parkir area hanggar', 10_000, null],
            [6, 'Makan & Minum', 'Makan siang teknisi 3 orang', 135_000, null],
        ] as [$days, $category, $description, $amount, $items]) {
            $this->officeExpense($user, $cctv, $category, $daysAgo($days), $description, $amount, $items);
        }

        $this->officeIncome($user, $commandCenter, $daysAgo(7), 'Uang pegangan perjalanan dinas Command Center Lanud', 5_000_000);

        foreach ([
            [5, 'Transport', 'Taksi online ke bandara', 185_000, []],
            [5, 'Transport', 'Kelebihan bagasi peralatan', 450_000, [['Kelebihan bagasi (kg)', 9, 50_000]]],
            [5, 'Makan & Minum', 'Makan di bandara 2 orang', 128_000, [['Nasi ayam bakar', 2, 48_000], ['Teh manis', 2, 16_000]]],
            [5, 'Transport', 'Rental mobil 4 hari', 1_400_000, [['Sewa mobil per hari', 4, 350_000]]],
            [5, 'Transport', 'Bensin mobil rental', 300_000, []],
            [4, 'Makan & Minum', 'Makan siang 4 orang', 312_000, [['Paket nasi ikan bakar', 4, 63_000], ['Es jeruk', 4, 15_000]]],
            [4, 'Makan & Minum', 'Makan malam 4 orang', 368_000, null],
            [4, 'Transport', 'Parkir lokasi', 20_000, null],
            [3, 'Makan & Minum', 'Kopi dan makan 2 orang', 96_000, [['Kopi susu', 2, 22_000], ['Roti bakar', 2, 26_000]]],
            [3, 'Lainnya', 'Fotokopi dokumen', 42_500, [['Fotokopi A4', 150, 250], ['Map plastik', 1, 5_000]]],
            [3, 'Lainnya', 'Laundry hotel', 165_000, []],
            [2, 'Transport', 'Bensin mobil rental', 250_000, []],
            [1, 'Transport', 'Biaya keterlambatan mobil rental', 175_000, null],
            [1, 'Makan & Minum', 'Kopi bandara', 58_000, [['Americano', 2, 29_000]]],
            [1, 'Transport', 'Taksi online bandara ke rumah', 192_000, []],
            [1, 'Transport', 'Tol bandara ke rumah', 60_500, null],
        ] as [$days, $category, $description, $amount, $items]) {
            $this->officeExpense($user, $commandCenter, $category, $daysAgo($days), $description, $amount, $items);
        }
    }

    /**
     * Uang pegangan Rp1.500.000, belanja Rp711.000, sisa Rp789.000 dikembalikan ke kantor. Proyeknya lalu diarsipkan.
     */
    private function seedServerRoomReport(User $user, Project $project, ReimbursementManager $manager, Carbon $start): void
    {
        $ids = [$this->officeIncome($user, $project, $start, 'Uang pegangan pemeliharaan ruang server', 1_500_000)->id];

        foreach ([
            [1, 'Belanja', 'Kuas antistatis dan blower debu', 135_000, [['Kuas antistatis', 3, 25_000], ['Blower debu', 1, 60_000]]],
            [2, 'Belanja', 'Thermal paste dan cable tie', 98_000, [['Thermal paste 4 g', 2, 39_000], ['Cable tie 15 cm', 1, 20_000]]],
            [2, 'Transport', 'Taksi online ke lokasi', 76_000, null],
            [3, 'Belanja', 'Pita label printer 2 roll', 180_000, [['Pita label 12 mm', 2, 90_000]]],
            [4, 'Makan & Minum', 'Makan siang teknisi 3 orang', 165_000, null],
            [5, 'Lainnya', 'Print dan jilid dokumen BAST', 57_000, [['Print dokumen A4', 120, 300], ['Jilid soft cover', 3, 7_000]]],
        ] as [$days, $category, $description, $amount, $items]) {
            $ids[] = $this->officeExpense($user, $project, $category, $start->copy()->addDays($days), $description, $amount, $items)->id;
        }

        $report = $manager->submit($user, $ids, $start->copy()->addDays(7)->setTime(9, 0));
        $manager->settle($report, SettlementType::Returned, $start->copy()->addDays(12)->setTime(10, 0));

        $project->update(['is_active' => false]);
    }

    /**
     * Uang pegangan Rp3.000.000 dan 10 pengeluaran (Rp2.414.500). Laporan pertama dibatalkan karena beberapa struk
     * lupa dimasukkan (kodenya tetap terpakai), lalu diajukan ulang lengkap. Sisa Rp585.500 dibawa ke periode berikutnya.
     */
    private function seedCommandCenterLastPeriod(User $user, Project $project, ReimbursementManager $manager, Carbon $start): void
    {
        $ids = [$this->officeIncome($user, $project, $start, 'Uang pegangan proyek Command Center Lanud', 3_000_000)->id];

        foreach ([
            [1, 'Transport', 'Tol menuju lokasi survei', 48_000, null],
            [1, 'Transport', 'Taksi online ke lokasi survei', 87_000, []],
            [2, 'Makan & Minum', 'Konsumsi rapat koordinasi dengan pihak klien', 420_000, [['Nasi kotak', 20, 18_000], ['Air mineral gelas (1 dus)', 2, 30_000]]],
            [2, 'Lainnya', 'Print dan jilid dokumen desain', 96_500, [['Print dokumen A3', 45, 1_500], ['Jilid hard cover', 2, 14_500]]],
            [3, 'Belanja', 'Switch 8 port untuk ruang kontrol', 385_000, [['Switch 8 port gigabit', 1, 385_000]]],
            [3, 'Belanja', 'Kabel HDMI 10 m dan konverter', 265_000, [['Kabel HDMI 10 m', 1, 165_000], ['Konverter HDMI ke VGA', 1, 100_000]]],
            [4, 'Transport', 'Bensin kendaraan operasional', 200_000, null],
            [4, 'Transport', 'Parkir lokasi', 15_000, null],
            [5, 'Makan & Minum', 'Makan siang tim 4 orang', 248_000, [['Paket nasi ayam', 4, 52_000], ['Es teh', 4, 10_000]]],
            [6, 'Lainnya', 'Sewa proyektor dan layar 2 hari', 650_000, [['Sewa proyektor per hari', 2, 250_000], ['Sewa layar per hari', 2, 75_000]]],
        ] as [$days, $category, $description, $amount, $items]) {
            $ids[] = $this->officeExpense($user, $project, $category, $start->copy()->addDays($days), $description, $amount, $items)->id;
        }

        $firstSubmission = $manager->submit($user, array_slice($ids, 0, 7), $start->copy()->addDays(7)->setTime(9, 0));
        $manager->cancel($firstSubmission, $start->copy()->addDays(8)->setTime(8, 30));

        $report = $manager->submit($user, $ids, $start->copy()->addDays(8)->setTime(9, 0));
        $manager->settle($report, SettlementType::CarriedForward, $start->copy()->addDays(14)->setTime(10, 0));
    }

    /**
     * Tanpa uang pegangan: belanja Rp785.000 dari uang pribadi, kekurangannya diganti kantor.
     */
    private function seedCctvLastPeriod(User $user, Project $project, ReimbursementManager $manager, Carbon $start): void
    {
        $ids = [];

        foreach ([
            [0, 'Belanja', 'Kabel coaxial dan konektor BNC', 345_000, [['Kabel coaxial RG6 50 m', 1, 255_000], ['Konektor BNC', 12, 7_500]]],
            [1, 'Transport', 'Grab ke hanggar', 54_000, []],
            [1, 'Belanja', 'Power supply kamera 12V 4 unit', 280_000, [['Power supply 12V 5A', 4, 70_000]]],
            [2, 'Makan & Minum', 'Makan siang teknisi 2 orang', 96_000, null],
            [3, 'Transport', 'Parkir area hanggar', 10_000, null],
        ] as [$days, $category, $description, $amount, $items]) {
            $ids[] = $this->officeExpense($user, $project, $category, $start->copy()->addDays($days), $description, $amount, $items)->id;
        }

        $report = $manager->submit($user, $ids, $start->copy()->addDays(5)->setTime(9, 0));
        $manager->settle($report, SettlementType::Reimbursed, $start->copy()->addDays(10)->setTime(10, 0));
    }

    /**
     * Uang pegangan Rp2.000.000 dan 6 pengeluaran (Rp1.786.000). Sudah diajukan, belum diselesaikan, sisa Rp214.000.
     */
    private function seedRadioSubmission(User $user, Project $project, ReimbursementManager $manager, Carbon $start): void
    {
        $ids = [$this->officeIncome($user, $project, $start, 'Uang pegangan upgrade radio komunikasi', 2_000_000)->id];

        foreach ([
            [1, 'Belanja', 'Kabel antena coaxial RG-58 20 m', 420_000, [['Kabel RG-58 per meter', 20, 21_000]]],
            [1, 'Belanja', 'Konektor N-type dan SMA', 185_000, [['Konektor N-type', 4, 27_500], ['Konektor SMA', 5, 15_000]]],
            [2, 'Transport', 'Taksi online ke lokasi', 92_000, []],
            [2, 'Makan & Minum', 'Makan siang tim 3 orang', 174_000, [['Paket nasi rendang', 3, 48_000], ['Es teh', 3, 10_000]]],
            [3, 'Lainnya', 'Sewa tangga dan alat panjat 2 hari', 350_000, null],
            [4, 'Belanja', 'Arrester petir antena', 565_000, [['Arrester petir coaxial', 1, 565_000]]],
        ] as [$days, $category, $description, $amount, $items]) {
            $ids[] = $this->officeExpense($user, $project, $category, $start->copy()->addDays($days), $description, $amount, $items)->id;
        }

        $manager->submit($user, $ids, $start->copy()->addDays(6)->setTime(9, 0));
    }

    private function demoProject(User $user, string $name, string $code): Project
    {
        return Project::query()->create(['user_id' => $user->id, 'created_by' => $user->id, 'is_team' => false, 'name' => $name, 'client' => 'TNI AU (contoh)', 'code' => $code]);
    }

    private function officeIncome(User $user, Project $project, Carbon $date, string $description, int $amount): Transaction
    {
        return Transaction::query()->create([
            'user_id' => $user->id,
            'category_id' => $this->incomeCategories->get('Lainnya')->id,
            'type' => TransactionType::Pemasukan,
            'amount' => $amount,
            'description' => $description,
            'transaction_date' => $date->toDateString(),
            'source' => TransactionSource::Manual,
            'project_id' => $project->id,
        ]);
    }

    /**
     * Pengeluaran proyek (otomatis reimburse). $receiptItems berisi [nama, qty, harga satuan]:
     * - array berisi barang: ada foto struk contoh plus rincian barang;
     * - array kosong: ada foto struk contoh tanpa rincian (misalnya e-receipt taksi);
     * - null: tanpa struk, jadi muncul tanda "( no struk )" di laporan.
     *
     * @param  list<array{0: string, 1: int, 2: int}>|null  $receiptItems
     */
    private function officeExpense(User $user, Project $project, string $categoryName, Carbon $date, string $description, int $amount, ?array $receiptItems): Transaction
    {
        $transaction = Transaction::query()->create([
            'user_id' => $user->id,
            'category_id' => $this->expenseCategories->get($categoryName)->id,
            'type' => TransactionType::Pengeluaran,
            'amount' => $amount,
            'description' => $description,
            'transaction_date' => $date->toDateString(),
            'source' => TransactionSource::Manual,
            'project_id' => $project->id,
            'is_reimbursable' => true,
        ]);

        if ($receiptItems === null) {
            return $transaction;
        }

        $items = array_map(fn (array $item): array => [
            'name' => $item[0],
            'quantity' => $item[1],
            'unit_price' => $item[2],
            'subtotal' => $item[1] * $item[2],
        ], $receiptItems);

        if ($items !== []) {
            $transaction->items()->createMany($items);
        }

        $transaction->update(['receipt_path' => $this->storeDemoReceipt($user, $transaction, $items)]);

        return $transaction;
    }

    /**
     * Foto struk contoh yang digambar sendiri (bukan struk sungguhan), disimpan di disk privat seperti foto struk asli.
     *
     * @param  list<array{name: string, quantity: int, unit_price: int, subtotal: int}>  $items
     */
    private function storeDemoReceipt(User $user, Transaction $transaction, array $items): ?string
    {
        if (! function_exists('imagecreatetruecolor')) {
            return null;
        }

        $lines = ['STRUK CONTOH (FIKTIF)', str_repeat('-', 40), mb_strimwidth($transaction->description, 0, 40), $transaction->transaction_date->format('d-m-Y'), str_repeat('-', 40)];

        foreach ($items as $item) {
            $lines[] = mb_strimwidth($item['name'], 0, 40);
            $lines[] = str_pad("  {$item['quantity']} x ".number_format($item['unit_price'], 0, ',', '.'), 26).str_pad(number_format($item['subtotal'], 0, ',', '.'), 14, ' ', STR_PAD_LEFT);
        }

        if ($items !== []) {
            $lines[] = str_repeat('-', 40);
        }

        $lines[] = str_pad('TOTAL', 26).str_pad(number_format($transaction->amount, 0, ',', '.'), 14, ' ', STR_PAD_LEFT);
        $lines[] = '';
        $lines[] = 'Terima kasih';

        $image = imagecreatetruecolor(360, 40 + count($lines) * 18);
        imagefill($image, 0, 0, imagecolorallocate($image, 252, 251, 247));
        $ink = imagecolorallocate($image, 30, 30, 30);

        foreach ($lines as $index => $line) {
            imagestring($image, 3, 20, 20 + $index * 18, $line, $ink);
        }

        ob_start();
        imagejpeg($image, null, 80);
        $jpeg = (string) ob_get_clean();
        imagedestroy($image);

        $path = "receipts/{$user->id}/".self::DEMO_RECEIPT_PREFIX."{$transaction->id}.jpg";
        Storage::disk(Transaction::RECEIPT_DISK)->put($path, $jpeg);

        return $path;
    }

    /**
     * Dua aturan transaksi rutin. Riwayat di atas sudah memuat bayar kos dan uang bulanan bulan ini secara
     * manual, jadi aturan baru mulai jalan di kemunculan berikutnya (bulan depan) supaya tidak tercatat dobel.
     */
    private function seedRecurringTransactions(User $user, Carbon $today): void
    {
        $scheduler = app(RecurringTransactionScheduler::class);
        $rules = [
            ['description' => 'Bayar kos', 'category' => $this->expenseCategories->get('Tagihan'), 'type' => TransactionType::Pengeluaran, 'amount' => 800_000],
            ['description' => 'Uang bulanan', 'category' => $this->incomeCategories->get('Uang Saku'), 'type' => TransactionType::Pemasukan, 'amount' => 1_500_000],
        ];

        foreach ($rules as $rule) {
            RecurringTransaction::query()->create([
                'user_id' => $user->id,
                'category_id' => $rule['category']->id,
                'type' => $rule['type'],
                'amount' => $rule['amount'],
                'description' => $rule['description'],
                'day_of_month' => 1,
                'next_run_date' => $scheduler->firstRunDateOnOrAfter(1, $today->copy()->addDay()),
                'is_active' => true,
            ]);
        }
    }

    /**
     * Budget bulan ini. Belanja sengaja dibuat sudah lewat batas peringatan, sisanya aman.
     */
    private function seedBudgets(User $user, Carbon $today): void
    {
        $period = $today->format('Y-m');
        $spentPerCategory = Transaction::query()
            ->where('user_id', $user->id)
            ->personal()
            ->where('type', TransactionType::Pengeluaran)
            ->whereBetween('transaction_date', [$today->copy()->startOfMonth()->toDateString(), $today->toDateString()])
            ->selectRaw('category_id, SUM(amount) as total')
            ->groupBy('category_id')
            ->pluck('total', 'category_id');

        $plans = [
            'Makan & Minum' => ['usage' => 0.55, 'minimum' => 900_000],
            'Transport' => ['usage' => 0.5, 'minimum' => 400_000],
            'Hiburan' => ['usage' => 0.4, 'minimum' => 250_000],
            'Belanja' => ['usage' => 0.9, 'minimum' => 100_000],
        ];

        foreach ($plans as $categoryName => $plan) {
            $category = $this->expenseCategories->get($categoryName);
            $spent = (int) $spentPerCategory->get($category->id, 0);
            $amount = max($plan['minimum'], (int) (ceil($spent / $plan['usage'] / 10_000) * 10_000));

            Budget::query()->create([
                'user_id' => $user->id,
                'category_id' => $category->id,
                'amount' => $amount,
                'period' => $period,
                'alert_threshold' => self::ALERT_THRESHOLD,
            ]);
        }
    }

    /**
     * Pengeluaran pribadi (tanpa proyek, bukan reimburse) di hari-hari perjalanan dinas, supaya terlihat bahwa
     * pengeluaran proyek terpisah dari keuangan pribadi. Dua lagi dicatat lewat chat dengan kata "pribadi".
     */
    private function seedTripPersonalExpenses(User $user, Carbon $today): void
    {
        $this->expense($user, $today->copy()->subDays(5), 'Makan & Minum', 'Roti dan kopi sebelum boarding', 38_000, TransactionSource::Manual);
        $this->expense($user, $today->copy()->subDays(3), 'Makan & Minum', 'Camilan dan minuman di hotel', 42_000, TransactionSource::Manual);
        $this->expense($user, $today->copy()->subDays(2), 'Belanja', 'Oleh-oleh keripik dan dodol', 185_000, TransactionSource::Manual);
        $this->expense($user, $today->copy()->subDays(2), 'Belanja', 'Kaos oleh-oleh', 120_000, TransactionSource::Manual);
        $this->expense($user, $today->copy()->subDays(1), 'Kesehatan', 'Obat masuk angin', 18_000, TransactionSource::Manual);
    }

    /**
     * Riwayat chat contoh. Kartunya dibuat oleh fungsi AI yang asli (tanpa memanggil API), jadi bentuknya sama persis
     * dengan hasil chat sungguhan. Semua pesan bertanggal sebelum hari ini supaya tidak mengurangi kuota chat harian.
     */
    private function seedChatConversation(User $user, Carbon $today, Project $commandCenter): void
    {
        $projectMode = ['type' => 'project_mode', 'project_id' => $commandCenter->id, 'project_name' => $commandCenter->name];
        $tambah = app(TambahTransaksiFunction::class);
        $tripStart = $today->copy()->subDays(5);
        $yesterday = $today->copy()->subDay();
        $item = fn (string $categoryName, int $amount, string $description, Carbon $date, array $extra = []): array => [
            'type' => 'pengeluaran',
            'category_id' => $this->expenseCategories[$categoryName]->id,
            'amount' => $amount,
            'description' => $description,
            'transaction_date' => $date->toDateString(),
            ...$extra,
        ];

        $this->askAssistant($user, 'tol ke bandara 60.500', $tambah, [
            'items' => [$item('Transport', 60_500, 'Tol rumah ke bandara', $tripStart)],
        ], $tripStart->copy()->setTime(5, 40), $projectMode);

        $this->askAssistant($user, 'jajan bakso 30rb sama beli pulsa 50rb, itu pribadi ya', $tambah, [
            'items' => [
                $item('Makan & Minum', 30_000, 'Bakso urat dekat hotel', $today->copy()->subDays(3), ['pribadi' => true]),
                $item('Tagihan', 50_000, 'Pulsa dan paket data', $today->copy()->subDays(3), ['pribadi' => true]),
            ],
        ], $today->copy()->subDays(3)->setTime(20, 15), $projectMode);

        $this->askAssistant($user, 'beli baterai AA 32rb buat remote proyektor', $tambah, [
            'items' => [$item('Belanja', 32_000, 'Baterai AA', $yesterday)],
        ], $yesterday->copy()->setTime(9, 10));

        $this->askAssistant($user, 'catat makan siang nasi padang 25rb sama es teh 5rb', $tambah, [
            'items' => [
                $item('Makan & Minum', 25_000, 'Nasi padang', $yesterday),
                $item('Makan & Minum', 5_000, 'Es teh', $yesterday),
            ],
        ], $yesterday->copy()->setTime(12, 30));

        $this->askAssistant($user, 'ringkasan bulan ini dong', app(RingkasanFunction::class), ['period' => $today->format('Y-m')], $yesterday->copy()->setTime(20, 0));

        $this->askAssistant($user, 'cek budget bulan ini', app(CekBudgetFunction::class), ['period' => $today->format('Y-m')], $yesterday->copy()->setTime(20, 5));
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @param  array<string, mixed>|null  $attachment  lampiran pesan user, misalnya mode proyek
     */
    private function askAssistant(User $user, string $question, AiFunction $function, array $arguments, Carbon $sentAt, ?array $attachment = null): void
    {
        $userMessage = (new ChatMessage)->forceFill([
            'user_id' => $user->id,
            'role' => ChatRole::User,
            'content' => $question,
            'attachment' => $attachment,
            'created_at' => $sentAt,
            'updated_at' => $sentAt,
        ]);
        $userMessage->save();

        $validated = Validator::make($arguments, $function->rules($user, $arguments))->validate();
        $result = $function->execute($user, $validated, $userMessage);

        AiFunctionLog::query()->create([
            'chat_message_id' => $userMessage->id,
            'user_id' => $user->id,
            'function_name' => $function->name(),
            'arguments' => $validated,
            'result' => $result->logPayload,
            'status' => $result->success ? AiFunctionStatus::Success : AiFunctionStatus::Failed,
        ]);

        $repliedAt = $sentAt->copy()->addSeconds(4);
        (new ChatMessage)->forceFill([
            'user_id' => $user->id,
            'role' => ChatRole::Assistant,
            'content' => $result->message,
            'attachment' => $result->attachment,
            'created_at' => $repliedAt,
            'updated_at' => $repliedAt,
        ])->save();
    }

    private function expense(User $user, Carbon $date, string $categoryName, string $description, int $amount, ?TransactionSource $source = null): void
    {
        $this->queueTransaction($user, $this->expenseCategories->get($categoryName), TransactionType::Pengeluaran, $date, $description, $amount, $source);
    }

    private function income(User $user, Carbon $date, string $categoryName, string $description, int $amount, ?TransactionSource $source = null): void
    {
        $this->queueTransaction($user, $this->incomeCategories->get($categoryName), TransactionType::Pemasukan, $date, $description, $amount, $source);
    }

    private function queueTransaction(User $user, Category $category, TransactionType $type, Carbon $date, string $description, int $amount, ?TransactionSource $source): void
    {
        $source ??= $this->chance(40) ? TransactionSource::Chat : TransactionSource::Manual;
        $createdAt = $date->copy()->setTime($this->random->getInt(7, 21), $this->random->getInt(0, 59));

        $this->rows[] = [
            'user_id' => $user->id,
            'category_id' => $category->id,
            'type' => $type->value,
            'amount' => $amount,
            'description' => $description,
            'transaction_date' => $date->toDateString(),
            'source' => $source->value,
            'chat_message_id' => null,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ];
    }

    private function insertRows(): void
    {
        foreach (array_chunk($this->rows, 200) as $chunk) {
            Transaction::query()->insert($chunk);
        }

        $this->rows = [];
    }

    private function chance(int $percent): bool
    {
        return $this->random->getInt(1, 100) <= $percent;
    }

    private function amount(int $minimum, int $maximum, int $step = 1_000): int
    {
        return $this->random->getInt(intdiv($minimum, $step), intdiv($maximum, $step)) * $step;
    }

    /**
     * @param  list<string>  $options
     */
    private function pick(array $options): string
    {
        return $options[$this->random->getInt(0, count($options) - 1)];
    }
}
