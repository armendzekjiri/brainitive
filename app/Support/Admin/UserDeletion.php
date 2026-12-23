<?php

namespace App\Support\Admin;

use App\Jobs\RevokeAppleToken;
use App\Models\DataExport;
use App\Models\InstanceAdmin;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Boards\WorkflowRules;
use App\Support\Contracts\Contracts;
use App\Support\Documents\Documents;
use App\Support\Entitlements\WorkspaceMembershipChanged;
use App\Support\Tools\ToolSecrets;
use App\Support\Webhooks\WebhookDispatcher;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Deletes a user from the admin console without taking other people's data with them.
 *
 * Most `created_by` foreign keys cascade on delete, so a plain `$user->delete()` also wipes
 * every project, board, item, task list, helpdesk and snippet the user created — including
 * in workspaces they don't own. Before deleting, that content is handed to the owner of
 * the workspace it lives in, and other people's replies to the user's comments are kept as
 * top-level comments. The user's own comments and personal data (memberships, watchers,
 * calendar connections, sticky notes) are removed. A Sign in with Apple authorization is revoked
 * at Apple afterwards (RevokeAppleToken, queued — never blocks the deletion).
 */
class UserDeletion
{
    /** Tables whose author column isn't `created_by`. */
    private const AUTHOR_COLUMNS = ['attachments' => 'user_id'];

    /**
     * Why this user can't be deleted by $actor right now (empty = allowed).
     *
     * @return list<string>
     */
    public static function blockers(User $user, User $actor): array
    {
        $reasons = [];

        if ($user->is($actor)) {
            $reasons[] = 'You can’t delete your own account from the admin console.';
        }

        if ($user->isInstanceAdmin() && InstanceAdmin::count() <= 1) {
            $reasons[] = 'This is the last instance admin.';
        }

        $owned = $user->ownedWorkspaces()->count();
        if ($owned > 0) {
            $reasons[] = "They own {$owned} ".str('workspace')->plural($owned).'. Transfer or delete '.($owned === 1 ? 'it' : 'them').' first.';
        }

        return $reasons;
    }

    /**
     * What deleting the user changes — counts only, never content.
     *
     * @return array{reassigned: int, comments_deleted: int}
     */
    public static function impact(User $user): array
    {
        $reassigned = 0;
        foreach (static::ownedContent($user) as $query) {
            $reassigned += $query->count();
        }

        return [
            'reassigned' => $reassigned,
            'comments_deleted' => DB::table('comments')->where('user_id', $user->id)->count(),
        ];
    }

