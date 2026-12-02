<?php

namespace App\Services;

use App\Models\Contact;
use App\Models\MailingList;
use App\Models\Segment;
use Illuminate\Database\Eloquent\Builder;

class AudienceService
{
    public function query(int $org, string $type, int $id, bool $eligible = false, ?array $rulesOverride = null): Builder
    {
        if ($type === 'list') {
            MailingList::where('organisation_id', $org)->whereNull('archived_at')->findOrFail($id);
            $q = $eligible ? app(EligibilityService::class)->queryForList($org, $id) : Contact::where('organisation_id', $org);

            return $q->whereHas('lists', fn ($l) => $l->where('mailing_lists.id', $id)->where('organisation_id', $org)->whereNull('mailing_lists.archived_at'));
        }
        $s = Segment::where('organisation_id', $org)->findOrFail($id);
        $listIds = collect($s->rules)->filter(fn ($rule) => ($rule['field'] ?? null) === 'list_id')->map(fn ($rule) => (int) $rule['value'])->values()->all();
        $q = $eligible ? app(EligibilityService::class)->queryForLists($org, $listIds) : Contact::where('organisation_id', $org);
        foreach ($rulesOverride ?? $s->rules as $rule) {
            $value = $rule['value'];
            switch ($rule['field']) {
                case 'list_id':$q->whereHas('lists', fn ($l) => $l->where('mailing_lists.id', (int) $value)->where('organisation_id', $org)->whereNull('mailing_lists.archived_at'));
                    break;
                case 'created_after':$q->whereDate('created_at', '>=', $value);
                    break;
                case 'created_before':$q->whereDate('created_at', '<=', $value);
                    break;
                case 'company_name':case 'source':case 'status':$q->where($rule['field'], $value);
                    break;
                case 'attribute':$key = $rule['key'];
                    $q->where('attributes->'.$key, $value);
                    break;
            }
        }

        return $q;
    }

    public function suppressedQuery(int $org, string $type, int $id): Builder
    {
        $listIds = $type === 'list'
            ? [$id]
            : collect(Segment::where('organisation_id', $org)->findOrFail($id)->rules)->filter(fn ($rule) => ($rule['field'] ?? null) === 'list_id')->map(fn ($rule) => (int) $rule['value'])->values()->all();

        $query = $this->query($org, $type, $id)->whereExists(fn ($suppression) => $suppression->selectRaw('1')->from('suppressions')->whereColumn('suppressions.organisation_id', 'contacts.organisation_id')->whereColumn('suppressions.email', 'contacts.email'));

        if ($listIds !== []) {
            $query->whereNotExists(function ($suppression) use ($listIds) {
                $suppression->selectRaw('1')->from('suppressions')
                    ->whereColumn('suppressions.organisation_id', 'contacts.organisation_id')
                    ->whereColumn('suppressions.email', 'contacts.email')
                    ->where('suppressions.reason', 'unsubscribed')
                    ->where(function ($missingConsent) use ($listIds) {
                        foreach ($listIds as $listId) {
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

        return $query;
    }

    public function validateRules(array $rules, int $org): array
    {
        validator(['rules' => $rules], ['rules' => 'required|array|min:1|max:8', 'rules.*.field' => 'required|in:status,source,company_name,list_id,created_after,created_before,attribute', 'rules.*.value' => 'required|string|max:255', 'rules.*.key' => 'required_if:rules.*.field,attribute|nullable|regex:/^[a-zA-Z][a-zA-Z0-9_]{0,39}$/'])->validate();
        foreach ($rules as $r) {
            if ($r['field'] === 'attribute') {
                validator($r, ['key' => 'required|regex:/^[a-zA-Z][a-zA-Z0-9_]{0,39}$/'])->validate();
            }
            if ($r['field'] === 'list_id') {
                MailingList::where('organisation_id', $org)->whereNull('archived_at')->findOrFail((int) $r['value']);
            }if (in_array($r['field'], ['created_after', 'created_before'])) {
                validator($r, ['value' => 'date_format:Y-m-d'])->validate();
            }
        }

        return array_map(fn ($r) => array_intersect_key($r, array_flip(['field', 'value', 'key'])), $rules);
    }
}
