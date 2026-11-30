<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Peran akun: 'user' (default) atau 'super_admin'. Peran hanya bisa diubah lewat command kasku:jadikan-admin / kasku:cabut-admin.
     * team_notice_seen_at mencatat kapan pemberitahuan privasi proyek tim sudah ditampilkan (sekali saja).
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('role', 20)->default('user')->after('email');
            $table->timestamp('team_notice_seen_at')->nullable()->after('onboarding_dismissed_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['role', 'team_notice_seen_at']);
        });
    }
};
