<?php

namespace App\Delivery;

use App\Services\SmtpDeliveryAccess;
use App\Services\SendGridPilotGuard;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

final class SmtpDeliveryProvider implements DeliveryProvider
{
    public function __construct(private readonly SmtpTransportFactory $transports) {}

    public function submit(DeliveryMessage $message, int $attempt): SubmissionResult
    {
        if (! $message->organisationId || ! app(SmtpDeliveryAccess::class)->allows($message->organisationId)) {
            return new SubmissionResult('not_submitted', '', null, 'smtp_live_sending_disabled');
        }
        if ($message->sandbox || ! $message->liveAuthorised) {
            return new SubmissionResult('not_submitted', '', null, 'smtp_live_sending_unauthorised');
        }
        if ($message->openTracking || $message->clickTracking) {
            return new SubmissionResult('not_submitted', '', null, 'smtp_tracking_unsupported');
        }

        $allowedSenders = array_map('strtolower', config('dispatch.smtp.allowed_senders', []));
        if (! in_array(strtolower($message->from), $allowedSenders, true)) {
            return new SubmissionResult('not_submitted', '', null, 'smtp_sender_not_authorised');
        }
        if (! $message->credentialFingerprint || ! hash_equals($message->credentialFingerprint, app(SmtpDeliveryAccess::class)->fingerprint())) {
            return new SubmissionResult('not_submitted', '', null, 'smtp_credentials_changed');
        }

        app(SendGridPilotGuard::class)->reserve($message->to, $message->idempotencyKey, $message->organisationId);

        try {
            $host = parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'dispatch.local';
            $messageId = trim($message->idempotencyKey, '<>').'@'.$host;
            $email = (new Email)
                ->from(new Address($message->from, $message->fromName))
                ->to($message->to)
                ->subject($message->subject)
                ->text($message->text)
                ->html($message->html);

            if ($message->replyTo) {
                $email->replyTo($message->replyTo);
            }

            $headers = $email->getHeaders();
            $headers->addIdHeader('Message-ID', $messageId);
            $headers->addTextHeader('X-Dispatch-Correlation-ID', $message->idempotencyKey);
            foreach ($message->headers as $name => $value) {
                if (! preg_match('/^[A-Za-z0-9-]{1,64}$/', (string) $name) || preg_match('/[\r\n]/', (string) $value)) {
                    return new SubmissionResult('not_submitted', '', null, 'smtp_header_invalid');
                }
                $headers->addTextHeader((string) $name, (string) $value);
            }

            $sent = $this->transports->create()->send($email);

            return new SubmissionResult('accepted', $sent?->getMessageId() ?: $messageId, null, 'smtp_relay_accepted');
        } catch (TransportExceptionInterface $exception) {
            // A timeout or connection loss may happen after DATA was accepted. Preserve
            // the attempt as uncertain unless the server clearly returned an SMTP code.
            if (preg_match('/\b([45][0-9]{2})\b/', $exception->getMessage(), $match)) {
                $code = (int) $match[1];
                if ($code < 500) {
                    return new SubmissionResult('deferred', '', null, 'smtp_temporary_rejection', 60);
                }

                return new SubmissionResult('rejected', '', null, 'smtp_permanent_rejection');
            }

            return new SubmissionResult('uncertain', '', null, 'smtp_outcome_unknown');
        }
    }
}
