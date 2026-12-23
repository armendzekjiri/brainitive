<?php

namespace App\Policies;

use App\Models\Contract;
use App\Models\User;

/**
 * Contracts (v1.56.0): a contract follows its collection; without one it is personal, and only its creator can
 * open it. Adding one is ContractCollectionPolicy::create (personal) / contribute (into a collection).
 */
class ContractPolicy
{
    public function view(User $user, Contract $contract): bool
    {
        return self::access($user, $contract) !== null;
    }

    public function update(User $user, Contract $contract): bool
    {
        return in_array(self::access($user, $contract), ['manager', 'editor'], true);
    }

    public function delete(User $user, Contract $contract): bool
    {
        return in_array(self::access($user, $contract), ['manager', 'editor'], true);
    }

    private static function access(User $user, Contract $contract): ?string
    {
        if ($contract->collection) {
            return ContractCollectionPolicy::access($user, $contract->collection);
        }
        $workspace = $contract->workspace;

        return $workspace && $user->hasWorkspaceAccess($workspace) && $contract->created_by === $user->id ? 'manager' : null;
    }
}
