<?php

namespace App\Services;

use App\Exceptions\BiApiException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;

final class BiApiClient
{
    public function request(int $organisationId, string $endpoint, string $method, array $data = [], array $query = [], array $path = []): array
    {
        app(BiIntegrationAccess::class)->assertAllowed($organisationId);
        $template = (string) config('dispatch.bi.endpoints.'.$endpoint, '');
        if ($template === '') {
            throw new BiApiException('contract_path_unconfigured');
        }
        foreach ($path as $key => $value) {
            $template = str_replace('{'.$key.'}', rawurlencode((string) $value), $template);
        }
        if (preg_match('/\{[^}]+\}/', $template)) {
            throw new BiApiException('contract_path_invalid');
        }
        $base = rtrim((string) config('dispatch.bi.url'), '/');
        if (! $base || ! str_starts_with($base, 'https://')) {
            throw new BiApiException('api_url_invalid');
        }
        $key = 'dispatch-bi:'.hash('sha256', $base.':'.$endpoint);
        if (RateLimiter::tooManyAttempts($key, max(1, (int) config('dispatch.bi.per_minute', 60)))) {
            throw new BiApiException('rate_limited', 429, RateLimiter::availableIn($key));
        }
        RateLimiter::hit($key, 60);
        if (! str_starts_with($template, '/')) {
            throw new BiApiException('contract_path_invalid');
        }
        $url = $base.'/'.ltrim($template, '/');
        $request = Http::withToken((string) config('dispatch.bi.token'))
            ->acceptJson()
            ->asJson()
            ->connectTimeout((int) config('dispatch.bi.connect_timeout', 3))
            ->timeout((int) config('dispatch.bi.timeout', 10))
            ->withOptions(['allow_redirects' => false]);
        try {
            $response = match (strtoupper($method)) {
                'GET' => $request->get($url, $query),
                'POST' => $request->post($url, $data),
                default => throw new BiApiException('http_method_unsupported'),
            };
        } catch (ConnectionException) {
            throw new BiApiException('upstream_unavailable', null, 60);
        }
        if ($response->status() === 204) {
            return ['_status' => 204];
        }
        if ($response->status() === 429) {
            $retry = max(1, min(3600, (int) $response->header('Retry-After', 60)));
            throw new BiApiException('rate_limited', 429, $retry);
        }
        if ($response->serverError()) {
            throw new BiApiException('upstream_unavailable', $response->status(), 60);
        }
        if (! $response->successful()) {
            throw new BiApiException($response->status() === 409 ? 'conflict' : 'upstream_rejected', $response->status());
        }
        $json = $response->json();
        if (! is_array($json)) {
            throw new BiApiException('response_invalid', $response->status());
        }

        return $json;
    }
}
