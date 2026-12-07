<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\Contact;
use App\Http\Controllers\DataExportController;
use App\Models\EligibilityRecord;
use App\Models\MailingList;
use App\Models\Organisation;
use App\Models\Suppression;
use App\Services\CsvExportService;
use App\Services\EligibilityService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

class ContactController extends Controller
{
    private function contactsQuery(Request $r, Organisation $organisation)
    {
        $d = $r->validate(['search' => 'nullable|string|max:120', 'eligibility' => 'nullable|string|max:40', 'sort' => 'nullable|in:email,created_at,first_name', 'view' => 'nullable|in:active,archived,trash', 'per_page' => 'nullable|in:20,50,100,250']);
        $view = $d['view'] ?? 'active';
        $q = Contact::query()->where('organisation_id', $organisation->id);
        if ($view === 'trash') {
            $q->onlyTrashed();
        } else {
            $q->whereNull('deleted_at')->where('status', $view === 'archived' ? 'archived' : 'active');
        }
        if ($s = $d['search'] ?? null) {
            $q->where(fn ($q) => $q->where('email', 'like', "%$s%")
                ->orWhere('first_name', 'like', "%$s%")
                ->orWhere('last_name', 'like', "%$s%")
                ->orWhere('company_name', 'like', "%$s%"));
        }
        if ($v = $d['eligibility'] ?? null) {
            $q->where('eligibility', $v);
        }

        return [$q, $d, $view];
    }

    public function index(Request $r, Organisation $organisation)
    {
        Gate::authorize('view', $organisation);
        [$q, $d, $view] = $this->contactsQuery($r, $organisation);

        return Inertia::render('contacts', ['company' => $organisation, 'contacts' => $q->orderBy($d['sort'] ?? 'created_at', 'desc')->paginate((int) ($d['per_page'] ?? 20))->withQueryString(), 'filters' => [...$d, 'view' => $view, 'per_page' => (int) ($d['per_page'] ?? 20)], 'view' => $view, 'canManage' => Gate::allows('manageCampaigns', $organisation), 'exports' => app(DataExportController::class)->recentFor($organisation), 'stats' => ['total' => Contact::where('organisation_id', $organisation->id)->count(), 'eligible' => app(EligibilityService::class)->query($organisation->id)->count(), 'suppressed' => Suppression::where('organisation_id', $organisation->id)->count()]]);
    }

