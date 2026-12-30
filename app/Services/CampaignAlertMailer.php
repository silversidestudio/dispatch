<?php

namespace App\Services;

use App\Models\Organisation;
use Illuminate\Support\Facades\Mail;

final class CampaignAlertMailer
{
    public function send(Organisation $organisation, string $address, string $subject, string $body): void
    {
        $branding = $organisation->email_branding ?? [];
        $primary = $this->colour($branding['primary_color'] ?? $organisation->workspace_branding['primary_color'] ?? null, '#21564b');
        $button = $this->colour($branding['button_color'] ?? null, $primary);
        $logo = $branding['logo_url'] ?? null;
        if (! is_string($logo) || ! filter_var($logo, FILTER_VALIDATE_URL) || strtolower((string) parse_url($logo, PHP_URL_SCHEME)) !== 'https'
            || parse_url($logo, PHP_URL_USER) !== null || parse_url($logo, PHP_URL_PASS) !== null) {
            $logo = null;
        }
        $action = null;
        if (preg_match('~^[^\n]*:\s*(https?://[^\s]+)\s*$~m', $body, $match)) {
            $action = $match[1];
            $body = trim(str_replace($match[0], '', $body));
        }
        $paragraphs = preg_split('/\n\s*\n/', $body) ?: [$body];
        $data = ['organisationName' => $organisation->name, 'subject' => $subject, 'paragraphs' => $paragraphs,
            'action' => $action, 'primary' => $primary, 'button' => $button, 'buttonText' => $this->contrast($button),
            'logo' => $logo, 'footer' => $branding['footer_text'] ?? null];
        Mail::send(['html' => 'mail.campaign-alert', 'text' => 'mail.campaign-alert-text'], $data,
            fn ($message) => $message->to($address)->subject($subject));
    }

    private function colour(mixed $value, string $fallback): string
    {
        return is_string($value) && preg_match('/^#[0-9a-fA-F]{6}$/', $value) ? $value : $fallback;
    }

    private function contrast(string $hex): string
    {
        $rgb = array_map(fn ($v) => hexdec($v) / 255, str_split(substr($hex, 1), 2));
        $linear = array_map(fn ($v) => $v <= 0.04045 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4, $rgb);
        $luminance = 0.2126 * $linear[0] + 0.7152 * $linear[1] + 0.0722 * $linear[2];

        return $luminance > 0.179 ? '#000000' : '#ffffff';
    }
}
