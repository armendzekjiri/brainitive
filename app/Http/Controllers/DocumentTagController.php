<?php

namespace App\Http\Controllers;

use App\Models\DocumentCollection;
use App\Models\DocumentTag;
use App\Models\Workspace;
use App\Support\Search\SearchIndexer;
use App\Support\Search\SearchTypes;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Tags of the paperless archive (v1.56.0). A tag is created by putting it on a document
 * (Documents::syncTags); renaming and deleting are for workspace admins and editors, as the tag is everyone's.
 */
class DocumentTagController extends Controller
{
    public function update(Request $request, Workspace $workspace, DocumentTag $tag): RedirectResponse
    {
        $this->mine($workspace, $tag);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:60'],
            'color' => ['required', 'regex:/^#[0-9a-fA-F]{6}$/'],
        ]);
        $slug = DocumentTag::slugOf($data['name']);
        if (DocumentTag::where('workspace_id', $workspace->id)->where('slug', $slug)->whereKeyNot($tag->id)->exists()) {
            throw ValidationException::withMessages(['name' => 'There is already a tag with this name.']);
        }

        $tag->update([...$data, 'slug' => $slug]);
        self::reindex($tag);

        return back();
    }

    public function destroy(Request $request, Workspace $workspace, DocumentTag $tag): RedirectResponse
    {
        $this->mine($workspace, $tag);

        $ids = $tag->documents()->pluck('documents.id')->all();
        $tag->delete();
        app(SearchIndexer::class)->touch(SearchTypes::DOCUMENT, $ids);

        return back()->with('success', 'Tag deleted');
    }

    private function mine(Workspace $workspace, DocumentTag $tag): void
    {
        $this->authorize('view', $workspace);
        abort_unless($tag->workspace_id === $workspace->id, 404);
        $this->authorize('create', [DocumentCollection::class, $workspace]);
    }

    /** The tag's name is part of what search finds for its documents. */
    private static function reindex(DocumentTag $tag): void
    {
        app(SearchIndexer::class)->touch(SearchTypes::DOCUMENT, $tag->documents()->pluck('documents.id')->all());
    }
}