    public function export(Request $r, Organisation $organisation)
    {
        Gate::authorize('manageCampaigns', $organisation);
        [$query] = $this->contactsQuery($r, $organisation);
        $data = $r->validate(['ids' => 'sometimes|array|min:1|max:500', 'ids.*' => 'integer', 'all_matching' => 'sometimes|boolean']);
        $allMatching = (bool) ($data['all_matching'] ?? false);
        abort_unless($allMatching || ! empty($data['ids']), 422, 'Choose contacts to export, or select all matching contacts.');
        if (! $allMatching) {
            $query->whereIn('id', $data['ids']);
            abort_unless($query->count() === count(array_unique($data['ids'])), 404);
        }
        $query->with('lists:id,name')->orderBy('id');

        return response()->streamDownload(function () use ($query) {
            $out = fopen('php://output', 'w');
            $csv = app(CsvExportService::class);
            fputcsv($out, ['Email', 'First name', 'Last name', 'Company', 'Telephone', 'Status', 'Eligibility', 'Source', 'Lists']);
            $query->chunkById(500, function ($contacts) use ($out, $csv) {
                foreach ($contacts as $contact) {
                    fputcsv($out, array_map($csv->cell(...), [
                        $contact->email, $contact->first_name, $contact->last_name, $contact->company_name,
                        $contact->telephone, $contact->status, $contact->eligibility, $contact->source,
                        $contact->lists->pluck('name')->implode('; '),
                    ]));
                }
            });
            fclose($out);
        }, 'contacts-'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function data(Request $r, Organisation $o, ?Contact $c = null): array
    {
        $r->merge(['email' => strtolower(trim($r->input('email', '')))]);

        return $r->validate(['email' => ['required', 'email:rfc', 'max:254', Rule::unique('contacts')->where('organisation_id', $o->id)->ignore($c?->id)], 'first_name' => 'nullable|string|max:120', 'last_name' => 'nullable|string|max:120', 'company_name' => 'nullable|string|max:255', 'telephone' => 'nullable|string|max:60', 'source' => 'required|string|max:255', 'status' => 'required|in:active,archived', 'attributes' => 'nullable|array|max:20', 'attributes.*' => 'nullable|string|max:255']);
    }

    public function store(Request $r, Organisation $organisation)
    {
        Gate::authorize('manageCampaigns', $organisation);
        $d = $this->data($r, $organisation);
        $c = DB::transaction(function () use ($organisation, $d) {
            $c = Contact::create(['organisation_id' => $organisation->id, ...$d, 'eligibility' => 'unknown']);
            AuditLog::record('contact.created', $organisation->id, ['contact_id' => $c->id]);

            return $c;
        });

        return redirect("/organisations/$organisation->id/contacts/$c->id")->with('success', 'Contact stored. Marketing eligibility is unknown.');
    }

    public function show(Organisation $organisation, Contact $contact)
    {
        Gate::authorize('view', $organisation);
        abort_unless($contact->organisation_id === $organisation->id, 404);

        $suppression = Suppression::where('organisation_id', $organisation->id)->where('email', $contact->email)->first();
        $listEvidence = EligibilityRecord::with('mailingList:id,name')
            ->where('organisation_id', $organisation->id)
            ->where('contact_id', $contact->id)
            ->where('basis', 'consent')
            ->whereNotNull('mailing_list_id')
            ->latest('id')
            ->get();
        $memberListIds = $contact->lists()->where('organisation_id', $organisation->id)->whereNull('mailing_lists.archived_at')->pluck('mailing_lists.id')->all();
        $eligibleLists = $contact->status === 'active' && (! $suppression || $suppression->reason === 'unsubscribed')
            ? $listEvidence->filter(fn ($record) => $record->mailingList
                && in_array($record->mailing_list_id, $memberListIds, true)
                && (! $suppression || $record->recorded_at->gt($suppression->created_at)))->pluck('mailingList.name')->unique()->values()
            : collect();

        return Inertia::render('contact-detail', ['company' => $organisation, 'contact' => $contact, 'eligible' => app(EligibilityService::class)->eligible($contact), 'eligibleLists' => $eligibleLists, 'canManage' => Gate::allows('manageCampaigns', $organisation), 'canPrivacy' => Gate::allows('update', $organisation), 'evidence' => EligibilityRecord::with('mailingList:id,name')->where('organisation_id', $organisation->id)->where('contact_id', $contact->id)->latest('id')->get(), 'suppression' => $suppression, 'resubscribeLists' => $suppression?->reason === 'unsubscribed' ? MailingList::where('organisation_id', $organisation->id)->whereNull('archived_at')->get(['id', 'name']) : [], 'history' => AuditLog::where('organisation_id', $organisation->id)->where('metadata->contact_id', $contact->id)->latest('id')->limit(40)->get()]);
    }

    public function update(Request $r, Organisation $organisation, Contact $contact)
    {
        Gate::authorize('manageCampaigns', $organisation);
        abort_unless($contact->organisation_id === $organisation->id, 404);
        $d = $this->data($r, $organisation, $contact);
        DB::transaction(function () use ($contact, $d, $organisation) {
            $c = Contact::whereKey($contact->id)->lockForUpdate()->firstOrFail();
            if ($c->email !== $d['email']) {
                if (Suppression::where('organisation_id', $organisation->id)->where('email', $c->email)->exists()) {
                    app(EligibilityService::class)->suppress($c, 'administratively_blocked', 'Email address changed while suppressed.');
                }$d['eligibility'] = 'unknown';
                $oldSuppressed = Suppression::where('organisation_id', $organisation->id)->where('email', $c->email)->exists();
                $c->update($d);
                if ($oldSuppressed) {
                    app(EligibilityService::class)->suppress($c, 'administratively_blocked', 'Suppression retained after address change.');
                }
            } else {
                $c->update($d);
            }AuditLog::record('contact.updated', $organisation->id, ['contact_id' => $c->id]);
        });

        return back()->with('success', 'Contact updated.');
    }

    public function eligibility(Request $r, Organisation $organisation, Contact $contact)
    {
        Gate::authorize('manageCampaigns', $organisation);
        abort_unless($contact->organisation_id === $organisation->id, 404);
        $d = $r->validate(['basis' => 'required|in:unknown,consent,documented_basis', 'evidence' => 'required|string|min:10|max:4000', 'method' => 'required|string|max:255', 'recorded_at' => 'required|date|before_or_equal:now', 'policy_version' => 'nullable|string|max:120']);
        app(EligibilityService::class)->record($contact, $d);

        return back()->with('success', 'Eligibility evidence recorded.');
    }

    public function resubscribe(Request $r, Organisation $organisation, Contact $contact)
    {
        Gate::authorize('manageCampaigns', $organisation);
        abort_unless($contact->organisation_id === $organisation->id, 404);
        $data = $r->validate([
            'mailing_list_id' => ['required', 'integer', Rule::exists('mailing_lists', 'id')->where('organisation_id', $organisation->id)->whereNull('archived_at')->whereNull('deleted_at')],
            'evidence' => 'required|string|min:10|max:4000',
            'method' => 'required|string|max:255',
            'policy_version' => 'nullable|string|max:120',
            'confirmed' => 'accepted',
        ]);
        app(EligibilityService::class)->resubscribeForList($contact, (int) $data['mailing_list_id'], $data);

        return back()->with('success', 'New consent recorded for this list. The company-wide unsubscribe remains in place for other lists.');
    }

    public function suppress(Request $r, Organisation $organisation, Contact $contact)
    {
        Gate::authorize('manageCampaigns', $organisation);
        abort_unless($contact->organisation_id === $organisation->id, 404);
        $d = $r->validate(['reason' => 'required|in:unsubscribed,objection,suppressed,hard_bounce,complaint,administratively_blocked', 'evidence' => 'required|string|max:4000']);
        $feedbackType = match ($d['reason']) {
            'unsubscribed' => 'unsubscribe',
            'objection' => 'objection',
            'complaint' => 'complaint',
            default => null,
        };
        app(EligibilityService::class)->suppress($contact, $d['reason'], $d['evidence'], $feedbackType);

        return back()->with('success', 'Suppression recorded.');
    }

    public function bulk(Request $r, Organisation $organisation)
    {
        Gate::authorize('manageCampaigns', $organisation);
        $d = $r->validate(['ids' => 'required|array|min:1|max:200', 'ids.*' => 'integer', 'action' => 'required|in:archive,unarchive,restore,delete,suppress', 'view' => 'nullable|in:active,archived,trash']);
        $query = Contact::query()->where('organisation_id', $organisation->id);
        if (($d['view'] ?? '') === 'trash') {
            abort_unless($d['action'] === 'restore', 422, 'Only restore is available from Recently deleted.');
            $query->onlyTrashed();
        } else {
            abort_if($d['action'] === 'restore', 422, 'Choose Recently deleted to restore removed contacts.');
            if ($d['action'] === 'unarchive') {
                abort_unless(($d['view'] ?? '') === 'archived', 422);
                $query->where('status', 'archived');
            }
        }
        $contacts = $query->whereIn('id', $d['ids'])->get();
        abort_unless($contacts->count() === count(array_unique($d['ids'])), 404);
        if ($d['action'] === 'delete') {
            $activeCampaignHasRecipients = CampaignRecipient::whereIn('contact_id', $contacts->modelKeys())
                ->whereIn('campaign_id', Campaign::whereIn('status', ['scheduled', 'processing', 'paused'])->select('id'))
                ->exists();
            abort_if($activeCampaignHasRecipients, 422, 'A selected contact is part of a scheduled or active campaign. Cancel or finish that campaign before deleting the contact.');
        }
        DB::transaction(function () use ($contacts, $d, $organisation) {
            foreach ($contacts as $c) {
                if ($d['action'] === 'archive') {
                    $c->update(['status' => 'archived']);
                } elseif ($d['action'] === 'unarchive') {
                    $c->update(['status' => 'active']);
                } elseif ($d['action'] === 'restore') {
                    $c->restore();
                } elseif ($d['action'] === 'delete') {
                    $c->delete();
                } else {
                    app(EligibilityService::class)->suppress($c, 'administratively_blocked', 'Bulk administrative suppression.');
                }
                $auditAction = match ($d['action']) {
                    'restore' => 'contact.restored',
                    'unarchive' => 'contact.unarchived',
                    default => 'contact.'.$d['action'],
                };
                AuditLog::record($auditAction, $organisation->id, ['contact_id' => $c->id]);
            }
        });

        return back()->with('success', 'Selected contacts updated.');
    }

    public function restore(Organisation $organisation, int $contact)
    {
        Gate::authorize('manageCampaigns', $organisation);
        $c = Contact::onlyTrashed()->where('organisation_id', $organisation->id)->findOrFail($contact);
        $c->restore();
        AuditLog::record('contact.restored', $organisation->id, ['contact_id' => $c->id]);

        return back()->with('success', 'Contact restored. Its eligibility and suppression status are unchanged.');
    }
}
