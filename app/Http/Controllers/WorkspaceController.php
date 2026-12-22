<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreWorkspaceRequest;
use App\Models\ActivityLog;
use App\Models\Board;
use App\Models\Comment;
use App\Models\Item;
use App\Models\Page;
use App\Models\Project;
use App\Models\TaskList;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceInvitation;
use App\Support\Files\WorkspaceFiles;
use App\Support\Notifications\WorkspaceNotifications;
use App\Support\Uploads;
use App\Support\Workspaces\WorkspaceInvites;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class WorkspaceController extends Controller
{
    /**
     * Display a listing of the user's workspaces.
     */
    public function index(Request $request): Response
    {
        $user = $request->user();

        $workspaces = $user->workspaces()
            ->withCount(['projects', 'users'])
            ->with('owner:id,name,email')
            ->latest()
            ->get();

        return Inertia::render('Workspaces/Index', [
            'workspaces' => $workspaces,
        ]);
    }

    /**
     * Show the form for creating a new workspace.
     */
    public function create(): Response
    {
        return Inertia::render('Workspaces/Create');
    }

    /**
     * Store a newly created workspace.
     */
    public function store(StoreWorkspaceRequest $request)
    {
        $validated = $request->validated();

        // plan limit (free workspaces per owner), the creator becomes its admin — shared with the App API
        $workspace = Workspace::createOwnedBy($request->user(), $validated['name'], $validated['description'] ?? null);

        return redirect()->route('workspaces.show', $workspace)
            ->with('success', 'Workspace created successfully.');
    }

    /**
     * Display the specified workspace.
     */
    public function show(Request $request, Workspace $workspace): Response
    {
        $this->authorize('view', $workspace);

        $workspace->load([
            'projects' => function ($query) {
                $query->withCount(['boards', 'pages'])
                    ->withCount([
                        'items as items_active' => fn ($q) => $q->whereNull('completed_at'),
                        'items as items_done' => fn ($q) => $q->whereNotNull('completed_at'),
                    ])
                    ->latest();
            },
            'bookmarks' => function ($query) use ($request) {
                $query->visibleTo($request->user())->limit(6)->orderBy('position');
            },
            'snippetCollections' => function ($query) {
                $query->withCount('snippets')->limit(6);
            },
            'users:id,name,email',
            'owner:id,name,email',
        ]);

        // Only show projects the user has access to
        $workspace->setRelation(
            'projects',
            $workspace->projects->filter(fn ($project) => $request->user()->hasProjectAccess($project))->values()
        );

        $userRole = $request->user()->workspaceRole($workspace);

        // ── Home metrics (scoped to accessible projects) ───────────────────
        $projectIds = $workspace->projects->pluck('id');

        $openTasks = Item::whereIn('project_id', $projectIds)->whereNull('completed_at')->count();
        $doneLast7d = Item::whereIn('project_id', $projectIds)
            ->where('completed_at', '>=', now()->subDays(7))
            ->count();

        $recentlyCompleted = Item::whereIn('project_id', $projectIds)
            ->whereNotNull('completed_at')
            ->where('completed_at', '>=', now()->subDays(30))
            ->get(['created_at', 'completed_at']);
        $avgCycleDays = $recentlyCompleted->count()
            ? round($recentlyCompleted->avg(fn ($i) => $i->created_at->diffInHours($i->completed_at) / 24), 1)
            : null;

        $upcomingDue = Item::whereIn('project_id', $projectIds)
            ->whereNull('completed_at')
            ->whereNotNull('due_date')
            ->whereDate('due_date', '>=', now()->startOfDay())
            ->with(['board:id,slug,name,project_id', 'board.project:id,slug,name,color'])
            ->orderBy('due_date')
            ->limit(5)
            ->get(['id', 'key', 'title', 'due_date', 'board_id', 'project_id']);

        $recentActivity = Item::whereIn('project_id', $projectIds)
            ->with([
                'assignee:id,name,email,avatar',
                'board:id,slug,name,project_id',
                'board.project:id,slug,name,color',
            ])
            ->orderByDesc('updated_at')
            ->limit(6)
            ->get(['id', 'key', 'title', 'board_id', 'project_id', 'assigned_to', 'updated_at', 'created_at', 'completed_at']);

        $pinnedBoards = Board::whereIn('project_id', $projectIds)
            ->with('project:id,slug,name,color')
            ->withCount([
                'items as active_count' => fn ($q) => $q->whereNull('completed_at'),
                'items as done_count' => fn ($q) => $q->whereNotNull('completed_at'),
            ])
            ->orderByDesc('updated_at')
            ->limit(3)
            ->get(['id', 'name', 'slug', 'project_id', 'updated_at']);

        $lists = TaskList::whereIn('project_id', $projectIds)
            ->withCount('items')
            ->with('project:id,slug,name,color')
            ->orderByDesc('updated_at')
            ->limit(6)
            ->get(['id', 'name', 'slug', 'project_id', 'updated_at']);

        $documents = Page::whereIn('project_id', $projectIds)
            ->where('type', 'page')
            ->visibleTo($request->user())
            ->with('project:id,slug,name,color')
            ->orderByDesc('updated_at')
            ->limit(6)
            // uuid: pages are addressed by it (the home linked to /pages/{id}, which is a 500 on PostgreSQL)
            ->get(['id', 'uuid', 'name', 'slug', 'icon', 'project_id', 'updated_at']);

        return Inertia::render('Workspaces/Show', [
            'workspace' => $workspace,
            'userRole' => $userRole,
            'stats' => [
                'open_tasks' => $openTasks,
                'done_last_7d' => $doneLast7d,
                'avg_cycle_days' => $avgCycleDays,
            ],
            'upcomingDue' => $upcomingDue,
            'recentActivity' => $recentActivity,
            'pinnedBoards' => $pinnedBoards,
            'lists' => $lists,
            'documents' => $documents,
        ]);
    }

    /**
     * Return workspace members as JSON (for assignee dropdowns, etc.).
     */
    public function users(Request $request, Workspace $workspace): JsonResponse
    {
        $this->authorize('view', $workspace);

        $users = $workspace->users()->get(['users.id', 'name', 'email', 'avatar']);

        return response()->json($users);
    }

    /**
     * Display a workspace member's profile page.
     */
    public function memberProfile(Request $request, Workspace $workspace, User $user): Response
    {
        $this->authorize('view', $workspace);

        if (! $workspace->hasUser($user)) {
            abort(404);
        }

        // only what the viewer may open themselves — not every project of the workspace
        $workspaceProjectIds = array_values(array_intersect(
            $workspace->projects()->pluck('id')->all(),
            $request->user()->accessibleProjectIds(),
        ));

        $role = $user->workspaceRole($workspace);

        $assignedItems = Item::query()
            ->where('assigned_to', $user->id)
            ->whereHas('board', fn ($q) => $q->whereIn('project_id', $workspaceProjectIds))
            ->with([
                'board:id,name,slug,project_id',
                'board.project:id,name,slug,workspace_id',
                'column:id,name,is_done_column',
                'priority:id,name,slug,icon,color',
            ])
            ->latest('updated_at')
            ->limit(20)
            ->get(['id', 'uuid', 'key', 'title', 'board_id', 'column_id', 'priority_id', 'assigned_to', 'due_date', 'completed_at', 'updated_at']);

        $recentComments = Comment::query()
            ->where('user_id', $user->id)
            ->whereHas('item', fn ($q) => $q->whereHas('board', fn ($q2) => $q2->whereIn('project_id', $workspaceProjectIds)))
            ->with([
                'item:id,key,title,board_id',
                'item.board:id,name,slug,project_id',
                'item.board.project:id,name,slug,workspace_id',
            ])
            ->latest()
            ->limit(10)
            ->get(['id', 'item_id', 'user_id', 'body', 'created_at']);

        $recentPages = Page::query()
            ->where('last_edited_by', $user->id)
            ->whereIn('project_id', $workspaceProjectIds)
            ->visibleTo($request->user())
            ->with(['project:id,name,slug,workspace_id'])
            ->latest('updated_at')
            ->limit(10)
            ->get(['id', 'uuid', 'name', 'icon', 'project_id', 'status', 'updated_at']);

        // Only activity on this workspace's items — the log spans every workspace
        $activityLogs = ActivityLog::query()
            ->where('user_id', $user->id)
            ->where('loggable_type', Item::class)
            ->whereIn('loggable_id', Item::whereIn('project_id', $workspaceProjectIds)->select('id'))
            ->latest()
            ->limit(20)
            ->get(['id', 'loggable_type', 'loggable_id', 'action', 'changes', 'metadata', 'created_at']);

        $projects = Project::query()
            ->whereIn('id', $workspaceProjectIds)
            ->where(function ($q) use ($user) {
                $q->where('created_by', $user->id)
                    ->orWhereHas('users', fn ($q2) => $q2->where('user_id', $user->id));
            })
            ->get(['id', 'name', 'slug', 'key', 'icon', 'description']);

        return Inertia::render('Workspaces/MemberProfile', [
            'workspace' => $workspace,
            'member' => $user->only(['id', 'name', 'email', 'avatar', 'avatar_display', 'bio', 'phone', 'created_at']),
            'memberRole' => $role,
            'assignedItems' => $assignedItems,
            'recentComments' => $recentComments,
            'recentPages' => $recentPages,
            'activityLogs' => $activityLogs,
            'projects' => $projects,
        ]);
    }

    /**
     * Build the props array for the Workspaces/Edit page (shared by edit() and inviteMember when returning confirm step).
     */
    private function editPageProps(Request $request, Workspace $workspace): array
    {
        $workspace->load(['users:id,name,email', 'owner:id,name,email']);

        $pendingInvitations = $workspace->invitations()
            ->valid()
            ->with('inviter:id,name')
            ->orderBy('created_at', 'desc')
            ->get()
            ->map(fn ($inv) => [
                'id' => $inv->id,
                'email' => $inv->email,
                'role' => $inv->role,
                'expires_at' => $inv->expires_at->toIso8601String(),
                'created_at' => $inv->created_at->toIso8601String(),
                'inviter' => $inv->inviter ? ['id' => $inv->inviter->id, 'name' => $inv->inviter->name] : null,
            ]);

        $userRole = $request->user()->workspaceRole($workspace);

        return [
            'workspace' => $workspace,
            'pendingInvitations' => $pendingInvitations,
            'userRole' => $userRole,
            'timezones' => \DateTimeZone::listIdentifiers(),
            'industries' => [
                'technology' => 'Technology',
                'healthcare' => 'Healthcare',
                'finance' => 'Finance & Banking',
                'education' => 'Education',
                'retail' => 'Retail & E-commerce',
                'manufacturing' => 'Manufacturing',
                'marketing' => 'Marketing & Advertising',
                'consulting' => 'Consulting',
                'real_estate' => 'Real Estate',
                'entertainment' => 'Entertainment & Media',
                'nonprofit' => 'Non-Profit',
                'government' => 'Government',
                'other' => 'Other',
            ],
            'companySizes' => [
                '1-10' => '1-10 employees',
                '11-50' => '11-50 employees',
                '51-200' => '51-200 employees',
                '201-500' => '201-500 employees',
                '501-1000' => '501-1000 employees',
                '1001-5000' => '1001-5000 employees',
                '5001+' => '5001+ employees',
            ],
        ];
    }

    /**
     * Show the form for editing the specified workspace.
     */
    public function edit(Request $request, Workspace $workspace): Response
    {
        $this->authorize('update', $workspace);

        return Inertia::render('Workspaces/Edit', $this->editPageProps($request, $workspace));
    }

    /**
     * Update the specified workspace.
     */
    public function update(Request $request, Workspace $workspace)
    {
        $this->authorize('update', $workspace);

        $validated = $request->validate([
            'name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('workspaces', 'name')
                    ->where(fn ($q) => $q
                        ->where('owner_id', $workspace->owner_id)
                        ->whereNull('deleted_at'))
                    ->ignore($workspace->id),
            ],
            'description' => 'nullable|string|max:1000',
            'website' => 'nullable|url|max:255',
            'industry' => 'nullable|string|max:100',
            'company_size' => 'nullable|string|max:50',
            'timezone' => 'nullable|timezone:all|max:100',
            'language' => 'nullable|string|max:10',
            'currency' => 'nullable|string|max:10',
            'is_public' => 'nullable|boolean',
            'logo' => 'nullable|file|image|max:2048',
            'header_image' => 'nullable|file|image|max:4096',
            'remove_header_image' => 'nullable|boolean',
            'social_links' => 'nullable|array',
            'social_links.twitter' => 'nullable|url|max:255',
            'social_links.linkedin' => 'nullable|url|max:255',
            'social_links.github' => 'nullable|url|max:255',
            'branding' => 'nullable|array',
            'branding.primary_color' => 'nullable|string|max:20',
            'branding.secondary_color' => 'nullable|string|max:20',
        ]);

        // Only update logo/header when a new file was uploaded; never overwrite with null
        if (! $request->hasFile('logo')) {
            unset($validated['logo']);
        } else {
            $file = $request->file('logo');
            $validated['logo'] = WorkspaceFiles::store($workspace, $file, 'workspaces/logos', Uploads::imageName($file), 'workspace_logo', $request->user());
            $supersededLogo = $workspace->getRawOriginal('logo');
        }

        if ($request->boolean('remove_header_image')) {
            $validated['header_image'] = null;
            $supersededHeader = $workspace->getRawOriginal('header_image');
        } elseif (! $request->hasFile('header_image')) {
            unset($validated['header_image']);
        } else {
            $file = $request->file('header_image');
            $validated['header_image'] = WorkspaceFiles::store($workspace, $file, 'workspaces/headers', Uploads::imageName($file), 'workspace_header', $request->user());
            $supersededHeader = $workspace->getRawOriginal('header_image');
        }
        unset($validated['remove_header_image']);

        $workspace->update($validated);

        // the replaced logo / header is deleted and its bytes go back (Codex web review C)
        WorkspaceFiles::forget($workspace, $supersededLogo ?? null, 'workspaces/logos/');
        WorkspaceFiles::forget($workspace, $supersededHeader ?? null, 'workspaces/headers/');

        return redirect()->back()
            ->with('success', 'Workspace updated successfully.');
    }

    /**
     * Remove the specified workspace.
     */
    public function destroy(Workspace $workspace)
    {
        $this->authorize('delete', $workspace);

        $workspace->delete();

        return redirect()->route('workspaces.index')
            ->with('success', 'Workspace deleted successfully.');
    }

    /**
     * Invite a member to the workspace.
     * If the email belongs to an existing user, add them. If not, ask for confirmation then create a pending invitation (30 days) and send an email.
     */
    public function inviteMember(Request $request, Workspace $workspace)
    {
        $this->authorize('update', $workspace);

        $validated = $request->validate([
            'email' => 'required|email',
            'role' => ['required', Rule::in(WorkspaceInvites::ROLES)],
            'confirm_send_invitation' => 'sometimes|boolean',
        ]);

        // shared with the App API (BRAI-390): already a member → `email` error, member limit, add or invite
        $invite = WorkspaceInvites::invite($workspace, $request->user(), $validated['email'], $validated['role'], (bool) ($validated['confirm_send_invitation'] ?? false));

        if ($invite['result'] === WorkspaceInvites::MEMBER_ADDED) {
            return redirect()->back()
                ->with('success', "{$invite['user']->name} has been added to the workspace.")
                ->with('invite_result', 'member_added');
        }

        // No user with this email: return 409 so frontend can show "send invitation?" modal without redirect
        if ($invite['result'] === WorkspaceInvites::CONFIRM_REQUIRED) {
            return response()->json([
                'confirm_required' => true,
                'email' => $invite['email'],
                'role' => $invite['role'],
            ], 409);
        }

        return redirect()->back()
            ->with('success', "An invitation has been sent to {$invite['email']}. They join when they open the link in it (valid for 30 days).")
            ->with('invite_result', 'invitation_sent');
    }

    /**
     * Update a member's role in the workspace.
     */
    public function updateMemberRole(Request $request, Workspace $workspace, User $user)
    {
        $this->authorize('update', $workspace);

        $validated = $request->validate([
            'role' => 'required|in:admin,editor,member,viewer',
        ]);

        // Don't allow changing owner's role
        if ($user->id === $workspace->owner_id) {
            return redirect()->back()
                ->withErrors(['role' => 'Cannot change the owner\'s role.']);
        }

        $oldRole = $user->workspaceRole($workspace);
        $workspace->users()->updateExistingPivot($user->id, [
            'role' => $validated['role'],
        ]);
        WorkspaceNotifications::roleChanged($workspace, $user, $request->user(), $oldRole, $validated['role']);

        return redirect()->back()
            ->with('success', "Updated {$user->name}'s role to {$validated['role']}.");
    }

    /**
     * Remove a member from the workspace.
     */
    public function removeMember(Request $request, Workspace $workspace, User $user)
    {
        $this->authorize('update', $workspace);

        // Don't allow removing the owner
        if ($user->id === $workspace->owner_id) {
            return redirect()->back()
                ->withErrors(['user' => 'Cannot remove the workspace owner.']);
        }

        $workspace->removeUser($user);

        return redirect()->back()
            ->with('success', "Removed {$user->name} from the workspace.");
    }

    /**
     * Cancel a pending workspace invitation.
     */
    public function cancelInvitation(Request $request, Workspace $workspace, WorkspaceInvitation $invitation)
    {
        $this->authorize('update', $workspace);

        if ($invitation->workspace_id !== $workspace->id) {
            abort(404);
        }

        if ($invitation->accepted_at !== null) {
            return redirect()->back()
                ->with('error', 'This invitation has already been accepted.');
        }

        $email = $invitation->email;
        $invitation->delete();

        return redirect()->back()
            ->with('success', "Invitation to {$email} has been cancelled.");
    }
}
