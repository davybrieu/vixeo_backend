<?php

use App\Models\User;
use App\Notifications\EmailLoginLink;
use App\Services\AvatarCatalog;
use App\Services\CoverCatalog;
use App\Services\SocialLogin\SocialLogins;
use Illuminate\Support\Facades\Notification;

beforeEach(fn () => Notification::fake());

/** A PKCE secret of the device and its S256 challenge. */
function linkPkce(): array
{
    $verifier = str_repeat('v', 60);

    return [$verifier, SocialLogins::challenge($verifier)];
}

/** The URL of the last link e-mailed. */
function sentLink(): string
{
    $url = null;
    Notification::assertSentOnDemand(EmailLoginLink::class, function (EmailLoginLink $notification) use (&$url) {
        $url = $notification->url;

        return true;
    });

    return $url;
}

function tokenOf(string $url): string
{
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

    return $query['token'];
}

it('signs an existing account in with the link, on the device that asked for it', function () {
    $user = User::factory()->create(['email' => 'camille@example.com']);
    [$verifier, $challenge] = linkPkce();

    $this->postJson('/api/v1/auth/email/link', ['email' => 'Camille@example.com', 'code_challenge' => $challenge])
        ->assertOk()
        ->assertJsonPath('expires_in_seconds', 900);

    $url = sentLink();
    expect($url)->toStartWith(config('vixeo.app_url').'/auth/email?token=');

    $this->postJson('/api/v1/auth/email/link/verify', [
        'token' => tokenOf($url),
        'code_verifier' => $verifier,
        'device_name' => 'Pixel 8',
    ])->assertOk()
        ->assertJsonPath('created', false)
        ->assertJsonPath('user.id', $user->id)
        ->assertJsonStructure(['token', 'user', 'needs_profile_setup']);

    // Once only.
    $this->postJson('/api/v1/auth/email/link/verify', [
        'token' => tokenOf($url),
        'code_verifier' => $verifier,
        'device_name' => 'Pixel 8',
    ])->assertUnprocessable()->assertJsonValidationErrors('token');
});

it('refuses the link on another device and keeps it for the right one', function () {
    User::factory()->create(['email' => 'camille@example.com']);
    [$verifier, $challenge] = linkPkce();
    $this->postJson('/api/v1/auth/email/link', ['email' => 'camille@example.com', 'code_challenge' => $challenge])->assertOk();
    $token = tokenOf(sentLink());

    $this->postJson('/api/v1/auth/email/link/verify', [
        'token' => $token,
        'code_verifier' => str_repeat('x', 60),
        'device_name' => 'Ordinateur',
    ])->assertUnprocessable()
        ->assertJsonPath('errors.token.0', 'Ouvrez ce lien sur l’appareil où vous avez demandé la connexion.');

    $this->postJson('/api/v1/auth/email/link/verify', [
        'token' => $token,
        'code_verifier' => $verifier,
        'device_name' => 'Pixel 8',
    ])->assertOk()->assertJsonStructure(['token']);
});

it('creates no account before the profile, like the code', function () {
    [$verifier, $challenge] = linkPkce();
    $this->postJson('/api/v1/auth/email/link', ['email' => 'nouveau@example.com', 'code_challenge' => $challenge])->assertOk();

    $verification = $this->postJson('/api/v1/auth/email/link/verify', [
        'token' => tokenOf(sentLink()),
        'code_verifier' => $verifier,
        'device_name' => 'Pixel 8',
    ])->assertOk()
        ->assertJsonPath('registration_required', true)
        ->assertJsonStructure(['registration_ticket']);

    expect(User::query()->where('email', 'nouveau@example.com')->exists())->toBeFalse();

    $this->postJson('/api/v1/auth/register/profile', [
        'registration_ticket' => $verification->json('registration_ticket'),
        'device_name' => 'Pixel 8',
        'name' => 'Nouveau',
        'username' => 'nouveau_membre',
        'avatar' => app(AvatarCatalog::class)->ids()[0],
        'cover' => app(CoverCatalog::class)->ids()[0],
    ])->assertCreated();

    expect(User::query()->where('email', 'nouveau@example.com')->first()->email_verified_at)->not->toBeNull();
});

it('expires the link after fifteen minutes', function () {
    User::factory()->create(['email' => 'camille@example.com']);
    [$verifier, $challenge] = linkPkce();
    $this->postJson('/api/v1/auth/email/link', ['email' => 'camille@example.com', 'code_challenge' => $challenge])->assertOk();
    $token = tokenOf(sentLink());

    $this->travel(16)->minutes();

    $this->postJson('/api/v1/auth/email/link/verify', [
        'token' => $token,
        'code_verifier' => $verifier,
        'device_name' => 'Pixel 8',
    ])->assertUnprocessable()->assertJsonValidationErrors('token');
});

it('sends the browser to the app on Windows, through the API', function () {
    User::factory()->create(['email' => 'camille@example.com']);
    [, $challenge] = linkPkce();

    $this->postJson('/api/v1/auth/email/link', [
        'email' => 'camille@example.com',
        'code_challenge' => $challenge,
        'redirect_uri' => 'http://127.0.0.1:53124/auth',
    ])->assertOk();

    $url = sentLink();
    expect($url)->toStartWith(route('v1.auth.email.open'));

    $this->get($url)
        ->assertStatus(303)
        ->assertHeader('Location', 'http://127.0.0.1:53124/auth?token='.tokenOf($url));

    $this->get(route('v1.auth.email.open', ['token' => 'nope']))->assertStatus(410);
});

it('only goes back to the app on the device itself', function () {
    [, $challenge] = linkPkce();

    foreach (['https://evil.example/auth', 'app.vixeo://auth', 'http://127.0.0.1:80/auth'] as $redirect) {
        $this->postJson('/api/v1/auth/email/link', [
            'email' => 'camille@example.com',
            'code_challenge' => $challenge,
            'redirect_uri' => $redirect,
        ])->assertUnprocessable()->assertJsonValidationErrors('redirect_uri');
    }

    Notification::assertNothingSent();
});

it('shares the limit of the codes: three per address in ten minutes', function () {
    [, $challenge] = linkPkce();
    for ($i = 0; $i < 3; $i++) {
        $this->postJson('/api/v1/auth/email/link', ['email' => 'camille@example.com', 'code_challenge' => $challenge])->assertOk();
    }

    $this->postJson('/api/v1/auth/email/code', ['email' => 'camille@example.com'])
        ->assertUnprocessable()->assertJsonValidationErrors('email');
});

it('never confirms a change of address with a sign-in link', function () {
    User::factory()->create(['email' => 'camille@example.com']);
    [, $challenge] = linkPkce();
    $this->postJson('/api/v1/auth/email/link', ['email' => 'camille@example.com', 'code_challenge' => $challenge])->assertOk();

    $this->get(route('v1.auth.email.consume', ['token' => tokenOf(sentLink())]))->assertStatus(410);
});
