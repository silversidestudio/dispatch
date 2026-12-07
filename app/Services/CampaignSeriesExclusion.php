<?php

namespace App\Services;

use App\Models\Campaign;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

class CampaignSeriesExclusion
{
    /**
     * Exclude recipients already submitted, potentially submitted, or still
     * in-flight in an earlier live wave in this campaign series.
     */
    public function apply(Builder $audience, Campaign $campaign): Builder
    {
        $seriesId = $campaign->snapshot['campaign_series_id'] ?? $campaign->campaign_series_id;

        if (! $seriesId) {
            return $audience;
        }

        return $audience->whereNotExists(function (QueryBuilder $query) use ($campaign, $seriesId) {
            $query->selectRaw('1')
                ->from('campaign_recipients as previous_recipient')
                ->join('campaigns as previous_campaign', 'previous_campaign.id', '=', 'previous_recipient.campaign_id')
                ->whereColumn('previous_recipient.contact_id', 'contacts.id')
                ->where('previous_campaign.organisation_id', $campaign->organisation_id)
                ->where('previous_campaign.campaign_series_id', $seriesId)
                ->where('previous_campaign.id', '!=', $campaign->id)
                ->whereIn('previous_campaign.delivery_mode', ['sendgrid_live', 'smtp_live'])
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

        return \Illuminate\Support\Facades\DB::table('campaign_recipients as previous_recipient')
            ->join('campaigns as previous_campaign', 'previous_campaign.id', '=', 'previous_recipient.campaign_id')
            ->where('previous_campaign.organisation_id', $campaign->organisation_id)
            ->where('previous_campaign.campaign_series_id', $seriesId)
            ->where('previous_campaign.id', '!=', $campaign->id)
            ->whereIn('previous_campaign.delivery_mode', ['sendgrid_live', 'smtp_live'])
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
