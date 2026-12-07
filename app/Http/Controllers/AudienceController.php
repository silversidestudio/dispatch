<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Campaign;
use App\Models\Contact;
use App\Http\Controllers\DataExportController;
use App\Models\EligibilityRecord;
use App\Models\MailingList;
use App\Models\Organisation;
use App\Models\Segment;
use App\Services\AudienceService;
use App\Services\CsvExportService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Inertia\Inertia;

class AudienceController extends Controller
{
    public function index(Request $request, Organisation $organisation)
    {
        Gate::authorize('view', $organisation);

        $view = $request->validate(['view' => 'nullable|in:active,test,archived,trash'])['view'] ?? 'active';
        $lists = MailingList::query()->where('organisation_id', $organisation->id);
        if ($view === 'trash') {
            $lists->onlyTrashed();
        } else {
            $lists->whereNull('deleted_at');
            if ($view === 'archived') {
                $lists->whereNotNull('archived_at');
            } else {
                $lists->whereNull('archived_at')->where('is_test', $view === 'test');
            }
        }

        $campaignListIds = Campaign::withTrashed()
            ->where('organisation_id', $organisation->id)
            ->where('audience_type', 'list')
            ->pluck('audience_id')
            ->map(fn ($id) => (int) $id)
            ->all();
        $segmentListIds = Segment::where('organisation_id', $organisation->id)
            ->get(['rules'])
            ->flatMap(fn (Segment $segment) => collect($segment->rules)
                ->filter(fn (array $rule) => ($rule['field'] ?? null) === 'list_id')
                ->map(fn (array $rule) => (int) ($rule['value'] ?? 0)))
            ->unique()
            ->values()
            ->all();
        $lists = $lists->withCount('contacts')->latest()->get()->map(function (MailingList $list) use ($campaignListIds, $segmentListIds) {
            $reasons = [];
            if (in_array($list->id, $campaignListIds, true)) {
                $reasons[] = 'campaign history';
            }
            if (in_array($list->id, $segmentListIds, true)) {
                $reasons[] = 'a dynamic segment';
            }

            $list->setAttribute('delete_block_reason', $reasons ? 'This list is used by '.implode(' and ', $reasons).'. Archive it instead.' : null);

            return $list;
        });

        return Inertia::render('audiences', ['company' => $organisation, 'lists' => $lists, 'segmentLists' => MailingList::withTrashed()->where('organisation_id', $organisation->id)->get(['id', 'name']), 'view' => $view, 'segments' => Segment::where('organisation_id', $organisation->id)->get()->map(fn ($s) => [...$s->toArray(), 'total' => app(AudienceService::class)->query($organisation->id, 'segment', $s->id)->count(), 'eligible' => app(AudienceService::class)->query($organisation->id, 'segment', $s->id, true)->count()]), 'canManage' => Gate::allows('manageCampaigns', $organisation)]);
    }

    public function listStore(Request $r, Organisation $organisation)
    {
        Gate::authorize('manageCampaigns', $organisation);
        $d = $r->validate(['name' => 'required|string|max:120', 'description' => 'nullable|string|max:2000', 'is_test' => 'sometimes|boolean']);
        $l = MailingList::create(['organisation_id' => $organisation->id, ...$d, 'is_test' => $d['is_test'] ?? false]);
        AuditLog::record('list.created', $organisation->id, ['list_id' => $l->id]);

        return back()->with('success', 'Mailing list created.');
    }

    public function listUpdate(Request $r, Organisation $organisation, MailingList $list)
    {
        Gate::authorize('manageCampaigns', $organisation);
        abort_unless($list->organisation_id === $organisation->id, 404);
        abort_if($list->archived_at, 422, 'Restore this list before editing it.');
        $data = $r->validate([
            'name' => 'required|string|max:120',
            'description' => 'nullable|string|max:2000',
            'is_test' => 'sometimes|boolean',
            'subscriber_page_description' => 'nullable|string|max:2000',
            'subscription_page_enabled' => 'sometimes|boolean',
        ]);
        if (($data['subscription_page_enabled'] ?? false) && ! $organisation->public_subscriptions_enabled) {
            return back()->withErrors(['subscription_page_enabled' => 'Enable subscription pages in workspace settings first.']);
        }
        if (($data['subscription_page_enabled'] ?? false) && ! $list->subscription_token) {
            $data['subscription_token'] = Str::random(64);
        }
        $list->update($data);
        AuditLog::record('list.updated', $organisation->id, ['list_id' => $list->id]);

        return back()->with('success', 'List updated.');
    }

