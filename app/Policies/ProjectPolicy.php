<?php

namespace App\Policies;

use App\Models\Project;
use App\Models\User;

/**
 * Proyek pribadi: hanya pemilik. Proyek tim: super admin mengelola, anggota hanya memakai dan melihat nama/kodenya.
 */
class ProjectPolicy
{
    /**
     * Determine whether the user can view any models.
     */
    public function viewAny(User $user): bool
    {
        return true;
    }

    /**
     * Melihat proyek: pemilik proyek pribadi, anggota proyek tim, atau super admin untuk proyek tim.
     */
    public function view(User $user, Project $project): bool
    {
        if ($project->is_team) {
            return $user->isSuperAdmin() || $project->hasMember($user);
        }

        return $user->id === $project->user_id;
    }

    /**
     * Memasang proyek di transaksi (form, Mode Proyek, chip, AI): pemilik proyek pribadi atau anggota proyek tim.
     * Super admin yang bukan anggota tidak bisa memakai proyek tim untuk transaksinya sendiri.
     */
    public function use(User $user, Project $project): bool
    {
        return $project->isUsableBy($user);
    }

    /**
     * Membuat proyek pribadi. Semua pengguna boleh.
     */
    public function create(User $user): bool
    {
        return true;
    }

    /**
     * Membuat proyek tim. Hanya super admin.
     */
    public function createTeam(User $user): bool
    {
        return $user->isSuperAdmin();
    }

    /**
     * Mengubah/mengarsipkan: pemilik proyek pribadi, atau super admin untuk proyek tim.
     */
    public function update(User $user, Project $project): bool
    {
        if ($project->is_team) {
            return $user->isSuperAdmin();
        }

        return $user->id === $project->user_id;
    }

    /**
     * Menghapus hanya untuk proyek pribadi milik sendiri. Proyek tim cukup diarsipkan.
     */
    public function delete(User $user, Project $project): bool
    {
        return ! $project->is_team && $user->id === $project->user_id;
    }

    /**
     * Rekap proyek tim (transaksi semua anggota, read-only). Hanya super admin, hanya proyek tim.
     */
    public function viewTeamReport(User $user, Project $project): bool
    {
        return $project->is_team && $user->isSuperAdmin();
    }

    /**
     * Determine whether the user can restore the model.
     */
    public function restore(User $user, Project $project): bool
    {
        return $this->update($user, $project);
    }

    /**
     * Determine whether the user can permanently delete the model.
     */
    public function forceDelete(User $user, Project $project): bool
    {
        return false;
    }
}
