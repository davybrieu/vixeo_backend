<?php

use App\Models\User;
use App\Notifications\EmailChangeLink;
use App\Services\SocialLogin\SocialLogins;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;

const AUTH_VERIFIER = 'a123456789012345678901234567890123456789012';

/** Asks for a new address of [$user] and follows the e-mailed link: the PKCE code it gives the app. */
function emailChangeCode(User $user, string $email = 'nouveau@example.com'): string
{
    test()->withToken($user->createToken('Pixel')->plainTextToken)->postJson('/api/v1/me/email', [
        'email' => $email,
        'redirect_uri' => SocialLogins::APP_REDIRECT,
        'code_challenge' => SocialLogins::challenge(AUTH_VERIFIER),
    ])->assertOk();
    app('auth')->forgetGuards();

    $url = null;
    Notification::assertSentTo($user, EmailChangeLink::class, function (EmailChangeLink $notification) use (&$url) {
        $url = $notification->url;

        return true;
    });
    $path = (string) parse_url((string) $url, PHP_URL_PATH);
    $query = (string) parse_url((string) $url, PHP_URL_QUERY);
    $response = test()->get($path.'?'.$query);
    expect($response->status())->toBe(303);
    parse_str((string) parse_url((string) $response->headers->get('Location'), PHP_URL_QUERY), $callback);

    return (string) ($callback['code'] ?? '');
}

beforeEach(fn () => Notification::fake());

it('does not expose the legacy registration endpoint', function () {
    $payload = ['email' => 'davy@example.com', 'name' => 'Davy', 'username' => 'davy'];

    $this->postJson('/api/v1/auth/register', $payload)->assertNotFound();
    expect(User::where('email', 'davy@example.com')->exists())->toBeFalse();
});

it('does not validate or create accounts through the legacy registration endpoint', function () {
    $payload = ['email' => 'taken@example.com', 'name' => '', 'username' => 'x'];
    User::factory()->create(['email' => 'taken@example.com']);

    $this->postJson('/api/v1/auth/register', $payload)->assertNotFound();
});

it('no longer signs in with an e-mailed link: the app sends a code', function () {
    User::factory()->create(['email' => 'davy@example.com']);
    $this->postJson('/api/v1/auth/email/link', [
        'email' => 'davy@example.com', 'redirect_uri' => SocialLogins::APP_REDIRECT, 'code_challenge' => str_repeat('a', 43),
    ])->assertNotFound();
    Notification::assertNothingSent();
});

it('lets the link of an e-mail change be used only once', function () {
    $user = User::factory()->create(['email' => 'davy@example.com']);
    $code = emailChangeCode($user);
    $exchange = ['code' => $code, 'code_verifier' => AUTH_VERIFIER, 'device_name' => 'Pixel'];

    $this->postJson('/api/v1/auth/email/token', $exchange)->assertOk()->assertJsonPath('user.email', 'nouveau@example.com');
    $this->postJson('/api/v1/auth/email/token', $exchange)->assertUnprocessable()->assertJsonValidationErrors('code');
});

it('rejects a wrong PKCE verifier', function () {
    $user = User::factory()->create(['email' => 'davy@example.com']);
    $code = emailChangeCode($user);
    $this->postJson('/api/v1/auth/email/token', [
        'code' => $code,
        'code_verifier' => str_repeat('z', 43),
        'device_name' => 'Pixel',
    ])->assertUnprocessable()->assertJsonValidationErrors('code');
});

it('returns the authenticated user and protects personal endpoints', function () {
    $user = User::factory()->create();
    Sanctum::actingAs($user);
    $this->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.id', $user->id);
    $this->getJson('/api/v1/profiles')->assertOk();
});

it('revokes the current token on logout', function () {
    $user = User::factory()->create();
    $token = $user->createToken('test')->plainTextToken;
    $this->withToken($token)->postJson('/api/v1/auth/logout')->assertNoContent();
    expect($user->tokens()->count())->toBe(0);
});
