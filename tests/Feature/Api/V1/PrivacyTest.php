<?php

use App\Models\MessageBlock;
use App\Models\Profile;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

/*
 * « Confidentialité » of the settings (docs/social.md): search engines, a phone number verified
 * by SMS, and the members found among the contacts of the phone.
 */

beforeEach(function () {
    config([
        'services.sms.driver' => 'twilio',
        'services.sms.countries' => 'FR,BE',
        'services.sms.daily_limit' => 100,
        'services.twilio.sid' => 'AC123',
        'services.twilio.token' => 'secret',
        'services.twilio.from' => 'Vixeo',
        'services.twilio.messaging_service' => null,
        'services.twilio.base_url' => 'https://api.twilio.com/2010-04-01',
    ]);
    Http::preventStrayRequests();
    Http::fake(['api.twilio.com/*' => Http::response(['sid' => 'SM1', 'status' => 'queued'], 201)]);
});

function privacyMember(string $username, array $attributes = []): Profile
{
    return Profile::factory()->for(User::factory())->create(['username' => $username, ...$attributes]);
}

function actAsPrivacyMember(Profile $profile): mixed
{
    Sanctum::actingAs($profile->user);

    return test();
}

/** The code of the last SMS sent through Twilio. */
function lastSmsCode(): string
{
    $sent = Http::recorded(fn (Request $request) => str_contains($request->url(), 'api.twilio.com'))->last();
    expect($sent)->not->toBeNull();
    preg_match('/(\d{6})/', (string) $sent[0]['Body'], $m);

    return $m[1];
}

it('saves the privacy settings, on by default, and says whether search engines may index a page', function () {
    $me = privacyMember('lea');
    $other = privacyMember('max');

    actAsPrivacyMember($me)->getJson("/api/v1/profiles/{$me->id}")->assertOk()
        ->assertJsonPath('data.show_in_search_engines', true)
        ->assertJsonPath('data.discoverable_by_contacts', true);
    actAsPrivacyMember($other)->getJson('/api/v1/social/profiles/lea')->assertOk()->assertJsonPath('data.indexable', true);

    actAsPrivacyMember($me)->putJson("/api/v1/profiles/{$me->id}", ['show_in_search_engines' => false, 'discoverable_by_contacts' => false])
        ->assertOk()
        ->assertJsonPath('data.show_in_search_engines', false)
        ->assertJsonPath('data.discoverable_by_contacts', false);
    actAsPrivacyMember($other)->getJson('/api/v1/social/profiles/lea')->assertJsonPath('data.indexable', false);

    // A private account is never indexed.
    actAsPrivacyMember($me)->putJson("/api/v1/profiles/{$me->id}", ['show_in_search_engines' => true, 'is_private' => true])->assertOk();
    actAsPrivacyMember($other)->getJson('/api/v1/social/profiles/lea')->assertJsonPath('data.indexable', false);
});

it('keeps the hash of the address, as the apps hash their contacts', function () {
    $user = User::factory()->create(['email' => ' Lea@Example.com']);
    expect($user->fresh()->email_hash)->toBe(hash('sha256', 'lea@example.com'));

    $user->forceFill(['email' => 'new@example.com'])->save();
    expect($user->fresh()->email_hash)->toBe(hash('sha256', 'new@example.com'));
});

it('verifies a phone number by SMS', function () {
    $me = privacyMember('lea');

    actAsPrivacyMember($me)->getJson('/api/v1/me/phone')->assertOk()
        ->assertJsonPath('data.phone', null)
        ->assertJsonPath('data.available', true)
        ->assertJsonPath('data.countries.0.code', 'FR')
        ->assertJsonPath('data.countries.0.calling_code', '33')
        ->assertJsonPath('data.countries.1.code', 'BE');

    actAsPrivacyMember($me)->postJson('/api/v1/me/phone', ['phone' => '06 12 34 56 78', 'country' => 'FR'])->assertOk()
        ->assertJsonPath('data.phone', '+33612345678')
        ->assertJsonPath('data.display', '+33 6 12 34 56 78')
        ->assertJsonPath('message', 'Un code a été envoyé au +33 6 12 34 56 78.');
    Http::assertSent(fn (Request $request) => $request->url() === 'https://api.twilio.com/2010-04-01/Accounts/AC123/Messages.json'
        && $request['To'] === '+33612345678' && $request['From'] === 'Vixeo'
        && str_starts_with((string) $request['Body'], 'Votre code Vixeo : '));
    $code = lastSmsCode();

    actAsPrivacyMember($me)->postJson('/api/v1/me/phone/verify', ['code' => $code === '000000' ? '000001' : '000000'])
        ->assertStatus(422)->assertJsonPath('errors.code.0', 'Ce code n’est pas le bon.');
    actAsPrivacyMember($me)->postJson('/api/v1/me/phone/verify', ['code' => $code])->assertOk()
        ->assertJsonPath('data.phone', '+33612345678')
        ->assertJsonPath('message', 'Votre numéro de téléphone est vérifié.');

    $user = User::query()->find($me->id);
    expect($user->phone)->toBe('+33612345678')
        ->and($user->phone_hash)->toBe(hash('sha256', '+33612345678'))
        ->and($user->phone_verified_at)->not->toBeNull()
        // Encrypted in the database.
        ->and(DB::table('users')->where('id', $me->id)->value('phone'))->not->toContain('612345678');

    // The code works once.
    actAsPrivacyMember($me)->postJson('/api/v1/me/phone/verify', ['code' => $code])->assertStatus(422);

    actAsPrivacyMember($me)->deleteJson('/api/v1/me/phone')->assertOk()->assertJsonPath('data.phone', null);
    expect(User::query()->find($me->id)->phone_hash)->toBeNull();
});

