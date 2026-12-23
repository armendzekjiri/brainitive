<?php

namespace App\Http\Controllers;

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\Dashboard;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Dashboard\DashboardWidgets;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The dashboard (v1.56.0): one page of widgets per person and workspace. The page gets the layout and the
 * catalog; every widget then asks for its own data (`data`), so a slow or broken one never holds up the rest.
 */
class DashboardController extends Controller
{
    /** Where sign-in and the logo lead: the dashboard of the workspace used last (or the first one). */
    public function home(Request $request): RedirectResponse
    {
        $user = $request->user();
        // the workspace of this session; after a new sign-in the one whose dashboard was arranged last; else the first
        $last = $request->hasSession() ? $request->session()->get(HandleInertiaRequests::LAST_WORKSPACE_SLUG_SESSION_KEY) : null;
        $workspace = (is_string($last) ? $user->workspaces()->where('slug', $last)->first() : null)
            ?? $user->workspaces()->whereIn('workspaces.id', Dashboard::where('user_id', $user->id)->latest('updated_at')->limit(1)->select('workspace_id'))->first()
            ?? $user->workspaces()->orderBy('workspaces.name')->first();

        return $workspace ? redirect()->route('dashboard.show', $workspace->slug) : redirect()->route('workspaces.index');
    }

    public function show(Request $request, Workspace $workspace): Response
    {
        $this->authorize('view', $workspace);
        $user = $request->user();

        return Inertia::render('Dashboards/Show', [
            'workspace' => $workspace->only(['id', 'name', 'slug']),
            'widgets' => self::widgets($user, $workspace),
            'catalog' => DashboardWidgets::catalog(),
            'columns' => ['min' => DashboardWidgets::MIN_COLS, 'max' => DashboardWidgets::MAX_COLS],
            'choices' => DashboardWidgets::choices($user, $workspace),
            'maxWidgets' => DashboardWidgets::MAX_WIDGETS,
        ]);
    }

    /** Save the whole layout: order, widths, heights, titles and settings of every widget. */
    public function update(Request $request, Workspace $workspace): JsonResponse
    {
        $this->authorize('view', $workspace);
        $request->validate(['widgets' => ['present', 'array', 'max:'.DashboardWidgets::MAX_WIDGETS]]);
        $user = $request->user();

        $widgets = DashboardWidgets::normalize($request->input('widgets'), $user, $workspace);
        Dashboard::updateOrCreate(['workspace_id' => $workspace->id, 'user_id' => $user->id], ['widgets' => $widgets]);

        return response()->json(['widgets' => $widgets]);
    }

    /** What one widget of the reader's own dashboard shows right now. */
    public function data(Request $request, Workspace $workspace, string $widget): JsonResponse
    {
        $this->authorize('view', $workspace);
        $user = $request->user();
        // only the asked widget is checked again against what exists now, not the whole layout on every request
        $stored = Dashboard::where('workspace_id', $workspace->id)->where('user_id', $user->id)->value('widgets');
        $stored = is_string($stored) ? json_decode($stored, true) : $stored;
        $raw = collect($stored === null ? DashboardWidgets::defaults() : (is_array($stored) ? $stored : []))
            ->first(fn ($w) => is_array($w) && ($w['id'] ?? null) === $widget);
        $found = $raw === null ? null : (DashboardWidgets::normalize([$raw], $user, $workspace)[0] ?? null);
        abort_if($found === null, 404);

        return response()->json(DashboardWidgets::data($found, $user, $workspace))->header('Cache-Control', 'private, no-store');
    }

    /** The stored layout, checked again against what exists now; the starter layout for a first visit. */
    private static function widgets(User $user, Workspace $workspace): array
    {
        $stored = Dashboard::where('workspace_id', $workspace->id)->where('user_id', $user->id)->value('widgets');
        if ($stored === null) {
            return DashboardWidgets::defaults();
        }

        return DashboardWidgets::normalize(is_string($stored) ? json_decode($stored, true) : $stored, $user, $workspace);
    }
}
