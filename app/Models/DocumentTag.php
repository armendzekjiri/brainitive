<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Str;

/** A tag for documents (v1.56.0): workspace-wide, many per document, across collections. */
class DocumentTag extends Model
{
    /** Offered in the tag picker; a new tag takes the next one. */
    public const COLORS = ['#0E83DC', '#4F9A2E', '#D97706', '#DB2777', '#7C3AED', '#0891B2', '#DC2626', '#64748B'];

    protected $fillable = ['workspace_id', 'name', 'slug', 'color'];

    protected static function boot(): void
    {
        parent::boot();

        static::creating(function (DocumentTag $tag) {
            $tag->slug ??= self::slugOf((string) $tag->name);
        });
    }

    /** Tags are the same when their slugs are: "Tax 2026" = "tax-2026". */
    public static function slugOf(string $name): string
    {
        $name = trim($name);
        $slug = Str::slug($name);
        // Plain names ("Tax 2026") are their slug. A name the slug does not tell apart — no Latin letters at all
        // (請求書, emoji), or symbols that matter ("C++", "C#" would both be "c") — gets a stable suffix from the
        // name itself: never a random one, or every save would create the "same" tag again.
        if ($slug === '' || ! preg_match('/^[\p{L}\p{N}\s_-]+$/u', $name)) {
            $slug = trim(Str::limit($slug, 60, '').'-'.substr(hash('sha256', mb_strtolower($name)), 0, 12), '-');
        }

        return Str::limit($slug, 80, '');
    }

    /** `/document-tags/abc` is no tag: 404, not a database error. */
    public function resolveRouteBinding($value, $field = null)
    {
        return is_string($value) && ctype_digit($value) && strlen($value) < 18 ? parent::resolveRouteBinding($value, $field) : null;
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function documents(): BelongsToMany
    {
        return $this->belongsToMany(Document::class, 'document_document_tag');
    }
}
