<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Contact;
use App\Models\EligibilityRecord;
use App\Models\Segment;
use App\Models\Suppression;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class EligibilityService
{
    public function query(int $organisationId): Builder
    {
        return $this->baseQuery($organisationId)->where(function ($query) {
            $query->where(function ($global) {
                $global->whereIn('contacts.eligibility', ['consent', 'documented_basis', 'csv_import'])
                    ->whereExists(fn ($q) => $q->selectRaw('1')->from('eligibility_records')->whereColumn('eligibility_records.contact_id', 'contacts.id')->whereColumn('eligibility_records.organisation_id', 'contacts.organisation_id')->whereColumn('eligibility_records.basis', 'contacts.eligibility')->whereNull('eligibility_records.mailing_list_id'));
            });
        });
    }

    public function queryForList(int $organisationId, int $listId): Builder
    {
        return $this->baseQuery($organisationId, [$listId])->where(function ($query) use ($listId) {
            $query->where(function ($global) {
                $global->whereIn('contacts.eligibility', ['consent', 'documented_basis', 'csv_import'])
                    ->whereExists(fn ($q) => $q->selectRaw('1')->from('eligibility_records')->whereColumn('eligibility_records.contact_id', 'contacts.id')->whereColumn('eligibility_records.organisation_id', 'contacts.organisation_id')->whereColumn('eligibility_records.basis', 'contacts.eligibility')->whereNull('eligibility_records.mailing_list_id'));
            })->orWhereExists(fn ($q) => $q->selectRaw('1')->from('eligibility_records')->whereColumn('eligibility_records.contact_id', 'contacts.id')->whereColumn('eligibility_records.organisation_id', 'contacts.organisation_id')->where('eligibility_records.mailing_list_id', $listId)->where('eligibility_records.basis', 'consent'));
        });
    }

    public function queryForLists(int $organisationId, array $listIds): Builder
    {
        if ($listIds === []) {
            return $this->query($organisationId);
        }

        $query = $this->baseQuery($organisationId, $listIds)->where(function ($allowed) use ($organisationId, $listIds) {
            $allowed->where(function ($global) {
                $global->whereIn('contacts.eligibility', ['consent', 'documented_basis', 'csv_import'])
                    ->whereExists(fn ($q) => $q->selectRaw('1')->from('eligibility_records')->whereColumn('eligibility_records.contact_id', 'contacts.id')->whereColumn('eligibility_records.organisation_id', 'contacts.organisation_id')->whereColumn('eligibility_records.basis', 'contacts.eligibility')->whereNull('eligibility_records.mailing_list_id'));
            })->orWhere(function ($scoped) use ($organisationId, $listIds) {
                foreach ($listIds as $listId) {
                    $scoped->whereExists(fn ($q) => $q->selectRaw('1')->from('eligibility_records')->whereColumn('eligibility_records.contact_id', 'contacts.id')->whereColumn('eligibility_records.organisation_id', 'contacts.organisation_id')->where('eligibility_records.organisation_id', $organisationId)->where('eligibility_records.mailing_list_id', $listId)->where('eligibility_records.basis', 'consent'));
                }
            });
        });

        return $query;
    }

    private function baseQuery(int $organisationId, array $reconsentListIds = []): Builder
    {
        return Contact::where('contacts.organisation_id', $organisationId)->where('contacts.status', 'active')
            ->whereNotExists(function ($suppression) use ($reconsentListIds) {
                $suppression->selectRaw('1')->from('suppressions')
                    ->whereColumn('suppressions.organisation_id', 'contacts.organisation_id')
                    ->whereColumn('suppressions.email', 'contacts.email');

                if ($reconsentListIds !== []) {
                    $suppression->where(function ($reason) use ($reconsentListIds) {
                        $reason->where('suppressions.reason', '!=', 'unsubscribed')
                            ->orWhere(function ($missingConsent) use ($reconsentListIds) {
                                foreach ($reconsentListIds as $listId) {
                                    $missingConsent->orWhereNotExists(fn ($consent) => $consent->selectRaw('1')->from('eligibility_records')
                                        ->whereColumn('eligibility_records.contact_id', 'contacts.id')
                                        ->whereColumn('eligibility_records.organisation_id', 'contacts.organisation_id')
                                        ->whereColumn('eligibility_records.recorded_at', '>', 'suppressions.created_at')
                                        ->where('eligibility_records.mailing_list_id', $listId)
                                        ->where('eligibility_records.basis', 'consent'));
                                }
                            });
                    });
                }
            });
    }

    public function eligible(Contact $c): bool
    {
        return $this->query($c->organisation_id)->whereKey($c->id)->exists();
    }

    public function eligibleForAudience(Contact $contact, string $type, int $audienceId, ?array $segmentRules = null): bool
    {
        if ($this->eligible($contact)) {
            return true;
        }

        if ($type === 'list') {
            $listIds = [$audienceId];
        } else {
            if ($segmentRules === null) {
                $segmentRules = Segment::where('organisation_id', $contact->organisation_id)->find($audienceId)?->rules;
            }
            $listIds = collect($segmentRules ?? [])->filter(fn ($rule) => ($rule['field'] ?? null) === 'list_id')->map(fn ($rule) => (int) $rule['value'])->values()->all();
        }

        if ($listIds === []) {
            return false;
        }

        return $this->baseQuery($contact->organisation_id, $listIds)->whereKey($contact->id)->where(function ($scoped) use ($contact, $listIds) {
            foreach ($listIds as $listId) {
                $scoped->whereExists(fn ($q) => $q->selectRaw('1')->from('eligibility_records')->whereColumn('eligibility_records.contact_id', 'contacts.id')->whereColumn('eligibility_records.organisation_id', 'contacts.organisation_id')->where('eligibility_records.organisation_id', $contact->organisation_id)->where('eligibility_records.mailing_list_id', $listId)->where('eligibility_records.basis', 'consent'));
            }
        })->exists();
    }

    public function record(Contact $c, array $data): void
    {
        DB::transaction(function () use ($c, $data) {
            $c = Contact::whereKey($c->id)->lockForUpdate()->firstOrFail();
            if (Suppression::where('organisation_id', $c->organisation_id)->where('email', $c->email)->exists()) {
                throw ValidationException::withMessages(['basis' => 'This address is suppressed. Ordinary eligibility edits cannot remove suppression.']);
            }
            EligibilityRecord::create(['organisation_id' => $c->organisation_id, 'contact_id' => $c->id, 'user_id' => auth()->id(), 'basis' => $data['basis'], 'evidence' => $data['evidence'], 'method' => $data['method'], 'policy_version' => $data['policy_version'] ?? null, 'recorded_at' => $data['recorded_at'], 'metadata' => ['source' => $c->source]]);
            $c->update(['eligibility' => $data['basis']]);
            AuditLog::record('contact.eligibility_changed', $c->organisation_id, ['contact_id' => $c->id, 'basis' => $data['basis']]);
        });
    }

    public function suppress(Contact $c, string $reason, string $evidence = '', ?string $biFeedbackType = null): bool
    {
        return DB::transaction(function () use ($c, $reason, $evidence, $biFeedbackType) {
            $c = Contact::whereKey($c->id)->lockForUpdate()->firstOrFail();
            $s = Suppression::firstOrCreate(['organisation_id' => $c->organisation_id, 'email' => $c->email], ['reason' => $reason, 'evidence' => $evidence]);
            $changed = $s->wasRecentlyCreated || $c->eligibility !== $s->reason;
            $c->update(['eligibility' => $s->reason]);
            if ($changed) {
                AuditLog::record('contact.suppressed', $c->organisation_id, ['contact_id' => $c->id, 'reason' => $reason]);
            }
            if ($biFeedbackType !== null) {
                app(BiFeedbackOutboxService::class)->enqueue($c->organisation_id, $c->email, $biFeedbackType, now());
            }

            return $s->wasRecentlyCreated;
        });
    }
}
