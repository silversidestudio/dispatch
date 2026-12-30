<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

class QueueAlertController extends Controller
{
    public function update(Request $request): RedirectResponse
    {
        Gate::authorize('platform');
        $data = $request->validate(['queue_hold_alert_email' => ['nullable', 'email', 'max:255']]);
        $request->user()->forceFill(['queue_hold_alert_email' => $data['queue_hold_alert_email'] ?? null])->save();

        return back()->with('success', 'Queue hold alert settings saved.');
    }

    public function test(Request $request): RedirectResponse
    {
        Gate::authorize('platform');
        $address = $request->user()->queue_hold_alert_email ?: $request->user()->email;
        if (in_array(config('mail.default'), ['log', 'array'], true)) {
            throw ValidationException::withMessages(['queue_hold_alert_email' => 'System email is set to log-only or testing. Configure SMTP before sending a test.']);
        }

        try {
            Mail::raw('This is a test of the queue hold alert email service.', function ($message) use ($address) {
                $message->to($address)->subject(config('app.name').': queue hold alert test');
            });
        } catch (\Throwable) {
            throw ValidationException::withMessages(['queue_hold_alert_email' => 'The test email could not be sent. Check the system SMTP settings and mail logs.']);
        }

        return back()->with('success', 'Test email handed to the system mail service. Check the inbox and spam folder.');
    }
}