it('refuses numbers that are not ones, landlines, countries not served and numbers of another account', function () {
    $me = privacyMember('lea');
    privacyMember('max')->user->forceFill(['phone' => '+33698765432', 'phone_hash' => hash('sha256', '+33698765432'), 'phone_verified_at' => now()])->save();

    actAsPrivacyMember($me)->postJson('/api/v1/me/phone', ['phone' => '12', 'country' => 'FR'])
        ->assertStatus(422)->assertJsonPath('errors.phone.0', 'Ce numéro de téléphone n’est pas valide.');
    actAsPrivacyMember($me)->postJson('/api/v1/me/phone', ['phone' => '01 23 45 67 89', 'country' => 'FR'])->assertStatus(422);
    actAsPrivacyMember($me)->postJson('/api/v1/me/phone', ['phone' => '+1 415 555 0100'])->assertStatus(422);
    actAsPrivacyMember($me)->postJson('/api/v1/me/phone', ['phone' => '0033 6 98 76 54 32'])
        ->assertStatus(422)->assertJsonPath('errors.phone.0', 'Ce numéro est déjà utilisé par un autre compte.');
    // A Belgian mobile, national.
    actAsPrivacyMember($me)->postJson('/api/v1/me/phone', ['phone' => '0470 12 34 56', 'country' => 'BE'])
        ->assertOk()->assertJsonPath('data.phone', '+32470123456');
    Http::assertSentCount(1);
});

it('sends 5 codes an hour at most to an account, and nothing without SMS', function () {
    $me = privacyMember('lea');
    foreach (range(1, 5) as $i) {
        actAsPrivacyMember($me)->postJson('/api/v1/me/phone', ['phone' => "+3361234567{$i}"])->assertOk();
    }
    actAsPrivacyMember($me)->postJson('/api/v1/me/phone', ['phone' => '+33612345679'])
        ->assertStatus(429)->assertJsonPath('message', 'Trop de codes ont été envoyés. Réessayez plus tard.');

    config(['services.sms.driver' => null]);
    actAsPrivacyMember($me)->getJson('/api/v1/me/phone')->assertJsonPath('data.available', false);
    actAsPrivacyMember(privacyMember('max'))->postJson('/api/v1/me/phone', ['phone' => '+33611111111'])
        ->assertStatus(503)->assertJsonPath('message', 'La vérification par SMS n’est pas encore disponible.');
});

it('finds the members among the contacts: by address or verified number, if they let their friends', function () {
    $me = privacyMember('moi');
    $byEmail = privacyMember('lea', ['name' => 'Léa']);
    $byEmail->user->forceFill(['email' => 'lea@example.com'])->save();
    $byPhone = privacyMember('max', ['name' => 'Max']);
    $byPhone->user->forceFill(['phone' => '+33600000001', 'phone_hash' => hash('sha256', '+33600000001'), 'phone_verified_at' => now()])->save();
    $hidden = privacyMember('zoe', ['discoverable_by_contacts' => false]);
    $hidden->user->forceFill(['email' => 'zoe@example.com'])->save();
    $blocked = privacyMember('tom');
    $blocked->user->forceFill(['email' => 'tom@example.com'])->save();
    MessageBlock::query()->create(['blocker_profile_id' => $blocked->id, 'blocked_profile_id' => $me->id]);
    // A number not verified is not found.
    $unverified = privacyMember('ana');
    $unverified->user->forceFill(['phone_hash' => hash('sha256', '+33600000002')])->save();
    DB::table('profile_follows')->insert([
        'follower_profile_id' => $me->id, 'followed_profile_id' => $byPhone->id,
        'accepted_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ]);

    $hashes = array_map(fn (string $value) => hash('sha256', $value), [
        'lea@example.com', '+33600000001', 'zoe@example.com', 'tom@example.com', '+33600000002',
        mb_strtolower((string) $me->user->email), 'nobody@example.com',
    ]);
    actAsPrivacyMember($me)->postJson('/api/v1/social/contacts/match', ['hashes' => $hashes])->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.username', 'lea')
        ->assertJsonPath('data.0.follow_status', 'none')
        ->assertJsonPath('data.1.username', 'max')
        ->assertJsonPath('data.1.follow_status', 'following');

    actAsPrivacyMember($me)->postJson('/api/v1/social/contacts/match', ['hashes' => ['not-a-hash']])->assertStatus(422);
    actAsPrivacyMember($me)->postJson('/api/v1/social/contacts/match', ['hashes' => array_fill(0, 1001, $hashes[0])])->assertStatus(422);
});
