<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\PhoneCodeRequest;
use App\Http\Requests\Api\V1\PhoneVerifyRequest;
use App\Models\User;
use App\Services\PhoneVerifications;
use App\Services\Sms\Sms;
use App\Support\PhoneNumber;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The account's phone number, verified by SMS: people who have it in their contacts can find the
 * account (« Retrouver mes amis », docs/social.md).
 *
 * @tags Compte
 */
class PhoneController extends Controller
{
    /**
     * The account's number.
     *
     * `phone` (E.164) and `display` are null without a verified number. `available`: SMS can be
     * sent (otherwise the app says the verification isn't available yet); `countries`: where.
     */
    public function show(Request $request): JsonResponse
    {
        return response()->json(['data' => self::state($request->user())]);
    }

    /**
     * Send a code by SMS.
     *
     * Six digits, valid 10 minutes, to the number given (national with `country`, or
     * international). 422 for a number that isn't one, of a country not served or already used
     * by another account; 429 after too many codes; 503 when SMS can't be sent.
     */
    public function send(PhoneCodeRequest $request, PhoneVerifications $verifications): JsonResponse
    {
        $data = $request->validated();
        $sent = $verifications->send($request->user(), (string) $data['phone'], $data['country'] ?? null);

        return response()->json([
            'message' => __('A code was sent to :phone.', ['phone' => $sent['display']]),
            'data' => $sent,
        ]);
    }

    /**
     * Verify the code.
     *
     * Right, the number becomes the account's (it replaces the previous one). 422 for a wrong or
     * expired code: after 5 wrong ones, a new code is needed.
     */
    public function verify(PhoneVerifyRequest $request, PhoneVerifications $verifications): JsonResponse
    {
        $user = $verifications->verify($request->user(), (string) $request->validated('code'));

        return response()->json(['message' => __('Your phone number is verified.'), 'data' => self::state($user)]);
    }

    /**
     * Remove the number.
     */
    public function destroy(Request $request, PhoneVerifications $verifications): JsonResponse
    {
        $verifications->remove($request->user());

        return response()->json(['data' => self::state($request->user())]);
    }

    /**
     * @return array{phone: string|null, display: string|null, verified_at: string|null, available: bool, countries: list<array{code: string, name: string, calling_code: string}>}
     */
    private static function state(User $user): array
    {
        $phone = $user->phone_verified_at === null || $user->phone === null ? null : (string) $user->phone;

        return [
            'phone' => $phone,
            'display' => $phone === null ? null : PhoneNumber::display($phone),
            'verified_at' => $phone === null ? null : $user->phone_verified_at?->toIso8601String(),
            /** SMS can be sent: otherwise the app says the verification isn't available yet. */
            'available' => Sms::available(),
            /**
             * The countries SMS are sent to, with their calling code.
             *
             * @var list<array{code: string, name: string, calling_code: string}>
             */
            'countries' => PhoneNumber::countries(),
        ];
    }
}