    public function listArchive(Organisation $organisation, MailingList $list)
    {
        Gate::authorize('manageCampaigns', $organisation);
        abort_unless($list->organisation_id === $organisation->id, 404);
        abort_if($list->archived_at, 422, 'This list is already archived.');
        $inUse = Campaign::where('organisation_id', $organisation->id)->where('audience_type', 'list')->where('audience_id', $list->id)->whereIn('status', ['draft', 'ready', 'scheduled', 'processing', 'paused'])->exists();
        abort_if($inUse, 422, 'This list is selected by a campaign in progress. Complete or cancel that campaign before archiving the list.');
        $list->update(['archived_at' => now()]);
        AuditLog::record('list.archived', $organisation->id, ['list_id' => $list->id]);

        return back()->with('success', 'List archived. Its contacts and past campaign history are unchanged.');
    }

    public function listRestore(Organisation $organisation, int $list)
    {
        Gate::authorize('manageCampaigns', $organisation);
        $record = MailingList::withTrashed()->where('organisation_id', $organisation->id)->findOrFail($list);
        if ($record->trashed()) {
            abort_if(MailingList::where('organisation_id', $organisation->id)->where('name', $record->name)->exists(), 422, 'A list with this name already exists. Rename it before restoring this one.');
            $record->restore();
        }
        $record->update(['archived_at' => null]);
        AuditLog::record('list.restored', $organisation->id, ['list_id' => $record->id]);

        return back()->with('success', 'List restored.');
    }

    public function listDelete(Organisation $organisation, MailingList $list)
    {
        Gate::authorize('manageCampaigns', $organisation);
        abort_unless($list->organisation_id === $organisation->id, 404);
        if (Campaign::withTrashed()->where('organisation_id', $organisation->id)->where('audience_type', 'list')->where('audience_id', $list->id)->exists()) {
            return back()->withErrors(['list' => 'This list is used by campaign history, so it cannot be deleted. You can archive it instead.']);
        }
        $segmentUsesList = Segment::where('organisation_id', $organisation->id)->get(['rules'])->contains(fn (Segment $segment) => collect($segment->rules)->contains(fn (array $rule) => ($rule['field'] ?? null) === 'list_id' && (int) ($rule['value'] ?? 0) === $list->id));
        if ($segmentUsesList) {
            return back()->withErrors(['list' => 'A dynamic segment uses this list, so it cannot be deleted. You can archive it instead.']);
        }
        $list->delete();
        AuditLog::record('list.deleted', $organisation->id, ['list_id' => $list->id]);

        return redirect("/organisations/$organisation->id/audiences?view=trash")
            ->with('success', 'List moved to Recently deleted. Its membership and contact records are retained.');
    }

