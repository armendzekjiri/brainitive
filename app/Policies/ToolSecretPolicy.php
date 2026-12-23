<?php

namespace App\Policies;

use App\Models\ToolSecret;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * Secret links (Tools, v1.56.0) belong to the person who created them and to nobody else: no workspace role,
 * no admin. Others get a 404, so a link's existence doesn't leak. (Opening a link is not a policy matter: the
 * public /s/{id} routes check the link itself — App\Support\Tools\ToolSecrets.)
 */
class ToolSecretPolicy
{
    public function view(User $user, ToolSecret $secret): Response
    {
        return $this->owner($user, $secret);
    }

    public function delete(User $user, ToolSecret $secret): Response
    {
        return $this->owner($user, $secret);
    }

    private function owner(User $user, ToolSecret $secret): Response
    {
        return (int) $secret->user_id === (int) $user->id ? Response::allow() : Response::denyAsNotFound();
    }
}
