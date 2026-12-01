<?php

namespace App\Policies;

use App\Models\Transactional;
use App\Models\User;
use Illuminate\Auth\Access\Response;
use Illuminate\Support\Facades\DB;

final class TransactionalPolicy
{
    public function view(User $user, Transactional $project): Response
    {
        $allowed = $user->is_active && !$project->deleted_at && match ((int) $user->role_id) {
            1 => true,
            2 => $this->belongsToTeam($user, (int) $project->team_id),
            3 => (int) $user->user_id === (int) $project->user_id,
            default => false,
        };

        return $allowed ? Response::allow() : Response::denyAsNotFound();
    }

    public function update(User $user, Transactional $project): Response
    {
        $visibility = $this->view($user, $project);
        if ($visibility->denied()) {
            return $visibility;
        }

        if ((int) $user->role_id === 3 && !$this->belongsToTeam($user, (int) $project->team_id)) {
            return Response::deny('หมดสมาชิกทีมของโครงการ กรุณาติดต่อผู้ดูแลระบบ');
        }

        return Response::allow();
    }

    public function create(User $user, int $teamId): bool
    {
        return $user->is_active && (int) $user->role_id === 3 && $this->belongsToTeam($user, $teamId);
    }

    public function delete(User $user, Transactional $project): bool
    {
        return $user->is_active && !$project->deleted_at && (int) $user->role_id === 1;
    }

    public function transfer(User $user, Transactional $project): bool
    {
        return $this->delete($user, $project);
    }

    private function belongsToTeam(User $user, int $teamId): bool
    {
        $membership = DB::table('transactional_team')
            ->where('user_id', $user->user_id)
            ->where('team_id', $teamId);

        if (DB::transactionLevel() > 0) {
            return $membership->lockForUpdate()->first(['team_id']) !== null;
        }

        return $membership->exists();
    }
}
