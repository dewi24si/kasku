<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Pengajuan yang dibatalkan tidak lagi dihapus (supaya kodenya tidak dipakai ulang): cancelled_at diisi dan
     * cancelled_snapshot menyimpan daftar transaksi yang tadinya tercakup beserta totalnya.
     * Pemasukan penggantian sekarang bisa lebih dari satu (satu per proyek) dan terhubung lewat
     * transactions.reimbursement_id, jadi kolom income_transaction_id dihapus.
     */
    public function up(): void
    {
        Schema::table('reimbursements', function (Blueprint $table) {
            $table->timestamp('cancelled_at')->nullable()->after('reimbursed_at');
            $table->json('cancelled_snapshot')->nullable()->after('cancelled_at');
        });

        DB::table('reimbursements')->whereNotNull('income_transaction_id')->orderBy('id')->each(function (object $reimbursement): void {
            DB::table('transactions')
                ->where('id', $reimbursement->income_transaction_id)
                ->update(['reimbursement_id' => $reimbursement->id]);
        });

        Schema::table('reimbursements', function (Blueprint $table) {
            $table->dropForeign(['income_transaction_id']);
            $table->dropColumn('income_transaction_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('reimbursements', function (Blueprint $table) {
            $table->foreignId('income_transaction_id')->nullable()->after('reimbursed_at')->constrained('transactions')->nullOnDelete();
        });

        DB::table('transactions')
            ->where('type', 'pemasukan')
            ->whereNotNull('reimbursement_id')
            ->whereNull('deleted_at')
            ->orderBy('id')
            ->each(function (object $income): void {
                DB::table('reimbursements')
                    ->where('id', $income->reimbursement_id)
                    ->whereNull('income_transaction_id')
                    ->update(['income_transaction_id' => $income->id]);

                DB::table('transactions')->where('id', $income->id)->update(['reimbursement_id' => null]);
            });

        Schema::table('reimbursements', function (Blueprint $table) {
            $table->dropColumn(['cancelled_at', 'cancelled_snapshot']);
        });
    }
};
