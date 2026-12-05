<?php

namespace App\Services\Dashboard;

use App\Models\DashboardBoard;
use App\Models\User;
use App\Models\WorkspaceNavigationItem;
use App\Services\Slack\SlackNotifier;
use App\Support\BoardManagementGate;
use App\Support\DashboardOwners;
use App\Support\VisibleBoards;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Dashboard permissions, like monday.com's "Invite team members & guests": the people added to
 * a dashboard, which of them own it (crown), and which connected boards each one still cannot
 * open. A dashboard never shares a board's data on its own, so someone without access to a
 * connected board sees nothing of it on the dashboard until they are added to that board.
 *
 * People are stored as the dashboard's `board_collaborators`, the same rows that open a private
 * board, with `is_owner` for the crown.
 */
class DashboardPermissionService
{
    /** How many people one dashboard lists, like a board's Share dialog. */
    public const MAX_MEMBERS = 500;

    public function __construct(private readonly SlackNotifier $slack_notifier) {}

    /**
     * The dashboard's people: its creator and Administration owner first (owners that can never
     * be removed), then everyone added to it, each with the connected boards they cannot open.
     *
     * @return array<int, array<string, mixed>>
     */
    public function members(WorkspaceNavigationItem $dashboard, User $viewer): array
    {
        $dashboard->loadMissing(['creator', 'owner', 'collaborators']);
        $boards = $this->connectedBoards($dashboard);
        $viewer_boards = $this->viewerBoardAccess($boards, $viewer);

        $people = collect();
        foreach ([$dashboard->creator, $dashboard->owner] as $built_in) {
            if ($built_in !== null && ! $people->has($built_in->id)) {
                $people->put($built_in->id, $this->entry($built_in, true, true, $boards, $viewer_boards));
            }
        }

        foreach ($dashboard->collaborators as $collaborator) {
            if ($people->has($collaborator->id) || $collaborator->is_deactivated) {
                continue;
            }
            $people->put(
                $collaborator->id,
                $this->entry($collaborator, (bool) $collaborator->pivot->is_owner, false, $boards, $viewer_boards),
            );
        }

        return $people->take(self::MAX_MEMBERS)->values()->all();
    }

    /**
     * Adds members of the dashboard's workspace to it. People already on it are left as they are.
     * Everyone new hears about it on Slack, since no email goes out for this.
     *
     * @param  array<int, int>  $user_ids
     */
    public function addMembers(WorkspaceNavigationItem $dashboard, array $user_ids, User $actor): void
    {
        $members = $dashboard->workspace->users()
            ->whereIn('users.id', $user_ids)
            ->get()
            ->reject(fn (User $member) => $member->is_deactivated);

        if ($members->isEmpty()) {
            throw ValidationException::withMessages([
                'user_ids' => 'Only members of this workspace can be added to the dashboard.',
            ]);
        }

        $existing_ids = $dashboard->collaborators()->pluck('users.id')
            ->push($dashboard->created_by_id, $dashboard->owner_id)
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->all();

        $new_members = $members->reject(fn (User $member) => in_array($member->id, $existing_ids, true))->values();
        if ($dashboard->collaborators()->count() + $new_members->count() > self::MAX_MEMBERS) {
            throw ValidationException::withMessages([
                'user_ids' => 'A dashboard can have up to '.self::MAX_MEMBERS.' people.',
            ]);
        }

        $dashboard->collaborators()->syncWithoutDetaching(
            $new_members->mapWithKeys(fn (User $member) => [$member->id => ['invited_by' => $actor->id, 'is_owner' => false]])->all()
        );

        foreach ($new_members as $member) {
            $this->slack_notifier->notifyBoardAccessGranted($dashboard, $member, $actor);
        }
    }

    /**
     * Gives or takes the crown. The creator and the Administration owner always keep theirs,
     * so a dashboard is never left without an owner.
     */
    public function setOwner(WorkspaceNavigationItem $dashboard, User $member, bool $is_owner): void
    {
        if (DashboardOwners::isBuiltInOwner($dashboard, $member)) {
            throw ValidationException::withMessages([
                'is_owner' => "The dashboard's creator is always one of its owners.",
            ]);
        }

        $this->ensureMember($dashboard, $member);
        $dashboard->collaborators()->updateExistingPivot($member->id, ['is_owner' => $is_owner]);
    }

