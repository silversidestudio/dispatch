<?php

namespace App\Delivery;

use Illuminate\Mail\MailManager;
use Symfony\Component\Mailer\Transport\TransportInterface;

final class SmtpTransportFactory
{
    public function create(): TransportInterface
    {
        $host = trim((string) config('dispatch.smtp.host'));
        $scheme = (string) config('dispatch.smtp.scheme');

        if ($host === '' || ! in_array($scheme, ['smtp', 'smtps'], true)) {
            throw new \RuntimeException('Campaign SMTP is not configured.');
        }

        return app(MailManager::class)->createSymfonyTransport([
            'transport' => 'smtp',
            'scheme' => $scheme,
            'host' => $host,
            'port' => (int) config('dispatch.smtp.port'),
            'username' => config('dispatch.smtp.username'),
            'password' => config('dispatch.smtp.password'),
            'timeout' => (int) config('dispatch.smtp.timeout', 15),
        ]);
    }
}
