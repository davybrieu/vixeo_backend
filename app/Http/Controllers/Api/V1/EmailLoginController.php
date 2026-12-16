<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\V1\UserResource;
use App\Models\SocialAccount;
use App\Models\User;
use App\Services\Accounts;
use App\Services\AvatarCatalog;
use App\Services\CoverCatalog;
use App\Services\EmailLogins;
use App\Services\SocialLogin\SocialLogins;
use App\Support\SocialLinks;
use App\Support\Usernames;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class EmailLoginController extends Controller
{
    /** Send a six-digit code (Android TV: no link can be opened there). */
    public function sendCode(Request $request, EmailLogins $logins): JsonResponse
    {
        $data = $request->validate(['email' => ['required', 'email', 'max:255']]);
        $email = mb_strtolower(trim($data['email']));
        $this->limitSending($request, $email);
        $logins->sendCode($email);

        return response()->json([
            'message' => 'Si cette adresse peut être utilisée, un code de connexion vient de lui être envoyé.',
            'expires_in_seconds' => EmailLogins::OTP_TTL,
        ]);
    }

    /**
     * Send a one-time sign-in link: tapped in the e-mail, it signs in on the device that asked
     * for it, which keeps the PKCE secret of `code_challenge` (docs/compte.md). `redirect_uri`
     * only on Windows: the app's little server on the device (`http://127.0.0.1:{port}/auth`).
     */
    public function sendLink(Request $request, EmailLogins $logins): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'code_challenge' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{43}$/'],
            'redirect_uri' => ['nullable', 'string', 'max:100'],
        ]);
        $redirect = $data['redirect_uri'] ?? null;
        if ($redirect !== null && ! SocialLogins::loopback($redirect)) {
            throw ValidationException::withMessages(['redirect_uri' => ['Adresse de retour invalide.']]);
        }
        $email = mb_strtolower(trim($data['email']));
        $this->limitSending($request, $email);
        $logins->sendLink($email, $data['code_challenge'], $redirect);

        return response()->json([
            'message' => 'Si cette adresse peut être utilisée, un lien de connexion vient de lui être envoyé.',
            'expires_in_seconds' => EmailLogins::LINK_TTL,
        ]);
    }

    /** The link of the e-mail on Windows: sends the browser to the app on that device, with its token. */
    public function open(Request $request, EmailLogins $logins): Response
    {
        $token = (string) $request->query('token', '');
        $redirect = $token === '' ? null : $logins->open($token);
        if ($redirect === null) {
            return response('Ce lien est invalide, expiré ou déjà utilisé. Demandez-en un nouveau dans Vixeo.', 410)
                ->header('Content-Type', 'text/plain; charset=UTF-8');
        }

        return response('', Response::HTTP_SEE_OTHER)->header('Location', $redirect);
    }

    /**
     * Sign in with the e-mailed link: its `token` and the device's `code_verifier`. Same answer as
     * `auth/email/verify`; a link opened on another device than the one that asked is refused
     * (and stays usable on the right one).
     */
    public function verifyLink(Request $request, EmailLogins $logins): JsonResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'max:100'],
            'code_verifier' => ['required', 'string', 'min:43', 'max:128'],
            'device_name' => ['required', 'string', 'max:100'],
        ]);
        $ipKey = 'email-login-link-ip:'.hash('sha256', (string) $request->ip());
        if (RateLimiter::tooManyAttempts($ipKey, 20)) {
            throw ValidationException::withMessages(['token' => ['Trop de tentatives. Réessayez dans 10 minutes.']]);
        }

        $result = $logins->verifyLink($data['token'], $data['code_verifier']);
        if (! is_array($result)) {
            RateLimiter::hit($ipKey, EmailLogins::LINK_TTL);
            throw ValidationException::withMessages(['token' => [$result === 'device'
                ? 'Ouvrez ce lien sur l’appareil où vous avez demandé la connexion.'
                : 'Ce lien est invalide, expiré ou déjà utilisé. Demandez-en un nouveau.']]);
        }

        return $this->signedIn($result, $data['device_name']);
    }

    /** Browser waiting page used only for confirming a changed account e-mail address. */
    public function waiting(): Response
    {
        return response('<!doctype html><html lang="fr"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Vixeo</title><body style="font-family:system-ui;background:#080b09;color:#fff;padding:3rem;text-align:center"><h1>Confirmation de votre adresse</h1><p>La confirmation vous ramènera dans Vixeo.</p></body></html>')
            ->header('Content-Type', 'text/html; charset=UTF-8');
    }

    /** Consume the one-time link used only for changing an account e-mail address. */
    public function consume(Request $request, EmailLogins $logins): Response
    {
        $token = (string) $request->query('token', '');
        $redirect = $token === '' ? null : $logins->consume($token);
        if ($redirect === null) {
            return response('Ce lien est invalide, expiré ou déjà utilisé. Demandez-en un nouveau dans Vixeo.', 410)
                ->header('Content-Type', 'text/plain; charset=UTF-8');
        }

        return response('', Response::HTTP_SEE_OTHER)->header('Location', $redirect);
    }

    /** Verify the six-digit code and issue the Sanctum token directly to the app. */
    public function verifyCode(Request $request, EmailLogins $logins): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'code' => ['required', 'string', 'digits:6'],
            'device_name' => ['required', 'string', 'max:100'],
        ]);
        $email = mb_strtolower(trim($data['email']));
        $key = 'email-login-verify:'.hash('sha256', $email);
        $ipKey = 'email-login-verify-ip:'.hash('sha256', (string) $request->ip());

        if (RateLimiter::tooManyAttempts($key, 5) || RateLimiter::tooManyAttempts($ipKey, 20)) {
            throw ValidationException::withMessages(['code' => ['Trop de tentatives. Réessayez dans 10 minutes.']]);
        }

        $result = $logins->verifyCode($email, $data['code']);
        if ($result === null) {
            RateLimiter::hit($key, EmailLogins::OTP_TTL);
            RateLimiter::hit($ipKey, EmailLogins::OTP_TTL);
            throw ValidationException::withMessages(['code' => ['Code incorrect ou expiré. Demandez un nouveau code.']]);
        }

        RateLimiter::clear($key);

        return $this->signedIn($result, $data['device_name']);
    }

    /** At most 3 codes or links per address and 10 per IP address every 10 minutes. */
    private function limitSending(Request $request, string $email): void
    {
        $emailKey = 'email-login-send:'.hash('sha256', $email);
        $ipKey = 'email-login-send-ip:'.hash('sha256', (string) $request->ip());

        if (RateLimiter::tooManyAttempts($emailKey, 3) || RateLimiter::tooManyAttempts($ipKey, 10)) {
            throw ValidationException::withMessages(['email' => ['Trop de demandes. Réessayez dans quelques minutes.']]);
        }

        RateLimiter::hit($emailKey, EmailLogins::OTP_TTL);
        RateLimiter::hit($ipKey, EmailLogins::OTP_TTL);
    }

    /**
     * The answer once the address is proven: the token of its account, or a ticket to create it.
     *
     * @param  array<string, mixed>  $result
     */
    private function signedIn(array $result, string $deviceName): JsonResponse
    {
        if (isset($result['registration_ticket'])) {
            return response()->json([
                'registration_required' => true,
                'registration_ticket' => $result['registration_ticket'],
                'created' => true,
            ]);
        }

        /** @var User $user */
        $user = $result['user'];

        return response()->json([
            'token' => (string) $user->createToken($deviceName)->plainTextToken,
            'user' => new UserResource($user),
            'created' => false,
            'needs_profile_setup' => $user->profiles()->first()?->registration_completed_at === null,
        ]);
    }

    /** Create the account and its one and only profile after e-mail verification. */
    public function completeRegistration(Request $request, EmailLogins $logins, SocialLogins $socialLogins, Accounts $accounts, AvatarCatalog $avatars, CoverCatalog $covers): JsonResponse
    {
        if (is_array($request->input('social_links'))) {
            $request->merge(['social_links' => SocialLinks::withoutRemoved($request->input('social_links'))]);
        }
        $data = $request->validate([
            'registration_ticket' => ['required', 'string', 'min:40', 'max:100'],
            'device_name' => ['required', 'string', 'max:100'],
            'name' => ['required', 'string', 'max:50'],
            'username' => ['required', 'string', 'min:3', 'max:30', 'regex:/^[a-zA-Z0-9_]+$/', Rule::notIn(Usernames::RESERVED), 'unique:users,username'],
            'bio' => ['nullable', 'string', 'max:160'],
            'avatar' => ['required', 'string', Rule::in($avatars->ids())],
            'cover' => ['required', 'string', Rule::in($covers->ids())],
            'social_links' => ['nullable', 'array:'.implode(',', array_keys(SocialLinks::NETWORKS))],
            'social_links.*' => ['nullable', 'string', 'max:200'],
        ]);

        $links = [];
        foreach (($data['social_links'] ?? []) as $network => $value) {
            if ($value !== null && ! SocialLinks::valid($network, $value)) {
                throw ValidationException::withMessages(['social_links.'.$network => ['Lien de réseau social invalide.']]);
            }
            $links[$network] = $value === null ? null : SocialLinks::normalize($network, $value);
        }

        $ticket = $logins->consumeRegistrationTicket($data['registration_ticket']);
        $socialIdentity = $ticket === null ? $socialLogins->consumeRegistrationTicket($data['registration_ticket']) : null;
        if ($ticket === null && $socialIdentity === null) {
            throw ValidationException::withMessages(['registration_ticket' => ['Cette inscription a expiré. Recommencez la vérification de votre adresse e-mail.']]);
        }

        $email = (string) ($ticket['email'] ?? $socialIdentity['email']);
        if (User::query()->whereRaw('lower(email) = ?', [mb_strtolower($email)])->exists()) {
            throw ValidationException::withMessages(['email' => ['Un compte existe déjà avec cette adresse. Connectez-vous.']]);
        }

        $user = $accounts->create($data['name'], $email, $data['username'], true, [
            'name' => $data['name'],
            'username' => mb_strtolower($data['username']),
            'bio' => $data['bio'] ?? null,
            'avatar' => $data['avatar'],
            'cover' => $data['cover'],
            'social_links' => $links,
        ]);

        if ($socialIdentity !== null) {
            SocialAccount::query()->create([
                'user_id' => $user->id,
                'provider' => $socialIdentity['provider'],
                'subject' => $socialIdentity['subject'],
                'email' => $email,
            ]);
        }

        return response()->json([
            'token' => (string) $user->createToken($data['device_name'])->plainTextToken,
            'user' => new UserResource($user),
            'created' => true,
            'needs_profile_setup' => false,
        ], 201);
    }

    /** The PKCE exchange that ends the change of an account's e-mail address (its link, then the app). */
    public function token(Request $request, EmailLogins $logins): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:100'],
            'code_verifier' => ['required', 'string', 'min:43', 'max:128'],
            'device_name' => ['required', 'string', 'max:100'],
        ]);
        $user = $logins->redeem($data['code'], $data['code_verifier']);
        if ($user === null) {
            throw ValidationException::withMessages(['code' => ['Ce lien a expiré. Demandez-en un nouveau.']]);
        }

        return response()->json([
            'token' => (string) $user->createToken($data['device_name'])->plainTextToken,
            'user' => new UserResource($user),
        ]);
    }
}
