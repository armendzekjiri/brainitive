<?php

namespace App\Models;

use App\Support\Contracts\Contracts;
use App\Support\Documents\Documents;
use App\Support\Entitlements\LimitGate;
use App\Support\Entitlements\LimitReached;
use App\Support\Entitlements\WorkspaceMembershipChanged;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class Workspace extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'uuid',
        'name',
        'slug',
        'description',
        'owner_id',
        'logo',
        'header_image',
        'website',
        'industry',
        'company_size',
        'timezone',
        'language',
        'currency',
        'is_public',
        'social_links',
        'branding',
        'settings',
    ];

    /** AI endpoint / encrypted key live in settings: read them server-side, never send them to clients. */
    protected $hidden = ['settings'];

    protected function casts(): array
    {
        return [
            'settings' => 'array',
            'social_links' => 'array',
            'branding' => 'array',
            'is_public' => 'boolean',
        ];
    }

    protected $appends = ['logo_display', 'header_image_display'];

    /** Full URL for workspace logo (for frontend). */
    public function getLogoDisplayAttribute(): ?string
    {
        $path = $this->attributes['logo'] ?? null;

        return $path ? asset('storage/'.$path) : null;
    }

    /** Full URL for workspace header/cover image (for frontend). */
    public function getHeaderImageDisplayAttribute(): ?string
    {
        $path = $this->attributes['header_image'] ?? null;

        return $path ? asset('storage/'.$path) : null;
    }

    /**
     * Boot the model.
     */
    protected static function boot(): void
    {
        parent::boot();

        static::creating(function (Workspace $workspace) {
            if (empty($workspace->slug)) {
                $baseSlug = Str::slug($workspace->name) ?: 'workspace';
                $slug = $baseSlug;
                $counter = 2;

                // Ensure slug is globally unique so route model binding remains unambiguous
                while (static::withTrashed()->where('slug', $slug)->exists()) {
                    $slug = $baseSlug.'-'.$counter;
                    $counter++;
                }

                $workspace->slug = $slug;
            }
            if (empty($workspace->uuid)) {
                $workspace->uuid = (string) Str::uuid();
            }
        });
    }

    /**
     * Get the owner of this workspace.
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    /**
     * Get all users in this workspace.
     */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'workspace_user')
            ->withPivot(['role', 'invited_at', 'accepted_at', 'invited_by'])
            ->withTimestamps();
    }

    /**
     * Get users with a specific role.
     */
    public function usersWithRole(string $role): BelongsToMany
    {
        return $this->users()->wherePivot('role', $role);
    }

    /**
     * Get admins of this workspace.
     */
    public function admins(): BelongsToMany
    {
        return $this->usersWithRole('admin');
    }

    /**
     * Get editors of this workspace.
     */
    public function editors(): BelongsToMany
    {
        return $this->usersWithRole('editor');
    }

    /**
     * Get viewers of this workspace.
     */
    public function viewers(): BelongsToMany
    {
        return $this->usersWithRole('viewer');
    }

    /**
     * Get all projects in this workspace.
     */
    public function projects(): HasMany
    {
        return $this->hasMany(Project::class);
    }

    // client billing (v1.38.0)
    public function clients(): HasMany
    {
        return $this->hasMany(Client::class);
    }

    public function billingActivities(): HasMany
    {
        return $this->hasMany(BillingActivity::class);
    }

    public function timeEntries(): HasMany
    {
        return $this->hasMany(TimeEntry::class);
    }

    public function billingReports(): HasMany
    {
        return $this->hasMany(BillingReport::class);
    }

    /**
     * Get all bookmarks in this workspace.
     */
    public function bookmarks(): HasMany
    {
        return $this->hasMany(Bookmark::class)->orderBy('position');
    }

    /** Documents (v1.56.0): the paperless archive's collections, documents and tags. */
    public function documentCollections(): HasMany
    {
        return $this->hasMany(DocumentCollection::class)->orderBy('position')->orderBy('name');
    }

    public function documents(): HasMany
    {
        return $this->hasMany(Document::class);
    }

    public function documentTags(): HasMany
    {
        return $this->hasMany(DocumentTag::class)->orderBy('name');
    }

    /** Contracts (v1.56.0): contracts and subscriptions, and the collections they are sorted into. */
    public function contractCollections(): HasMany
    {
        return $this->hasMany(ContractCollection::class)->orderBy('position')->orderBy('name');
    }

    public function contracts(): HasMany
    {
        return $this->hasMany(Contract::class);
    }

    /**
     * Get all snippet collections in this workspace.
     */
    public function snippetCollections(): HasMany
    {
        return $this->hasMany(SnippetCollection::class)->orderBy('position');
    }

    /** Nightly measured usage for the Cloud plan limits (usage:measure, v1.46.0). */
    public function usage(): HasOne
    {
        return $this->hasOne(WorkspaceUsage::class);
    }

    /**
     * Get pending invitations for this workspace.
     */
    public function invitations(): HasMany
    {
        return $this->hasMany(WorkspaceInvitation::class);
    }

    /**
     * Add a user to this workspace with a role. Callers that add someone else check the member
     * limit first (LimitGate::ensureCanAddMembers); the seat count follows the event.
     */
    public function addUser(User $user, string $role = 'viewer', ?User $invitedBy = null): void
    {
        $this->users()->attach($user->id, [
            'role' => $role,
            'invited_at' => now(),
            'accepted_at' => now(),
            'invited_by' => $invitedBy?->id,
        ]);
        WorkspaceMembershipChanged::dispatch($this);
    }

    /**
     * Update a user's role in this workspace.
     */
    public function updateUserRole(User $user, string $role): void
    {
        $this->users()->updateExistingPivot($user->id, ['role' => $role]);
    }

    /**
     * Remove a user from this workspace, and from its projects in the same transaction (Codex review, finding 6):
     * a project membership must never outlive the workspace membership.
     */
    public function removeUser(User $user): void
    {
        DB::transaction(function () use ($user) {
            DB::table('project_user')
                ->where('user_id', $user->id)
                ->whereIn('project_id', Project::withTrashed()->where('workspace_id', $this->id)->select('id'))
                ->delete();
            $this->users()->detach($user->id);
            // documents (v1.56.0): what only they could open goes to the workspace owner
            Documents::handOver($this, (int) $user->id);
            // contracts (v1.56.0): the same for their collections and personal contracts
            Contracts::handOver($this, (int) $user->id);
        });
        WorkspaceMembershipChanged::dispatch($this);
    }

    /**
     * A new workspace owned by the user, who becomes its admin (web form, App API first run).
     * Cloud plans: it starts free, and one person may own only so many free ones.
     *
     * @throws LimitReached
     */
    public static function createOwnedBy(User $owner, string $name, ?string $description = null): self
    {
        app(LimitGate::class)->ensureCanCreateWorkspace($owner);

        $workspace = self::create([
            'name' => $name,
            'description' => $description,
            'owner_id' => $owner->id,
        ]);
        $workspace->addUser($owner, 'admin');

        return $workspace;
    }

    /**
     * Check if a user is in this workspace.
     */
    public function hasUser(User $user): bool
    {
        return $this->users()->where('user_id', $user->id)->exists();
    }

    /**
     * Get the route key for the model.
     */
    public function getRouteKeyName(): string
    {
        return 'slug';
    }
}
