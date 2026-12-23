<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * A contract or subscription (v1.56.0): who the provider is, what it costs and how often, the dates of the
 * current term, the notice period and a reminder. It lives in a collection, or — `collection_id` null — it is
 * personal: only its creator sees it.
 *
 * `end_date` is the day the current term ends (it expires or renews then). What follows from the stored fields —
 * status, the last day to cancel, cost per month / year — is computed by App\Support\Contracts\ContractTerms,
 * never here and never in a page.
 */
class Contract extends Model
{
    use HasFactory;

    /** Months between two payments; no cycle = paid once. */
    public const CYCLES = [1, 3, 6, 12, 24];

    protected $fillable = [
        'uuid', 'workspace_id', 'collection_id', 'created_by', 'name', 'provider', 'category', 'reference', 'amount', 'currency',
        'cycle_months', 'start_date', 'end_date', 'auto_renews', 'notice_days', 'reminder_days', 'cancelled_at', 'url',
        'payment_method', 'notes', 'document_id',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'cycle_months' => 'integer',
            'start_date' => 'date:Y-m-d',
            'end_date' => 'date:Y-m-d',
            'cancelled_at' => 'date:Y-m-d',
            'auto_renews' => 'boolean',
            'notice_days' => 'integer',
            'reminder_days' => 'integer',
        ];
    }

    protected static function boot(): void
    {
        parent::boot();

        static::creating(function (Contract $contract) {
            $contract->uuid ??= (string) Str::uuid();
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

    public function collection(): BelongsTo
    {
        return $this->belongsTo(ContractCollection::class, 'collection_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** The scanned contract in Documents. Show it only to people who may open that document. */
    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class);
    }

    /** Contracts the user may open (ContractPolicy::view): in a collection they see, or their own personal ones. */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        return $query->where(fn ($q) => $q
            ->where(fn ($personal) => $personal->whereNull('collection_id')->where('created_by', $user->id))
            // only collections of the user's own workspaces: without this the subquery reads every collection
            // of the whole installation on each call
            ->orWhereIn('collection_id', ContractCollection::query()
                ->whereIn('workspace_id', DB::table('workspace_user')->where('user_id', $user->id)->select('workspace_id'))
                ->visibleTo($user)
                ->select('id')));
    }
}
