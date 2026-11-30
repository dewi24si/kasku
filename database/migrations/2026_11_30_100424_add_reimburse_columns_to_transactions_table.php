<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * is_reimbursable hanya dipakai untuk pengeluaran. project_id boleh untuk pengeluaran maupun pemasukan
     * (uang muka/kasbon atau penggantian dari kantor).
     */
    public function up(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->boolean('is_reimbursable')->default(false)->after('recurring_transaction_id');
            $table->foreignId('reimbursement_id')->nullable()->after('is_reimbursable')->constrained()->nullOnDelete();
            $table->foreignId('project_id')->nullable()->after('reimbursement_id')->constrained()->nullOnDelete();

            $table->index(['user_id', 'is_reimbursable', 'reimbursement_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->dropForeign(['reimbursement_id']);
            $table->dropForeign(['project_id']);
            $table->dropIndex(['user_id', 'is_reimbursable', 'reimbursement_id']);
            $table->dropColumn(['is_reimbursable', 'reimbursement_id', 'project_id']);
        });
    }
};
