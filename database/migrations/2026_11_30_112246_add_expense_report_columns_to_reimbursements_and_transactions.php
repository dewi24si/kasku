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
     * Format laporan EXPENSE (uang pegangan): pemasukan proyek ikut masuk pengajuan sebagai KREDIT, dan transaksi
     * di pengajuan dibedakan perannya lewat transactions.reimbursement_role ('item' = baris laporan,
     * 'settlement' = transaksi penyelesaian otomatis). Pengajuan mencatat proyeknya, sisa yang dibawa dari laporan
     * sebelumnya (baris virtual), dan cara penyelesaiannya. reimbursed_at digantikan settled_at + settlement_type.
     */
    public function up(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->string('reimbursement_role', 20)->nullable()->after('reimbursement_id');
        });

        Schema::table('reimbursements', function (Blueprint $table) {
            $table->foreignId('project_id')->nullable()->after('user_id')->constrained()->nullOnDelete();
            $table->bigInteger('carried_in_amount')->default(0)->after('submitted_at');
            $table->foreignId('carried_from_reimbursement_id')->nullable()->after('carried_in_amount')->constrained('reimbursements')->nullOnDelete();
            $table->timestamp('settled_at')->nullable()->after('carried_from_reimbursement_id');
            $table->string('settlement_type', 30)->nullable()->after('settled_at');
        });

        DB::table('transactions')
            ->whereNotNull('reimbursement_id')
            ->where('type', 'pemasukan')
            ->where('description', 'like', 'Penggantian reimburse%')
            ->update(['reimbursement_role' => 'settlement']);

        DB::table('transactions')
            ->whereNotNull('reimbursement_id')
            ->whereNull('reimbursement_role')
            ->update(['reimbursement_role' => 'item']);

        DB::table('reimbursements')->whereNotNull('reimbursed_at')->update([
            'settled_at' => DB::raw('reimbursed_at'),
            'settlement_type' => 'reimbursed',
        ]);

        // Pengajuan lama yang hanya berisi satu proyek dicatat proyeknya; yang multi-proyek dibiarkan null.
        DB::table('reimbursements')->orderBy('id')->each(function (object $reimbursement): void {
            $projectIds = DB::table('transactions')
                ->where('reimbursement_id', $reimbursement->id)
                ->where('reimbursement_role', 'item')
                ->pluck('project_id')
                ->unique();

            if ($projectIds->count() === 1 && $projectIds->first() !== null) {
                DB::table('reimbursements')->where('id', $reimbursement->id)->update(['project_id' => $projectIds->first()]);
            }
        });

        Schema::table('reimbursements', function (Blueprint $table) {
            $table->dropColumn('reimbursed_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('reimbursements', function (Blueprint $table) {
            $table->timestamp('reimbursed_at')->nullable()->after('submitted_at');
        });

        DB::table('reimbursements')->whereNotNull('settled_at')->update(['reimbursed_at' => DB::raw('settled_at')]);

        Schema::table('reimbursements', function (Blueprint $table) {
            $table->dropForeign(['project_id']);
            $table->dropForeign(['carried_from_reimbursement_id']);
            $table->dropColumn(['project_id', 'carried_in_amount', 'carried_from_reimbursement_id', 'settled_at', 'settlement_type']);
        });

        Schema::table('transactions', function (Blueprint $table) {
            $table->dropColumn('reimbursement_role');
        });
    }
};