    /**
     * Removes someone from the dashboard. The creator and the Administration owner cannot be removed.
     */
    public function removeMember(WorkspaceNavigationItem $dashboard, User $member): void
    {
        if (DashboardOwners::isBuiltInOwner($dashboard, $member)) {
            throw ValidationException::withMessages([
                'member' => "The dashboard's creator cannot be removed.",
            ]);
        }

        $this->ensureMember($dashboard, $member);
        $dashboard->collaborators()->detach($member->id);
    }

    /**
     * Adds `$member` to every connected board they cannot open yet and `$actor` may share,
     * so the dashboard shows them those boards' content. Returns the ids of the boards granted.
     *
     * @return array<int, int>
     */
    public function grantBoardAccess(WorkspaceNavigationItem $dashboard, User $member, User $actor): array
    {
        $granted = [];

        foreach ($this->connectedBoards($dashboard) as $board) {
            if (VisibleBoards::canView($member, $board)) {
                continue;
            }
            if (! VisibleBoards::canView($actor, $board) || ! BoardManagementGate::allows($board, $actor)) {
                continue;
            }

            $board->collaborators()->syncWithoutDetaching([$member->id => ['invited_by' => $actor->id]]);
            $this->slack_notifier->notifyBoardAccessGranted($board, $member, $actor);
            $granted[] = $board->id;
        }

        if ($granted === []) {
            throw ValidationException::withMessages([
                'boards' => 'Ask the owners of these boards to add this person.',
            ]);
        }

        return $granted;
    }

    /**
     * The boards connected to the dashboard that still exist, in stacking order.
     *
     * @return Collection<int, WorkspaceNavigationItem>
     */
    private function connectedBoards(WorkspaceNavigationItem $dashboard): Collection
    {
        return $dashboard->dashboardBoards()
            ->with('board')
            ->get()
            ->map(fn (DashboardBoard $link) => $link->board)
            ->filter(fn (?WorkspaceNavigationItem $board) => $board !== null && ! $board->is_archived)
            ->values();
    }

    /**
     * For each connected board, whether the viewer may read its name and share it.
     *
     * @param  Collection<int, WorkspaceNavigationItem>  $boards
     * @return array<int, array{can_view: bool, can_grant: bool}>
     */
    private function viewerBoardAccess(Collection $boards, User $viewer): array
    {
        return $boards->mapWithKeys(function (WorkspaceNavigationItem $board) use ($viewer) {
            $can_view = VisibleBoards::canView($viewer, $board);

            return [$board->id => [
                'can_view' => $can_view,
                'can_grant' => $can_view && BoardManagementGate::allows($board, $viewer),
            ]];
        })->all();
    }

    /**
     * One person of the dashboard. Boards the viewer cannot open are listed without their name.
     *
     * @param  Collection<int, WorkspaceNavigationItem>  $boards
     * @param  array<int, array{can_view: bool, can_grant: bool}>  $viewer_boards
     * @return array<string, mixed>
     */
    private function entry(User $person, bool $is_owner, bool $is_built_in_owner, Collection $boards, array $viewer_boards): array
    {
        $missing_boards = $boards
            ->reject(fn (WorkspaceNavigationItem $board) => VisibleBoards::canView($person, $board))
            ->map(fn (WorkspaceNavigationItem $board) => [
                'id' => $board->id,
                'label' => $viewer_boards[$board->id]['can_view'] ? $board->label : null,
                'can_grant' => $viewer_boards[$board->id]['can_grant'],
            ])
            ->values()
            ->all();

        return [
            'id' => $person->id,
            'full_name' => $person->full_name,
            'email' => $person->email,
            'job_title' => $person->job_title,
            'profile_photo_url' => $person->profile_photo_url,
            'is_owner' => $is_owner || $is_built_in_owner,
            'is_built_in_owner' => $is_built_in_owner,
            'missing_boards' => $missing_boards,
        ];
    }

    private function ensureMember(WorkspaceNavigationItem $dashboard, User $member): void
    {
        if (! $dashboard->collaborators()->where('users.id', $member->id)->exists()) {
            abort(404, 'This person was not added to the dashboard.');
        }
    }
}
