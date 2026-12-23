<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * A named filter query (v1.56.0): text in the filter language (App\Support\Filters), kept by one person,
 * private or shared with the workspace. Sharing shares the *question*, never the answer: whoever opens it
 * gets the issues they themselves may see.
 */
class SavedFilter extends Model
{
    public const VISIBILITIES = ['private', 'workspace'];

    protected $fillable = ['uuid', 'workspace_id', 'user_id', 'name', 'query', 'visibility'];

    protected static function boot(): void
    {
        parent::boot();

        static::creating(function (SavedFilter $filter) {
            $filter->uuid ??= (string) Str::uuid();
        });
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    /** Anything but a uuid in the URL is no record: 404, not a database error. */
    public function resolveRouteBinding($value, $field = null)
    {
        return is_string($value) && Str::isUuid($value) ? parent::resolveRouteBinding($value, $field) : null;
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** Filters of the workspace the user may open: their own and the shared ones. */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        return $query->where(fn (Builder $q) => $q->where('user_id', $user->id)->orWhere('visibility', 'workspace'));
    }
}
