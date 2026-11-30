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
     * Proyek tim (is_team = true) dibuat dan dikelola super admin; user_id dan created_by berisi admin pembuatnya.
     * Semua proyek lama tetap proyek pribadi milik user_id-nya. Data transaksi tidak disentuh.
     */
    public function up(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            $table->boolean('is_team')->default(false)->after('is_active');
            $table->foreignId('created_by')->nullable()->after('is_team')->constrained('users')->nullOnDelete();
        });

        $this->backfillExistingProjects();
    }

    /**
     * Semua proyek yang sudah ada menjadi proyek pribadi milik user_id-nya. Hanya menyentuh tabel projects, aman diulang.
     */
    public function backfillExistingProjects(): void
    {
        DB::table('projects')->whereNull('created_by')->update([
            'is_team' => false,
            'created_by' => DB::raw('user_id'),
        ]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('projects', function (Blueprint $table) {
            $table->dropConstrainedForeignId('created_by');
            $table->dropColumn('is_team');
        });
    }
};
