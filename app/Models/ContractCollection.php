<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * A collection of contracts (v1.56.0): where a contract lives and who sees it. `private` = its creator and the
 * people invited to it; `workspace` = every member. Workspace admins see every collection, so nothing is orphaned
 * when someone leaves. The same rules as DocumentCollection. Callers make sure the user is a member of the
 * workspace (ContractCollectionPolicy does).
 */
class ContractCollection extends Model
{
    use HasFactory;

    public const VISIBILITIES = ['private', 'workspace'];

    public const COLLABORATOR_ROLES = ['viewer', 'editor'];

    protected $fillable = ['uuid', 'workspace_id', 'created_by', 'name', 'description', 'color', 'visibility', 'position'];

    protected function casts(): array
    {
        return ['position' => 'integer'];
    }

    protected static function boot(): void
    {
        parent::boot();

        static::creating(function (ContractCollection $collection) {
            $collection->uuid ??= (string) Str::uuid();
        });
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    /** Anything but a uuid in the URL is no record: 404, not a database error (the column is a native uuid). */
    public function resolveRouteBinding($value, $field = null)
    {
        return is_string($value) && Str::isUuid($value) ? parent::resolveRouteBinding($value, $field) : null;
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function contracts(): HasMany
    {
        return $this->hasMany(Contract::class, 'collection_id');
    }

    /** People invited to a private collection, as viewer or editor. */
    public function collaborators(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'contract_collection_collaborators')
            ->withPivot('role')
            ->withTimestamps();
    }

    /** Collections the user may open (ContractCollectionPolicy::view), within workspaces they belong to. */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        return $query->where(fn ($q) => $q
            ->where('created_by', $user->id)
            ->orWhere('visibility', 'workspace')
            ->orWhereHas('collaborators', fn ($c) => $c->where('users.id', $user->id))
            ->orWhereHas('workspace.users', fn ($u) => $u->where('users.id', $user->id)->where('workspace_user.role', 'admin')));
    }

    /**
     * What the user is here: `manager` (creator or workspace admin: rename, share, delete), `editor` (add and
     * change contracts), `viewer`, or null (may not open it). `$workspaceRole` is their role in the workspace.
     */
    public function accessOf(User $user, ?string $workspaceRole): ?string
    {
        if ($workspaceRole === null) {
            return null;
        }
        if ($workspaceRole === 'admin' || $this->created_by === $user->id) {
            return 'manager';
        }
        $invited = $this->collaborators()->where('users.id', $user->id)->first()?->pivot->role;
        if ($invited === 'editor') {
            return 'editor';
        }
        if ($this->visibility === 'workspace') {
            return $workspaceRole === 'editor' ? 'editor' : 'viewer';
        }

        return $invited === 'viewer' ? 'viewer' : null;
    }
}
