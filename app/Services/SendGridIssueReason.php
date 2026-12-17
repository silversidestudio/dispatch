<?php

namespace App\Services;

class SendGridIssueReason
{
    public static function diagnostic(array $event): ?string
    {
        if (! in_array($event['event'] ?? '', ['bounce', 'dropped', 'deferred', 'spamreport'], true)) {
            return null;
        }
        $text = trim((string) ($event['reason'] ?? $event['response'] ?? ''));
        if ($text === '') {
            return null;
        }
        $text = preg_replace('/https?:\/\/\S+|[A-Z0-9._%+\-]+@[A-Z0-9.\-]+|\b(?:\d{1,3}\.){3}\d{1,3}\b|\b[A-Za-z0-9_-]{24,}\b/i', '[redacted]', $text);
        $text = preg_replace('/[\x00-\x1F\x7F]+/', ' ', strip_tags($text));

        return mb_substr(trim($text), 0, 350) ?: null;
    }

    public static function classify(array $event, ?string $blockCategory): ?string
    {
        if ($blockCategory === 'shared_ip_reputation') {
            return 'shared_ip_reputation';
        }

        $reason = strtolower(substr((string) ($event['reason'] ?? '').' '.(string) ($event['response'] ?? ''), 0, 2000));
        return match (true) {
            (bool) preg_match('/mailbox (full|quota)|quota exceeded|over quota/', $reason) => 'mailbox_full',
            (bool) preg_match('/user unknown|unknown (user|recipient)|no such (user|mailbox)|mailbox (not found|does not exist)|recipient (not found|does not exist)/', $reason) => 'recipient_unknown',
            (bool) preg_match('/rate limit|too many (messages|connections|requests)|throttl/', $reason) => 'rate_limited',
            (bool) preg_match('/spf|dkim|dmarc|authentication failed/', $reason) => 'authentication',
            (bool) preg_match('/content (filter|reject)|message content|spam content/', $reason) => 'content_filter',
            default => null,
        };
    }

    public static function label(?string $code, string $type): string
    {
        return match ($code) {
            'shared_ip_reputation' => 'Shared sending IP reputation block',
            'mailbox_full' => 'Recipient mailbox full',
            'recipient_unknown' => 'Recipient address not found',
            'rate_limited' => 'Receiving server rate limit',
            'authentication' => 'Email authentication issue',
            'content_filter' => 'Message content rejected by a filter',
            default => match ($type) {
                'blocked' => 'Receiving server blocked the message.',
                'dropped' => 'SendGrid dropped the message.',
                'bounce' => 'Message bounced.',
                'deferred' => 'Receiving server delayed delivery.',
                'spamreport' => 'Recipient reported spam.',
                default => 'Delivery issue reported by SendGrid.',
            },
        };
    }
}
