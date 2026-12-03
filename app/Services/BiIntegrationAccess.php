<?php

namespace App\Services;

use App\Models\PlatformFeature;

final class BiIntegrationAccess
{
    public function isConfigured(): bool
    {
        return (bool) config('dispatch.bi.enabled')
            && (string) config('dispatch.bi.url') !== ''
            && (string) config('dispatch.bi.token') !== ''
            && config('dispatch.bi.organisation_ids', []) !== [];
    }

    public function platformEnabled(): bool
    {
        return PlatformFeature::enabled('business_intelligence');
    }

    public function allows(int $organisationId): bool
    {
        $ids = array_map('strval', config('dispatch.bi.organisation_ids', []));

        return $this->isConfigured()
            && $this->platformEnabled()
            && in_array((string) $organisationId, $ids, true);
    }

    public function assertAllowed(int $organisationId): void
    {
        abort_unless($this->allows($organisationId), 404);
    }
}
