<?php

namespace App\Services;

final class SmtpDeliveryAccess
{
    public function allows(int $organisationId): bool
    {
        $ids = array_map('strval', config('dispatch.smtp.organisation_ids', []));

        return (bool) config('dispatch.smtp.enabled')
            && (bool) config('dispatch.smtp.live_enabled')
            && in_array((string) $organisationId, $ids, true);
    }

    public function fingerprint(): string
    {
        $settings = [
            'host' => config('dispatch.smtp.host'),
            'port' => config('dispatch.smtp.port'),
            'scheme' => config('dispatch.smtp.scheme'),
            'username' => config('dispatch.smtp.username'),
            'password' => config('dispatch.smtp.password'),
            'allowed_senders' => config('dispatch.smtp.allowed_senders', []),
        ];

        return hash_hmac('sha256', json_encode($settings, JSON_THROW_ON_ERROR), (string) config('app.key'));
    }

    public function feedbackAllows(int $organisationId): bool
    {
        $ids = array_map('strval', config('dispatch.smtp.organisation_ids', []));

        return (bool) config('dispatch.smtp.feedback_enabled')
            && (string) config('dispatch.smtp.webhook_secret') !== ''
            && in_array((string) $organisationId, $ids, true);
    }
}
