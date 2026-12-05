<?php

namespace App\Http\Controllers\Dashboard;

use App\Http\Controllers\Controller;
use App\Http\Requests\Dashboard\StoreDashboardMembersRequest;
use App\Http\Requests\Dashboard\UpdateDashboardMemberRequest;
use App\Models\User;
use App\Models\WorkspaceNavigationItem;
use App\Services\Dashboard\DashboardPermissionService;
use App\Support\BoardEditGate;
use App\Support\BoardManagementGate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Dashboard permissions, like monday.com's "Invite team members & guests": who was added to
 * the dashboard, who owns it (crown), and which connected boards each person still needs
 * access to. Owners manage the list, everyone who can open the dashboard can read it.
 */
class DashboardPermissionController extends Controller
{
    public function __construct(private readonly DashboardPermissionService $permissions) {}

    /**
     * GET /api/dashboards/{item}/members
     */
    public function index(Request $request, WorkspaceNavigationItem $item): JsonResponse
    {
        $this->ensureDashboard($item);

        return $this->listResponse($request, $item);
    }

    /**
     * POST /api/dashboards/{item}/members
     */
    public function store(StoreDashboardMembersRequest $request, WorkspaceNavigationItem $item): JsonResponse
    {
        $this->ensureDashboard($item);
        BoardManagementGate::authorize($item, $request->user(), 'invite people to this dashboard');

        $this->permissions->addMembers($item, $request->validated('user_ids'), $request->user());

        return $this->listResponse($request, $item, 'People added to the dashboard.', 201);
    }

    /**
     * PATCH /api/dashboards/{item}/members/{member}
     */
    public function update(UpdateDashboardMemberRequest $request, WorkspaceNavigationItem $item, User $member): JsonResponse
    {
        $this->ensureDashboard($item);
        BoardManagementGate::authorize($item, $request->user(), 'change the owners of this dashboard');

        $this->permissions->setOwner($item, $member, $request->boolean('is_owner'));

        return $this->listResponse($request, $item, 'Dashboard owners updated.');
    }

    /**
     * DELETE /api/dashboards/{item}/members/{member}
     */
    public function destroy(Request $request, WorkspaceNavigationItem $item, User $member): JsonResponse
    {
        $this->ensureDashboard($item);
        BoardManagementGate::authorize($item, $request->user(), 'remove people from this dashboard');

        $this->permissions->removeMember($item, $member);

        return $this->listResponse($request, $item, 'Removed from the dashboard.');
    }

    /**
     * POST /api/dashboards/{item}/members/{member}/board-access
     *
     * "Give access": adds the person to the connected boards they cannot open yet, for every
     * board the caller may share.
     */
    public function grantBoardAccess(Request $request, WorkspaceNavigationItem $item, User $member): JsonResponse
    {
        $this->ensureDashboard($item);
        BoardManagementGate::authorize($item, $request->user(), 'manage access to this dashboard');

        $granted = $this->permissions->grantBoardAccess($item, $member, $request->user());

        return $this->listResponse(
            $request,
            $item,
            count($granted) === 1 ? 'Added to 1 board.' : 'Added to '.count($granted).' boards.',
        );
    }

    private function listResponse(Request $request, WorkspaceNavigationItem $item, ?string $message = null, int $status = 200): JsonResponse
    {
        $item->unsetRelation('collaborators');

        return response()->json(array_filter([
            'message' => $message,
            'data' => $this->permissions->members($item, $request->user()),
            'can_manage' => BoardManagementGate::allows($item, $request->user()),
            'edit_permission' => BoardEditGate::permission($item)->value,
        ], fn ($value) => $value !== null), $status);
    }

    private function ensureDashboard(WorkspaceNavigationItem $item): void
    {
        abort_unless($item->isDashboard(), 404, 'This item is not a dashboard.');
    }
}
