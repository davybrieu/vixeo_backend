<?php

namespace App\Services\Sms;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Sends a text message (`services.sms.driver`): Twilio, or the log outside production. Only the
 * verification of a phone number uses it (App\Services\PhoneVerifications).
 */
class Sms
{
    /** Whether a message can be sent: Twilio set up, or the log outside production. */
    public static function available(): bool
    {
        return match (config('services.sms.driver')) {
            'twilio' => filled(config('services.twilio.sid')) && filled(config('services.twilio.token'))
                && (filled(config('services.twilio.messaging_service')) || filled(config('services.twilio.from'))),
            'log' => ! app()->isProduction(),
            default => false,
        };
    }

    /** Sends [body] to [to] (E.164). False when it couldn't be sent. */
    public function send(string $to, string $body): bool
    {
        if (! self::available()) {
            return false;
        }
        if (config('services.sms.driver') === 'log') {
            Log::info('SMS', ['to' => $to, 'body' => $body]);

            return true;
        }

        $sid = (string) config('services.twilio.sid');
        $sender = filled(config('services.twilio.messaging_service'))
            ? ['MessagingServiceSid' => (string) config('services.twilio.messaging_service')]
            : ['From' => (string) config('services.twilio.from')];
        try {
            $response = Http::baseUrl(rtrim((string) config('services.twilio.base_url'), '/'))
                ->withBasicAuth($sid, (string) config('services.twilio.token'))
                ->asForm()
                ->acceptJson()
                ->timeout(15)
                ->post('Accounts/'.rawurlencode($sid).'/Messages.json', ['To' => $to, 'Body' => $body, ...$sender]);
        } catch (ConnectionException $e) {
            Log::warning('Twilio unreachable', ['error' => $e->getMessage()]);

            return false;
        }
        if (! $response->successful()) {
            Log::warning('Twilio refused an SMS', [
                'status' => $response->status(),
                'code' => $response->json('code'),
                'error' => $response->json('message'),
            ]);

            return false;
        }

        return true;
    }
}
