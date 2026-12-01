<?php

namespace App\Http\Controllers;

use App\Models\Organisation;
use App\Services\SmtpDeliveryAccess;
use App\Services\SmtpWebhookService;
use Illuminate\Http\Request;

class SmtpWebhookController extends Controller
{
    public function __invoke(Request $request, Organisation $organisation, SmtpWebhookService $service)
    {
        abort_unless(app(SmtpDeliveryAccess::class)->feedbackAllows($organisation->id), 404);
        $body = $request->getContent();
        abort_if(strlen($body) > 65536, 413);
        abort_unless($service->verify($body, (string) $request->header('X-Dispatch-Timestamp'), (string) $request->header('X-Dispatch-Signature')), 401);
        try {
            $payload = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            abort(422);
        }
        abort_unless(is_array($payload) && ! array_is_list($payload), 422);
        if (isset($payload['email'])) {
            abort_unless(is_string($payload['email']) && filter_var($payload['email'], FILTER_VALIDATE_EMAIL), 422);
            $payload['email_hash'] = hash('sha256', strtolower(trim($payload['email'])));
            unset($payload['email']);
        }
        $safe = array_intersect_key($payload, array_flip(['event_id', 'correlation_id', 'event', 'occurred_at', 'email_hash', 'response_code', 'diagnostic_code', 'url']));
        $service->ingest($organisation->id, $safe);

        return response()->json(['accepted' => true], 202);
    }
}
