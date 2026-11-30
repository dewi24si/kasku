<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Satu pengajuan reimburse (laporan) ke kantor. Statusnya dibaca dari submitted_at dan reimbursed_at.
     * income_transaction_id menunjuk transaksi pemasukan "Penggantian reimburse" yang dibuat saat ditandai sudah diganti.
     */
    public function up(): void
    {
        Schema::create('reimbursements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('code', 20);
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('reimbursed_at')->nullable();
            $table->foreignId('income_transaction_id')->nullable()->constrained('transactions')->nullOnDelete();
            $table->string('note')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'code']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('reimbursements');
    }
};
