<?php

namespace App\Http\Controllers;

use App\Models\Contract;
use App\Models\ContractCollection;
use App\Models\Document;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Contracts\Contracts;
use App\Support\Contracts\ContractTerms;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Contracts & warranties (v1.56.0): what runs in a workspace — contracts and subscriptions (when they renew or
 * end, by when they must be cancelled, what they cost) and warranties (until when they hold). One page: the
 * overview, the places (personal, collections) and the kind filter, the list; an entry is added and edited in a
 * dialog. `show` is the same page with that entry open (links from reminders and search).
 */
class ContractController extends Controller
{
    /** How many entries the "next to act on" tile lists. */
    private const UPCOMING_SHOWN = 5;

    /** How many documents the "scanned contract" picker offers (the newest the user may open). */
    private const DOCUMENT_CHOICES = 200;

    public function index(Request $request, Workspace $workspace): Response
    {
        $this->authorize('view', $workspace);

        return $this->page($request, $workspace);
    }

    public function show(Request $request, Workspace $workspace, Contract $contract): Response
    {
        $this->visible($request, $workspace, $contract);

        return $this->page($request, $workspace, $contract);
    }

    private function page(Request $request, Workspace $workspace, ?Contract $opened = null): Response
    {
        $user = $request->user();
        $today = ContractTerms::todayFor($user);

        $collections = $workspace->contractCollections()->visibleTo($user)->with('creator:id,name')->get();
        $access = Contracts::accessMap($workspace, $user, $collections);

        // strings only: `?q[]=x` is no search
        $text = fn (string $key) => is_string($value = $request->query($key)) ? trim($value) : '';
        // an opened contract is shown in its own place
        $in = $opened ? ($opened->collection_id ? (string) $collections->firstWhere('id', $opened->collection_id)?->uuid : 'personal') : $text('in');
        $active = null;
        if ($in !== '' && $in !== 'personal') {
            $active = $collections->firstWhere('uuid', strtolower($in));
            abort_if($active === null, 404);
        }
        $kind = $opened ? '' : $text('kind');
        $filters = [
            'in' => $in,
            'kind' => in_array($kind, Contract::KINDS, true) ? $kind : '',
            'q' => $opened ? '' : mb_substr($text('q'), 0, 200),
        ];

        $listed = Contracts::listed($workspace, $user, $filters, $active)->latest('id')->limit(Contracts::LIST_LIMIT + 1)->get();
        $truncated = $listed->count() > Contracts::LIST_LIMIT;
        if ($truncated) {
            // more than the list shows: keep the most urgent ones (the order of the list), not the newest
            $slim = Contracts::listed($workspace, $user, $filters, $active)->get([...Contracts::COST_COLUMNS, 'notice_days', 'name']);
            $listed = Contract::query()->whereIn('id', Contracts::mostUrgent($slim, $today, Contracts::LIST_LIMIT))->get();
        }

        // the overview is about the open place (all, personal, a collection), whatever the list is filtered by
        $place = Contracts::listed($workspace, $user, ['in' => $in], $active)->get([...Contracts::COST_COLUMNS, 'notice_days']);
        $upcomingIds = $place->filter(fn (Contract $c) => ContractTerms::of($c, $today)->needsAttention(Contracts::ATTENTION_DAYS))->pluck('id');
        // what stops running soon: warranties, and contracts that do not renew themselves
        $ending = $place->filter(fn (Contract $c) => ContractTerms::of($c, $today)->endsWithin(Contracts::ATTENTION_DAYS))->countBy('kind');
        $upcoming = collect(Contracts::present(Contract::query()->whereIn('id', $upcomingIds)->get(), $user, $workspace, $today))
            ->sortBy([['act_by', 'asc'], ['name', 'asc']])->values();

        $visible = fn () => Contract::query()->where('workspace_id', $workspace->id)->visibleTo($user);
        $counts = $visible()->whereNotNull('collection_id')->selectRaw('collection_id, count(*) as n')->groupBy('collection_id')->pluck('n', 'collection_id');
        $personal = Contract::query()->where('workspace_id', $workspace->id)->whereNull('collection_id')->where('created_by', $user->id)->count();

        $canCreate = $user->can('create', [ContractCollection::class, $workspace]);
        $manages = $active !== null && ($access[$active->id] ?? null) === 'manager';

        return Inertia::render('Contracts/Index', [
            'workspace' => $workspace->only(['id', 'name', 'slug']),
            'filters' => $filters,
            'today' => $today,
            'contracts' => Contracts::present($listed->take(Contracts::LIST_LIMIT), $user, $workspace, $today),
            'truncated' => $truncated,
            'opened' => $opened ? Contracts::present($opened->newCollection([$opened]), $user, $workspace, $today)[0] : null,
            'collections' => $collections->map(fn (ContractCollection $c) => self::presentCollection($c, $access[$c->id] ?? 'viewer', (int) ($counts[$c->id] ?? 0)))->values(),
            'currencies' => Contracts::currencies(),
            'counts' => [
                'personal' => $personal,
                'all' => $personal + (int) $counts->sum(),
                // of the open place: what the kind filter would show
                'kinds' => ['contract' => $place->where('kind', Contract::CONTRACT)->count(), 'warranty' => $place->where('kind', Contract::WARRANTY)->count()],
            ],
            'summary' => [
                ...Arr::only(Contracts::summarize($place, $today), ['running', 'warranties', 'totals']),
                'ending' => ['contracts' => (int) ($ending[Contract::CONTRACT] ?? 0), 'warranties' => (int) ($ending[Contract::WARRANTY] ?? 0)],
                'upcoming' => $upcoming->take(self::UPCOMING_SHOWN)->values(),
                'upcoming_count' => $upcoming->count(),
                'days' => Contracts::ATTENTION_DAYS,
            ],
            // who is invited, and who could be: only for the people who manage the open collection
            'people' => $manages ? $active->collaborators()->orderBy('name')->get(['users.id', 'users.name', 'users.email'])
                ->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name, 'email' => $u->email, 'role' => $u->pivot->role])->values() : null,
            'members' => $manages ? $workspace->users()->orderBy('name')->get(['users.id', 'users.name', 'users.email'])
                ->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name, 'email' => $u->email])->values() : null,
            'can' => [
                'create' => $canCreate,
                // into the open collection, or else a personal one
                'add' => $active !== null ? in_array($access[$active->id] ?? null, ['manager', 'editor'], true) : $canCreate,
            ],
            // the currency of the contract this person added last: most people have one
            'defaultCurrency' => Contract::query()->where('workspace_id', $workspace->id)->where('created_by', $user->id)->latest('id')->value('currency') ?? 'EUR',
            'reminderDefaults' => Contracts::REMINDER_DEFAULTS,
            // for the "scanned contract" / "receipt" picker, asked for when the dialog opens: documents the user may open
            'documentChoices' => Inertia::optional(fn () => Document::query()->where('workspace_id', $workspace->id)->visibleTo($user)
                ->latest('id')->limit(self::DOCUMENT_CHOICES)->get(['uuid', 'title'])
                ->map(fn (Document $d) => ['uuid' => $d->uuid, 'title' => $d->title])->values()),
        ]);
    }

    public function store(Request $request, Workspace $workspace): RedirectResponse
    {
        $this->authorize('view', $workspace);
        // where it goes decides who may add it: before anything else is looked at
        $collection = $this->target($request, $workspace, $request->validate(['collection' => ['nullable', 'uuid']])['collection'] ?? null);

        $data = Contracts::validated($request);
        $document = isset($data['document']) ? Contracts::linkable($workspace, $request->user(), $data['document']) : null;

        $contract = Contract::create([
            ...Arr::except($data, ['collection', 'document']),
            'workspace_id' => $workspace->id,
            'collection_id' => $collection?->id,
            'created_by' => $request->user()->id,
            'document_id' => $document?->id,
        ]);

        return back()->with('success', '“'.$contract->name.'” added');
    }

    public function update(Request $request, Workspace $workspace, Contract $contract): RedirectResponse
    {
        $this->visible($request, $workspace, $contract);
        $this->authorize('update', $contract);

        $data = Contracts::validated($request, $contract);
        $changes = Arr::except($data, ['collection', 'document']);
        if (array_key_exists('collection', $data)) {
            if ($data['collection'] === null) {
                // personal means "only its creator": nobody else can make it that — and only someone who may add
                // entries of their own (a viewer invited to one collection as editor may not)
                abort_unless($contract->created_by === $request->user()->id, 403);
                if ($contract->collection_id !== null) {
                    $this->authorize('create', [ContractCollection::class, $workspace]);
                }
                $changes['collection_id'] = null;
            } else {
                $changes['collection_id'] = $this->target($request, $workspace, $data['collection'])->id;
            }
        }
        if (array_key_exists('document', $data)) {
            $changes['document_id'] = $data['document'] === null ? null : Contracts::linkable($workspace, $request->user(), $data['document'])->id;
        }
        if ($changes !== []) {
            $contract->fill($changes);
            // another series (its lead, its rhythm, the notice period it counts from): what was sent of the old one
            // says nothing about this one. A changed end date is a new term anyway.
            if ($contract->isDirty(['notice_days', 'reminder_amount', 'reminder_unit', 'reminder_repeat_days', 'reminder_times'])) {
                $contract->forceFill(['last_reminder_for' => null, 'last_reminder_number' => null]);
            }
            $contract->save();
        }

        return back()->with('success', $contract->isWarranty() ? 'Warranty saved' : 'Contract saved');
    }

    /** "Stop reminding me": no more reminders for the term that runs today. The next term reminds again. */
    public function stopReminders(Request $request, Workspace $workspace, Contract $contract): RedirectResponse
    {
        $this->visible($request, $workspace, $contract);
        $this->authorize('stopReminders', $contract);

        $end = ContractTerms::of($contract, ContractTerms::todayFor($request->user()))->endDate();
        if ($end === null) {
            return back()->withErrors(['reminders' => 'Without an end date there are no reminders to stop.']);
        }
        $contract->update(['reminders_stopped_for' => $end->toDateString()]);

        return back()->with('success', 'Reminders stopped for this term');
    }

    public function resumeReminders(Request $request, Workspace $workspace, Contract $contract): RedirectResponse
    {
        $this->visible($request, $workspace, $contract);
        $this->authorize('stopReminders', $contract);

        $contract->update(['reminders_stopped_for' => null]);

        return back()->with('success', 'Reminders are on again');
    }

    public function destroy(Request $request, Workspace $workspace, Contract $contract): RedirectResponse
    {
        $this->visible($request, $workspace, $contract);
        $this->authorize('delete', $contract);

        $in = $contract->collection?->uuid ?? 'personal';
        $contract->delete();

        return redirect()->route('contracts.index', [$workspace->slug, 'in' => $in])->with('success', $contract->isWarranty() ? 'Warranty deleted' : 'Contract deleted');
    }

    /** 404 for a contract of another workspace or one the user may not open (its existence stays unknown). */
    private function visible(Request $request, Workspace $workspace, Contract $contract): void
    {
        $this->authorize('view', $workspace);
        abort_unless($contract->workspace_id === $workspace->id && $request->user()->can('view', $contract), 404);
    }

    /** Where a contract goes: the named collection (the user must be able to add to it), or it is personal. */
    private function target(Request $request, Workspace $workspace, ?string $uuid): ?ContractCollection
    {
        if ($uuid === null) {
            $this->authorize('create', [ContractCollection::class, $workspace]);

            return null;
        }
        $collection = ContractCollection::where('workspace_id', $workspace->id)->where('uuid', $uuid)->first();
        abort_unless($collection && $request->user()->can('view', $collection), 404);
        $this->authorize('contribute', $collection);

        return $collection;
    }

    public static function presentCollection(ContractCollection $collection, string $access, int $count): array
    {
        return [
            'uuid' => $collection->uuid,
            'name' => $collection->name,
            'description' => $collection->description,
            'color' => $collection->color,
            'visibility' => $collection->visibility,
            'contracts_count' => $count,
            'access' => $access,
            'creator' => $collection->creator ? ['id' => $collection->creator->id, 'name' => $collection->creator->name] : null,
        ];
    }

    /** Validation of a collection's own fields (create and update). */
    public static function collectionRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:1000'],
            'color' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'visibility' => ['required', Rule::in(ContractCollection::VISIBILITIES)],
        ];
    }
}