    public function show(Request $r, Organisation $organisation, MailingList $list)
    {
        Gate::authorize('view', $organisation);
        abort_unless($list->organisation_id === $organisation->id, 404);
        $filters = $r->validate([
            'search' => 'nullable|string|max:120',
            'contacts_view' => 'nullable|in:all,members,select',
            'per_page' => 'nullable|in:25,50,100,250',
        ]);
        $search = $filters['search'] ?? '';
        $contactsView = $filters['contacts_view'] ?? 'all';
        $canManage = Gate::allows('manageCampaigns', $organisation) && ! $list->archived_at;
        abort_if($contactsView === 'select' && ! $canManage, 403);

        $contactsQuery = Contact::where('organisation_id', $organisation->id)
            ->where(fn ($q) => $q->where('email', 'like', "%$search%")
                ->orWhere('first_name', 'like', "%$search%")
                ->orWhere('last_name', 'like', "%$search%")
                ->orWhere('company_name', 'like', "%$search%"))
            ->withExists(['lists as member' => fn ($q) => $q->where('mailing_lists.id', $list->id)]);

        if ($contactsView === 'members') {
            $contactsQuery->whereHas('lists', fn ($q) => $q->where('mailing_lists.id', $list->id));
        }

        $contacts = $contactsQuery
            ->selectSub(EligibilityRecord::selectRaw('1')
                ->whereColumn('eligibility_records.contact_id', 'contacts.id')
                ->whereColumn('eligibility_records.organisation_id', 'contacts.organisation_id')
                ->where('eligibility_records.mailing_list_id', $list->id)
                ->where('eligibility_records.basis', 'consent')
                ->where(function ($eligible) {
                    $eligible->whereNotExists(fn ($q) => $q->selectRaw('1')->from('suppressions')->whereColumn('suppressions.organisation_id', 'contacts.organisation_id')->whereColumn('suppressions.email', 'contacts.email'))
                        ->orWhereExists(fn ($q) => $q->selectRaw('1')->from('suppressions')->whereColumn('suppressions.organisation_id', 'contacts.organisation_id')->whereColumn('suppressions.email', 'contacts.email')->where('suppressions.reason', 'unsubscribed')->whereColumn('eligibility_records.recorded_at', '>', 'suppressions.created_at'));
                })
                ->limit(1), 'list_subscription_eligible')
            ->orderBy('email')->paginate((int) ($filters['per_page'] ?? 25))->withQueryString();

        return Inertia::render('list-detail', ['company' => $organisation, 'list' => [...$list->toArray(), 'subscription_url' => $organisation->public_subscriptions_enabled && $list->subscription_page_enabled && $list->subscription_token && ! $list->archived_at ? route('subscriptions.show', $list->subscription_token) : null], 'publicSubscriptionsEnabled' => (bool) $organisation->public_subscriptions_enabled, 'contacts' => $contacts, 'contactsView' => $contactsView, 'searchValue' => $search, 'perPage' => (int) ($filters['per_page'] ?? 25), 'exports' => app(DataExportController::class)->recentFor($organisation), 'allContactCount' => Contact::where('organisation_id', $organisation->id)->count(), 'listContactCount' => $list->contacts()->count(), 'eligible' => $list->archived_at ? 0 : app(AudienceService::class)->query($organisation->id, 'list', $list->id, true)->count(), 'canManage' => $canManage, 'history' => AuditLog::where('organisation_id', $organisation->id)->where('metadata->list_id', $list->id)->latest('id')->limit(20)->get()]);
    }