    public static function delete(User $user): void
    {
        // Workspaces the user leaves (owned ones go with the account): their seat count changes
        $leaves = DB::table('workspace_user')->where('user_id', $user->id)->pluck('workspace_id');
        try {
            $appleToken = $user->apple_refresh_token;
        } catch (DecryptException) {
            $appleToken = null; // encrypted with an older APP_KEY: can't be revoked, mustn't block the deletion
        }

        // workspaces that go with the account (the database deletes their rows): their document files must go too
        $owned = DB::table('workspaces')->where('owner_id', $user->id)->pluck('id');
        // one-time secrets (Tools, v1.56.0): the rows go with the account by cascade, their encrypted files must go too
        $secretFiles = ToolSecrets::filesOf([$user->id]);

        DB::transaction(function () use ($user) {
            // documents (v1.56.0): their collections and inbox go to each workspace's owner, like the content below
            Workspace::whereIn('id', DB::table('workspace_user')->where('user_id', $user->id)->select('workspace_id'))
                ->get()->each(fn (Workspace $workspace) => Documents::handOver($workspace, (int) $user->id));
            // contracts (v1.56.0): the same for their collections and personal contracts
            Workspace::whereIn('id', DB::table('workspace_user')->where('user_id', $user->id)->select('workspace_id'))
                ->get()->each(fn (Workspace $workspace) => Contracts::handOver($workspace, (int) $user->id));

            // filters shared with a workspace (v1.56.0) are other people's too (their dashboards show them): they go
            // to the workspace owner. Private ones are the person's own and go with the account.
            DB::table('saved_filters')->where('user_id', $user->id)->where('visibility', 'workspace')
                ->join('workspaces', 'workspaces.id', '=', 'saved_filters.workspace_id')->where('workspaces.owner_id', '!=', $user->id)
                ->get(['saved_filters.id', 'workspaces.owner_id'])
                ->each(fn ($row) => DB::table('saved_filters')->where('id', $row->id)->update(['user_id' => $row->owner_id]));

            foreach (static::ownedContent($user) as $table => $query) {
                $query->get(['t.id', 'w.owner_id'])
                    ->groupBy('owner_id')
                    ->each(fn ($rows, $ownerId) => DB::table($table)
                        ->whereIn('id', $rows->pluck('id'))
                        ->update([self::AUTHOR_COLUMNS[$table] ?? 'created_by' => $ownerId]));
            }

            // Replies cascade with their parent: keep other people's replies.
            DB::table('comments')
                ->whereIn('parent_id', DB::table('comments')->select('id')->where('user_id', $user->id))
                ->where('user_id', '!=', $user->id)
                ->update(['parent_id' => null]);

            $user->tokens()->each(fn ($token) => $token->revoke());
            // "Download my data" ZIPs: the rows cascade, the files must go too
            DataExport::where('user_id', $user->id)->get()->each->expire();
            $user->delete();
            // rules whose only part was this person stay restricted (locked: nobody may move cards in); others emptied → gone
            WorkflowRules::pruneEmpty();
        });

        Documents::forgetWorkspaces($owned);
        ToolSecrets::forgetFiles($secretFiles);

        Workspace::whereIn('id', $leaves)->get()->each(fn (Workspace $workspace) => WorkspaceMembershipChanged::dispatch($workspace));

        // App Store guideline 5.1.1(v): revoke Sign in with Apple. No token stored (signed in
        // before we kept it, or never with Apple) → nothing to revoke. On a sync queue in a web
        // request it runs after the response (as MobilePushChannel): the deletion never waits for Apple.
        if (is_string($appleToken) && $appleToken !== '') {
            try {
                $job = new RevokeAppleToken($user->id, $appleToken);
                if (WebhookDispatcher::syncQueue() && ! app()->runningInConsole()) {
                    dispatch($job)->afterResponse();
                } else {
                    dispatch($job);
                }
            } catch (Throwable $e) {
                report($e); // a queue hiccup must not turn a completed deletion into an error page
            }
        }
    }

    /**
     * Rows the user created whose `created_by` (or `user_id`) cascade-deletes with them,
     * each joined to its workspace as `w` and aliased `t`.
     *
     * @return array<string, Builder>
     */
    private static function ownedContent(User $user): array
    {
        $created = fn (string $table) => DB::table("{$table} as t")->where('t.created_by', $user->id);

        return [
            'projects' => $created('projects')
                ->join('workspaces as w', 'w.id', '=', 't.workspace_id'),
            'boards' => $created('boards')
                ->join('projects as p', 'p.id', '=', 't.project_id')
                ->join('workspaces as w', 'w.id', '=', 'p.workspace_id'),
            'items' => $created('items')
                ->join('boards as b', 'b.id', '=', 't.board_id')
                ->join('projects as p', 'p.id', '=', 'b.project_id')
                ->join('workspaces as w', 'w.id', '=', 'p.workspace_id'),
            'task_lists' => $created('task_lists')
                ->join('projects as p', 'p.id', '=', 't.project_id')
                ->join('workspaces as w', 'w.id', '=', 'p.workspace_id'),
            'task_list_items' => $created('task_list_items')
                ->join('task_lists as tl', 'tl.id', '=', 't.task_list_id')
                ->join('projects as p', 'p.id', '=', 'tl.project_id')
                ->join('workspaces as w', 'w.id', '=', 'p.workspace_id'),
            'helpdesks' => $created('helpdesks')
                ->join('projects as p', 'p.id', '=', 't.project_id')
                ->join('workspaces as w', 'w.id', '=', 'p.workspace_id'),
            'snippet_collections' => $created('snippet_collections')
                ->join('workspaces as w', 'w.id', '=', 't.workspace_id'),
            'snippets' => $created('snippets')
                ->join('snippet_collections as sc', 'sc.id', '=', 't.collection_id')
                ->join('workspaces as w', 'w.id', '=', 'sc.workspace_id'),
            'attachments' => DB::table('attachments as t')->where('t.user_id', $user->id)
                ->join('items as i', 'i.id', '=', 't.item_id')
                ->join('boards as b', 'b.id', '=', 'i.board_id')
                ->join('projects as p', 'p.id', '=', 'b.project_id')
                ->join('workspaces as w', 'w.id', '=', 'p.workspace_id'),
        ];
    }
}
