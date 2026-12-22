<?php

namespace App\Policies;

use App\Models\Document;
use App\Models\User;

/**
 * Documents of the paperless archive (v1.56.0): a document follows its collection; without one it is in its
 * uploader's inbox, which only they can open. Uploading is DocumentCollectionPolicy::create / contribute.
 */
class DocumentPolicy
{
    public function view(User $user, Document $document): bool
    {
        return self::access($user, $document) !== null;
    }

    public function update(User $user, Document $document): bool
    {
        return in_array(self::access($user, $document), ['manager', 'editor'], true);
    }

    public function delete(User $user, Document $document): bool
    {
        return in_array(self::access($user, $document), ['manager', 'editor'], true);
    }

    private static function access(User $user, Document $document): ?string
    {
        if ($document->collection) {
            return DocumentCollectionPolicy::access($user, $document->collection);
        }
        $workspace = $document->workspace;

        return $workspace && $user->hasWorkspaceAccess($workspace) && $document->created_by === $user->id ? 'manager' : null;
    }
}
