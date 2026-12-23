<?php

namespace App\Policies;

use App\Models\SavedFilter;
use App\Models\User;
use App\Models\Workspace;

/**
 * Saved filters (v1.56.0). Every member of a workspace may keep filters (they only read). A private one is its
 * owner's alone; a shared one is read by every member and changed by its owner or a workspace admin.
 */
class SavedFilterPolicy
{
    public function create(User $user, Workspace $workspace): bool
    {
        return $user->hasWorkspaceAccess($workspace);
    }

    public function view(User $user, SavedFilter $filter): bool
    {
        return $filter->workspace && $user->hasWorkspaceAccess($filter->workspace)
            && ($filter->user_id === $user->id || $filter->visibility === 'workspace');
    }

    public function update(User $user, SavedFilter $filter): bool
    {
        if (! $this->view($user, $filter)) {
            return false;
        }

        return $filter->user_id === $user->id || in_array($user->workspaceRole($filter->workspace), ['owner', 'admin'], true);
    }

    public function delete(User $user, SavedFilter $filter): bool
    {
        return $this->update($user, $filter);
    }
}