    public function export(Request $r, Organisation $organisation, MailingList $list)
    {
        Gate::authorize('manageCampaigns', $organisation);
        abort_unless($list->organisation_id === $organisation->id, 404);
        $data = $r->validate([
            'search' => 'nullable|string|max:120',
            'ids' => 'sometimes|array|min:1|max:500',
            'ids.*' => 'integer',
            'all_matching' => 'sometimes|boolean',
            'contacts_view' => 'nullable|in:members',
        ]);
        $allMatching = (bool) ($data['all_matching'] ?? false);
        abort_unless($allMatching || ! empty($data['ids']), 422, 'Choose contacts to export, or select all matching contacts.');
        $query = Contact::where('contacts.organisation_id', $organisation->id)
            ->whereHas('lists', fn ($q) => $q->where('mailing_lists.id', $list->id))
            ->with('lists:id,name');
        if ($search = $data['search'] ?? '') {
            $query->where(fn ($q) => $q->where('contacts.email', 'like', "%$search%")
                ->orWhere('contacts.first_name', 'like', "%$search%")
                ->orWhere('contacts.last_name', 'like', "%$search%")
                ->orWhere('contacts.company_name', 'like', "%$search%"));
        }
        if (! $allMatching) {
            $query->whereIn('contacts.id', $data['ids']);
            abort_unless($query->count() === count(array_unique($data['ids'])), 404);
        }
        $query->orderBy('contacts.id');

        return response()->streamDownload(function () use ($query, $list) {
            $out = fopen('php://output', 'w');
            $csv = app(CsvExportService::class);
            fputcsv($out, ['Email', 'First name', 'Last name', 'Company', 'Telephone', 'Eligibility', 'Source', 'Mailing list']);
            $query->chunkById(500, function ($contacts) use ($out, $csv, $list) {
                foreach ($contacts as $contact) {
                    fputcsv($out, array_map($csv->cell(...), [
                        $contact->email, $contact->first_name, $contact->last_name, $contact->company_name,
                        $contact->telephone, $contact->eligibility, $contact->source, $list->name,
                    ]));
                }
            }, 'contacts.id', 'id');
            fclose($out);
        }, 'mailing-list-'.Str::slug($list->name).'-'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function membership(Request $r, Organisation $organisation, MailingList $list)
    {
        Gate::authorize('manageCampaigns', $organisation);
        abort_unless($list->organisation_id === $organisation->id, 404);
        abort_if($list->archived_at, 422, 'Restore this list before changing its members.');
        $d = $r->validate([
            'ids' => 'sometimes|array|min:1|max:500', 'ids.*' => 'integer',
            'all_matching' => 'sometimes|boolean', 'search' => 'nullable|string|max:120',
            'action' => 'required|in:add,remove',
        ]);
        $allMatching = (bool) ($d['all_matching'] ?? false);
        abort_unless($allMatching || ! empty($d['ids']), 422, 'Select contacts to update.');
        abort_if($allMatching && $d['action'] !== 'remove', 422, 'Select specific contacts before adding members.');
        if (! $allMatching) {
            abort_unless(Contact::where('organisation_id', $organisation->id)->whereIn('id', $d['ids'])->count() === count(array_unique($d['ids'])), 404);
        }
        DB::transaction(function () use ($list, $d, $organisation, $allMatching) {
            if ($allMatching) {
                $matching = Contact::where('organisation_id', $organisation->id)
                    ->whereHas('lists', fn ($q) => $q->where('mailing_lists.id', $list->id));
                if ($search = $d['search'] ?? '') {
                    $matching->where(fn ($q) => $q->where('email', 'like', "%$search%")
                        ->orWhere('first_name', 'like', "%$search%")
                        ->orWhere('last_name', 'like', "%$search%")
                        ->orWhere('company_name', 'like', "%$search%"));
                }
                $idsQuery = (clone $matching)->select('contacts.id');
                $count = $matching->count();
                DB::table('contact_mailing_list')->where('mailing_list_id', $list->id)->whereIn('contact_id', $idsQuery)->delete();
                AuditLog::record('list.membership_bulk_removed', $organisation->id, ['list_id' => $list->id, 'contact_count' => $count, 'search' => $search ?: null]);

                return;
            }
            if ($d['action'] === 'add') {
                $list->contacts()->syncWithoutDetaching($d['ids']);
            } else {
                $list->contacts()->detach($d['ids']);
            }
            foreach ($d['ids'] as $id) {
                AuditLog::record('list.membership_'.$d['action'], $organisation->id, ['list_id' => $list->id, 'contact_id' => $id]);
            }
        });

        return back()->with('success', 'List membership updated. Eligibility and suppression are unchanged.');
    }

    public function segment(Request $r, Organisation $organisation, ?Segment $segment = null)
    {
        Gate::authorize('manageCampaigns', $organisation);
        if ($segment) {
            abort_unless($segment->organisation_id === $organisation->id, 404);
        }$d = $r->validate(['name' => 'required|string|max:120', 'rules' => 'required|array']);
        $d['rules'] = app(AudienceService::class)->validateRules($d['rules'], $organisation->id);
        if ($segment) {
            $segment->update($d);
        } else {
            $segment = Segment::create(['organisation_id' => $organisation->id, ...$d]);
        }AuditLog::record('segment.saved', $organisation->id, ['segment_id' => $segment->id]);

        return back()->with('success', 'Dynamic segment saved.');
    }

    public function preview(Organisation $organisation, Segment $segment)
    {
        Gate::authorize('view', $organisation);
        abort_unless($segment->organisation_id === $organisation->id, 404);

        return response()->json(['total' => app(AudienceService::class)->query($organisation->id, 'segment', $segment->id)->count(), 'eligible' => app(AudienceService::class)->query($organisation->id, 'segment', $segment->id, true)->count(), 'sample' => app(AudienceService::class)->query($organisation->id, 'segment', $segment->id)->limit(20)->get(['id', 'email', 'eligibility'])]);
    }
}
