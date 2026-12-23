<?php

namespace App\Http\Controllers;

use App\Models\ContractCollection;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Contracts\Contracts;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Collections of contracts (v1.56.0), and the people invited to a private one. */
class ContractCollectionController extends Controller
{
    public function store(Request $request, Workspace $workspace): RedirectResponse
    {
        $this->authorize('view', $workspace);
        $this->authorize('create', [ContractCollection::class, $workspace]);

        $collection = ContractCollection::create([
            ...$request->validate(ContractController::collectionRules()),
            'workspace_id' => $workspace->id,
            'created_by' => $request->user()->id,
            'position' => (int) $workspace->contractCollections()->max('position') + 1,
        ]);

        return redirect()->route('contracts.index', [$workspace->slug, 'in' => $collection->uuid])->with('success', 'Collection created');
    }

    public function update(Request $request, Workspace $workspace, ContractCollection $collection): RedirectResponse
    {
        $this->mine($request, $workspace, $collection);
        $this->authorize('update', $collection);

        $collection->update($request->validate(ContractController::collectionRules()));

        return back()->with('success', 'Collection saved');
    }

    /** Deletes the collection with its contracts; the page asks first and names how many. */
    public function destroy(Request $request, Workspace $workspace, ContractCollection $collection): RedirectResponse
    {
        $this->mine($request, $workspace, $collection);
        $this->authorize('delete', $collection);

        Contracts::deleteCollection($collection);

        return redirect()->route('contracts.index', $workspace->slug)->with('success', 'Collection deleted');
    }

    public function invite(Request $request, Workspace $workspace, ContractCollection $collection): RedirectResponse
    {
        $this->mine($request, $workspace, $collection);
        $this->authorize('update', $collection);

        $data = $request->validate([
            // only members of this workspace can be invited
            'user_id' => ['required', 'integer', Rule::exists('workspace_user', 'user_id')->where('workspace_id', $workspace->id)],
            'role' => ['required', Rule::in(ContractCollection::COLLABORATOR_ROLES)],
        ]);
        if ((int) $data['user_id'] !== (int) $collection->created_by) {
            $collection->collaborators()->syncWithoutDetaching([$data['user_id'] => ['role' => $data['role']]]);
        }

        return back();
    }

    public function updatePerson(Request $request, Workspace $workspace, ContractCollection $collection, User $user): RedirectResponse
    {
        $this->mine($request, $workspace, $collection);
        $this->authorize('update', $collection);

        $data = $request->validate(['role' => ['required', Rule::in(ContractCollection::COLLABORATOR_ROLES)]]);
        abort_unless($collection->collaborators()->where('users.id', $user->id)->exists(), 404);
        $collection->collaborators()->updateExistingPivot($user->id, ['role' => $data['role']]);

        return back();
    }

    public function removePerson(Request $request, Workspace $workspace, ContractCollection $collection, User $user): RedirectResponse
    {
        $this->mine($request, $workspace, $collection);
        $this->authorize('update', $collection);

        $collection->collaborators()->detach($user->id);

        return back();
    }

    /** 404 for a collection of another workspace or one the user may not open. */
    private function mine(Request $request, Workspace $workspace, ContractCollection $collection): void
    {
        $this->authorize('view', $workspace);
        abort_unless($collection->workspace_id === $workspace->id && $request->user()->can('view', $collection), 404);
    }
}
