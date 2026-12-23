<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One person's dashboard in one workspace (v1.56.0): an ordered list of widgets
 * (`[{id, type, size, settings}]`), read and written through App\Support\Dashboard\DashboardWidgets.
 */
class Dashboard extends Model
{
    protected $fillable = ['workspace_id', 'user_id', 'widgets'];

    protected function casts(): array
    {
        return ['widgets' => 'array'];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
