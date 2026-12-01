<?php

namespace App\Services;

final class BiIntegrationAccess
{
    public function allows(int $organisationId): bool
    {
        $ids = array_map('strval', config('dispatch.bi.organisation_ids', []));

        return (bool) config('dispatch.bi.enabled')
            && (string) config('dispatch.bi.url') !== ''
            && (string) config('dispatch.bi.token') !== ''
            && in_array((string) $organisationId, $ids, true);
    }

    public function assertAllowed(int $organisationId): void
    {
        abort_unless($this->allows($organisationId), 404);
    }
}
