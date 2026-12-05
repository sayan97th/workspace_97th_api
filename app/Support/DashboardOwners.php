<?php

namespace App\Support;

use App\Models\User;
use App\Models\WorkspaceNavigationItem;
use Illuminate\Support\Facades\DB;

/**
 * Dashboard owners, like monday.com's crown in "Invite team members & guests": besides the
 * dashboard's creator and its Administration owner (`owner_id`), anyone added to the dashboard
 * can be made an owner (`board_collaborators.is_owner`). Owners edit the dashboard and manage
 * who can open it, see {@see BoardManagementGate} and {@see BoardEditGate}.
 *
 * Only dashboards honor the flag, so boards keep their own ownership rules untouched.
 */
class DashboardOwners
{
    /**
     * Whether `$user` was made an owner of `$item` through the dashboard's permissions dialog.
     */
    public static function isAddedOwner(WorkspaceNavigationItem $item, User $user): bool
    {
        if (! $item->isDashboard()) {
            return false;
        }

        return DB::table('board_collaborators')
            ->where('board_id', $item->id)
            ->where('user_id', $user->id)
            ->where('is_owner', true)
            ->exists();
    }

    /**
     * Whether `$user` owns `$item` without the flag: its creator or its Administration owner.
     * Their crown can never be taken away from the dialog.
     */
    public static function isBuiltInOwner(WorkspaceNavigationItem $item, User $user): bool
    {
        return $item->created_by_id === $user->id || ($item->owner_id !== null && $item->owner_id === $user->id);
    }
}
