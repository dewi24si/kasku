<?php

namespace App\Policies;

use App\Models\Reimbursement;
use App\Models\User;

class ReimbursementPolicy
{
    /**
     * Determine whether the user can view any models.
     */
    public function viewAny(User $user): bool
    {
        return true;
    }

    /**
     * Pemilik selalu boleh. Super admin hanya boleh melihat/mengunduh pengajuan yang proyeknya proyek tim.
     * Mengubah, membatalkan, dan menyelesaikan tetap hanya pemilik (update).
     */
    public function view(User $user, Reimbursement $reimbursement): bool
    {
        if ($user->id === $reimbursement->user_id) {
            return true;
        }

        return $user->isSuperAdmin() && $reimbursement->project_id !== null && $reimbursement->project?->is_team === true;
    }

    /**
     * Determine whether the user can create models.
     */
    public function create(User $user): bool
    {
        return true;
    }

    /**
     * Determine whether the user can update the model.
     */
    public function update(User $user, Reimbursement $reimbursement): bool
    {
        return $user->id === $reimbursement->user_id;
    }

    /**
     * Determine whether the user can delete the model.
     */
    public function delete(User $user, Reimbursement $reimbursement): bool
    {
        return $user->id === $reimbursement->user_id;
    }

    /**
     * Determine whether the user can restore the model.
     */
    public function restore(User $user, Reimbursement $reimbursement): bool
    {
        return $user->id === $reimbursement->user_id;
    }

    /**
     * Determine whether the user can permanently delete the model.
     */
    public function forceDelete(User $user, Reimbursement $reimbursement): bool
    {
        return false;
    }
}
