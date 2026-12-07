<?php

namespace App\Services;

use App\Models\Campaign;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

class CampaignSeriesExclusion
{
    /**
     * Exclude recipients already processed or still in-flight in an earlier
     * campaign wave of the same delivery mode and company series.
     */
    public function apply(Builder $audience, Campaign $campaign): Builder
    {
        $seriesId = $campaign->snapshot['campaign_series_id'] ?? $campaign->campaign_series_id;

        if (! $seriesId) {
            return $audience;
        }

        $modes = ($campaign->snapshot['delivery_mode'] ?? $campaign->delivery_mode) === 'simulation'
            ? ['simulation']
            : ['sendgrid_live', 'smtp_live'];

        return $audience->whereNotExists(function (QueryBuilder $query) use ($campaign, $seriesId, $modes) {
            $query->selectRaw('1')
                ->from('campaign_recipients as previous_recipient')
                ->join('campaigns as previous_campaign', 'previous_campaign.id', '=', 'previous_recipient.campaign_id')
                ->whereColumn('previous_recipient.contact_id', 'contacts.id')
                ->where('previous_campaign.organisation_id', $campaign->organisation_id)
                ->where('previous_campaign.campaign_series_id', $seriesId)
                ->where('previous_campaign.id', '!=', $campaign->id)
                ->whereIn('previous_campaign.delivery_mode', $modes)
                ->where(function (QueryBuilder $sent) {
                    $sent->whereIn('previous_recipient.status', ['accepted', 'submitting', 'uncertain'])
                        ->orWhereExists(function (QueryBuilder $attempt) {
                            $attempt->selectRaw('1')
                                ->from('delivery_attempts as previous_attempt')
                                ->whereColumn('previous_attempt.campaign_recipient_id', 'previous_recipient.id')
                                ->whereIn('previous_attempt.outcome', ['accepted', 'submitting', 'uncertain']);
                        })
                        ->orWhere(function (QueryBuilder $active) {
                            $active->whereIn('previous_campaign.status', ['scheduled', 'processing', 'paused'])
                                ->whereIn('previous_recipient.status', ['pending', 'deferred']);
                        });
                });
        });
    }

    /** @return list<int> */
    public function excludedContactIds(Campaign $campaign, array $contactIds): array
    {
        $seriesId = $campaign->snapshot['campaign_series_id'] ?? $campaign->campaign_series_id;

        if (! $seriesId || $contactIds === []) {
            return [];
        }

        $modes = ($campaign->snapshot['delivery_mode'] ?? $campaign->delivery_mode) === 'simulation'
            ? ['simulation']
            : ['sendgrid_live', 'smtp_live'];

        return \Illuminate\Support\Facades\DB::table('campaign_recipients as previous_recipient')
            ->join('campaigns as previous_campaign', 'previous_campaign.id', '=', 'previous_recipient.campaign_id')
            ->where('previous_campaign.organisation_id', $campaign->organisation_id)
            ->where('previous_campaign.campaign_series_id', $seriesId)
            ->where('previous_campaign.id', '!=', $campaign->id)
            ->whereIn('previous_campaign.delivery_mode', $modes)
            ->whereIn('previous_recipient.contact_id', $contactIds)
            ->where(function (QueryBuilder $sent) {
                $sent->whereIn('previous_recipient.status', ['accepted', 'submitting', 'uncertain'])
                    ->orWhereExists(function (QueryBuilder $attempt) {
                        $attempt->selectRaw('1')
                            ->from('delivery_attempts as previous_attempt')
                            ->whereColumn('previous_attempt.campaign_recipient_id', 'previous_recipient.id')
                            ->whereIn('previous_attempt.outcome', ['accepted', 'submitting', 'uncertain']);
                    })
                    ->orWhere(function (QueryBuilder $active) {
                        $active->whereIn('previous_campaign.status', ['scheduled', 'processing', 'paused'])
                            ->whereIn('previous_recipient.status', ['pending', 'deferred']);
                    });
            })
            ->distinct()
            ->pluck('previous_recipient.contact_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }
}
