<?php

namespace App\Policies;

use App\Models\DocumentCollection;
use App\Models\User;
use App\Models\Workspace;

/**
 * Collections of the paperless archive (v1.56.0). Only members of the workspace; inside it
 * DocumentCollection::accessOf() decides: manager (creator, workspace admin), editor, viewer.
 */
class DocumentCollectionPolicy
{
    public const ADMIN_ROLES = ['owner', 'admin'];

    /** New collections, and uploads into one's own inbox. */
    public function create(User $user, Workspace $workspace): bool
    {
        return $user->hasWorkspaceAccess($workspace)
            && in_array($user->workspaceRole($workspace), [...self::ADMIN_ROLES, 'editor'], true);
    }

    public function view(User $user, DocumentCollection $collection): bool
    {
        return self::access($user, $collection) !== null;
    }

    /** Add documents to it and change the ones in it. */
    public function contribute(User $user, DocumentCollection $collection): bool
    {
        return in_array(self::access($user, $collection), ['manager', 'editor'], true);
    }

    /** Rename it, change who sees it, invite people. */
    public function update(User $user, DocumentCollection $collection): bool
    {
        return self::access($user, $collection) === 'manager';
    }

    public function delete(User $user, DocumentCollection $collection): bool
    {
        return self::access($user, $collection) === 'manager';
    }

    public static function access(User $user, DocumentCollection $collection): ?string
    {
        $workspace = $collection->workspace;
        if (! $workspace || ! $user->hasWorkspaceAccess($workspace)) {
            return null;
        }
        $role = $user->workspaceRole($workspace);

        return $collection->accessOf($user, in_array($role, self::ADMIN_ROLES, true) ? 'admin' : $role);
    }
}
