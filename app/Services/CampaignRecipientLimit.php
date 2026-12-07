<?php

namespace App\Services;

use App\Models\Campaign;
use App\Models\Organisation;

class CampaignRecipientLimit
{
    public function platformMaximum(): int
    {
        return max(1, (int) config('dispatch.max_recipients'));
    }

    public function forOrganisation(Organisation|int $organisation): int
    {
        $organisation = $organisation instanceof Organisation
            ? $organisation
            : Organisation::find($organisation);

        $platformMaximum = $this->platformMaximum();
        if (! $organisation?->max_campaign_recipients) {
            return $platformMaximum;
        }

        return min($platformMaximum, max(1, (int) $organisation->max_campaign_recipients));
    }

    public function forCampaign(Campaign $campaign): int
    {
        $snapshottedLimit = $campaign->snapshot['recipient_limit'] ?? null;
        if ($snapshottedLimit !== null) {
            return min($this->platformMaximum(), max(1, (int) $snapshottedLimit));
        }

        return $this->forOrganisation($campaign->organisation_id);
    }
}
