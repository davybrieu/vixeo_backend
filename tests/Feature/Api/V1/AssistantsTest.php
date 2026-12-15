<?php

use App\Models\AssistantConnection;
use App\Models\Profile;
use App\Models\ProfileItem;
use App\Models\User;
use App\Services\Assistants\OAuthServer;
use App\Services\Social\Follows;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Api\V1\Catalog\TmdbFixtures as Tmdb;

/*
 * « Assistants IA » (docs/assistants-ia.md): the OAuth sign-in of an assistant, allowed in the app,
 * and the tools of the MCP server.
 */

beforeEach(function () {
    config([
        'vixeo.app_url' => 'https://vixeo.test',
        'services.tmdb.token' => 'test-token',
        'services.tmdb.api_key' => null,
        'services.tmdb.base_url' => 'https://api.themoviedb.org/3',
    ]);
    Http::preventStrayRequests();
    Http::fake(function (Request $request) {
        $url = $request->url();
        if (str_contains($url, '/3/search/movie')) {
            return Http::response(Tmdb::page([Tmdb::movie()]));
        }
        if (str_contains($url, '/3/search/tv')) {
            return Http::response(Tmdb::page([Tmdb::show()]));
        }
        if (str_contains($url, '/recommendations')) {
            return Http::response(Tmdb::page([Tmdb::movie(807, ['title' => 'Seven']), Tmdb::movie(550)]));
        }
        if (str_contains($url, '/3/tv/1399/season/1')) {
            return Http::response(['name' => 'Saison 1', 'episodes' => [
                ['episode_number' => 1, 'name' => 'L\'hiver vient', 'air_date' => '2011-04-17', 'runtime' => 62],
                ['episode_number' => 2, 'name' => 'La route royale', 'air_date' => '2011-04-24', 'runtime' => 56],
                ['episode_number' => 3, 'name' => 'Lord Snow', 'air_date' => '2099-01-01', 'runtime' => 58],
            ]]);
        }
        if (str_contains($url, '/watch/providers')) {
            return Http::response(['results' => ['FR' => ['flatrate' => [['provider_id' => 8, 'provider_name' => 'Netflix']]]]]);
        }
        if (preg_match('#/3/movie/(\d+)\?#', $url, $m) === 1) {
            return Http::response(Tmdb::movieDetails());
        }
        if (preg_match('#/3/tv/(\d+)\?#', $url, $m) === 1) {
            return Http::response([...Tmdb::showDetails(), 'last_episode_to_air' => ['season_number' => 1, 'episode_number' => 10]]);
        }

        return Http::response(['results' => []]);
    });
});

function assistant_member(string $username, array $attributes = []): Profile
{
    return Profile::factory()->for(User::factory())->create(['username' => $username, ...$attributes]);
}

/** Registers an assistant, signs [member] in through the app, and returns its tokens. */
function assistant_connect(Profile $member, string $name = 'Claude'): array
{
    $client = test()->postJson('/oauth/register', [
        'client_name' => $name,
        'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback'],
    ])->assertCreated()->json();

    $verifier = str_repeat('v', 64);
    $authorize = test()->get('/oauth/authorize?'.http_build_query([
        'response_type' => 'code',
        'client_id' => $client['client_id'],
        'redirect_uri' => 'https://claude.ai/api/mcp/auth_callback',
        'code_challenge' => OAuthServer::challenge($verifier),
        'code_challenge_method' => 'S256',
        'state' => 'xyz',
        'scope' => 'vixeo',
    ]))->assertRedirect();
    $location = $authorize->headers->get('Location');
    expect($location)->toStartWith('https://vixeo.test/assistants/authorize?request=');
    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

    Sanctum::actingAs($member->user);
    test()->postJson('/api/v1/assistants/authorizations/lookup', ['request' => $query['request']])
        ->assertOk()
        ->assertJsonPath('data.client_name', $name)
        ->assertJsonPath('data.redirect_host', 'claude.ai');
    $redirect = test()->postJson('/api/v1/assistants/authorizations/approve', ['request' => $query['request']])
        ->assertOk()->json('data.redirect_url');
    expect($redirect)->toStartWith('https://claude.ai/api/mcp/auth_callback?code=');
    parse_str((string) parse_url($redirect, PHP_URL_QUERY), $back);
    expect($back['state'])->toBe('xyz')->and($back['iss'])->toBe('https://api.vixeo.test');
    app('auth')->forgetGuards();

    return test()->post('/oauth/token', [
        'grant_type' => 'authorization_code',
        'code' => $back['code'],
        'redirect_uri' => 'https://claude.ai/api/mcp/auth_callback',
        'client_id' => $client['client_id'],
        'code_verifier' => $verifier,
    ])->assertOk()->json() + ['client_id' => $client['client_id'], 'code' => $back['code'], 'verifier' => $verifier];
}

function mcp(string $token, string $method, array $params = [], int $id = 1)
{
    return test()->withToken($token)->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => $params]);
}

/** Calls a tool and returns its data (structuredContent). */
function mcp_tool(string $token, string $name, array $arguments = []): array
{
    $result = mcp($token, 'tools/call', ['name' => $name, 'arguments' => $arguments])->assertOk()->json('result');
    expect($result['isError'])->toBeFalse($result['content'][0]['text'] ?? '');

    return $result['structuredContent'];
}

it('says where to sign in, as MCP asks (RFC 9728 and 8414)', function () {
    $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize'])
        ->assertUnauthorized()
        ->assertHeader('WWW-Authenticate', 'Bearer resource_metadata="https://api.vixeo.test/.well-known/oauth-protected-resource", scope="vixeo"');

    $this->getJson('/.well-known/oauth-protected-resource')->assertOk()
        ->assertJsonPath('resource', 'https://api.vixeo.test/mcp')
        ->assertJsonPath('authorization_servers', ['https://api.vixeo.test']);
    $this->getJson('/.well-known/oauth-protected-resource/mcp')->assertOk();
    $this->getJson('/.well-known/oauth-authorization-server')->assertOk()
        ->assertJsonPath('issuer', 'https://api.vixeo.test')
        ->assertJsonPath('authorization_endpoint', 'https://api.vixeo.test/oauth/authorize')
        ->assertJsonPath('registration_endpoint', 'https://api.vixeo.test/oauth/register')
        ->assertJsonPath('code_challenge_methods_supported', ['S256'])
        ->assertJsonPath('token_endpoint_auth_methods_supported', ['none']);

    $this->getJson('/mcp')->assertStatus(405)->assertHeader('Allow', 'POST');
});

it('names the API host it was called on, never APP_URL (www.vixeo.app in production)', function () {
    config(['app.url' => 'https://www.vixeo.test']);

    $this->getJson('https://api.vixeo.test/.well-known/oauth-protected-resource')->assertOk()
        ->assertJsonPath('resource', 'https://api.vixeo.test/mcp')
        ->assertJsonPath('authorization_servers', ['https://api.vixeo.test']);
    $this->getJson('https://api.vixeo.test/.well-known/oauth-authorization-server')->assertOk()
        ->assertJsonPath('issuer', 'https://api.vixeo.test')
        ->assertJsonPath('registration_endpoint', 'https://api.vixeo.test/oauth/register')
        ->assertJsonPath('token_endpoint', 'https://api.vixeo.test/oauth/token');
    $this->postJson('https://api.vixeo.test/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize'])
        ->assertUnauthorized()
        ->assertHeader('WWW-Authenticate', 'Bearer resource_metadata="https://api.vixeo.test/.well-known/oauth-protected-resource", scope="vixeo"');
});

it('connects an assistant once the member allows it in the app, then refreshes and disconnects it', function () {
    $lea = assistant_member('lea');
    $tokens = assistant_connect($lea);
    expect($tokens['token_type'])->toBe('Bearer')
        ->and($tokens['access_token'])->toStartWith('vxa_')
        ->and($tokens['refresh_token'])->toStartWith('vxr_')
        ->and($tokens['expires_in'])->toBe(OAuthServer::ACCESS_TTL_SECONDS);

    // Tokens are kept hashed only.
    $connection = AssistantConnection::sole();
    expect($connection->access_token_hash)->toBe(hash('sha256', $tokens['access_token']))
        ->and($connection->user_id)->toBe($lea->id);

    // The code works once.
    $this->post('/oauth/token', [
        'grant_type' => 'authorization_code', 'code' => $tokens['code'], 'client_id' => $tokens['client_id'],
        'redirect_uri' => 'https://claude.ai/api/mcp/auth_callback', 'code_verifier' => $tokens['verifier'],
    ])->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

    $init = mcp($tokens['access_token'], 'initialize', ['protocolVersion' => '2025-06-18', 'capabilities' => (object) [], 'clientInfo' => ['name' => 'claude', 'version' => '1']])
        ->assertOk()->json('result');
    expect($init['protocolVersion'])->toBe('2025-06-18')
        ->and($init['serverInfo']['name'])->toBe('vixeo')
        ->and($init['capabilities'])->toHaveKey('tools');
    $this->withToken($tokens['access_token'])->postJson('/mcp', ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'])->assertStatus(202);

    $tools = mcp($tokens['access_token'], 'tools/list')->assertOk()->json('result.tools');
    expect(array_column($tools, 'name'))->toContain('search_titles', 'get_recommendations', 'mark_watched', 'get_member');
    mcp($tokens['access_token'], 'resources/read')->assertOk()->assertJsonPath('error.code', -32601);

    // The app lists it; the refresh token gives new tokens, the old ones stop working.
    Sanctum::actingAs($lea->user);
    $this->getJson('/api/v1/me/assistants')->assertOk()->assertJsonPath('data.0.name', 'Claude');
    app('auth')->forgetGuards();
    $refreshed = $this->post('/oauth/token', ['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token'], 'client_id' => $tokens['client_id']])
        ->assertOk()->json();
    mcp($tokens['access_token'], 'ping')->assertUnauthorized();
    mcp($refreshed['access_token'], 'ping')->assertOk()->assertJsonPath('result', []);
    $this->post('/oauth/token', ['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token']])
        ->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

    // Disconnected from the app: at once.
    Sanctum::actingAs($lea->user);
    $this->deleteJson('/api/v1/me/assistants/'.AssistantConnection::sole()->id)->assertNoContent();
    app('auth')->forgetGuards();
    mcp($refreshed['access_token'], 'ping')->assertUnauthorized();
});

it('refuses a wrong PKCE verifier, an unsafe redirect and a refused request', function () {
    $this->postJson('/oauth/register', ['redirect_uris' => ['javascript:alert(1)']])
        ->assertStatus(400)->assertJsonPath('error', 'invalid_redirect_uri');
    $this->postJson('/oauth/register', ['redirect_uris' => ['http://evil.example/cb']])->assertStatus(400);
    $client = $this->postJson('/oauth/register', ['redirect_uris' => ['http://127.0.0.1:6274/cb']])->assertCreated()->json();
    expect($client['client_name'])->toBe('Assistant IA')->and($client['token_endpoint_auth_method'])->toBe('none');

    // Unknown redirect: no redirection at all.
    $this->get('/oauth/authorize?'.http_build_query(['response_type' => 'code', 'client_id' => $client['client_id'], 'redirect_uri' => 'https://evil.example/cb']))
        ->assertStatus(400)->assertJsonPath('error', 'invalid_request');
    // No PKCE: back to the assistant with the error.
    $this->get('/oauth/authorize?'.http_build_query(['response_type' => 'code', 'client_id' => $client['client_id'], 'redirect_uri' => 'http://127.0.0.1:6274/cb', 'state' => 's']))
        ->assertRedirect('http://127.0.0.1:6274/cb?error=invalid_request&error_description=PKCE%20with%20code_challenge_method%3DS256%20is%20required.&state=s');

    $lea = assistant_member('lea');
    $start = fn () => $this->get('/oauth/authorize?'.http_build_query([
        'response_type' => 'code', 'client_id' => $client['client_id'], 'redirect_uri' => 'http://127.0.0.1:6274/cb',
        'code_challenge' => OAuthServer::challenge('right-verifier-right-verifier-right-verifier'), 'code_challenge_method' => 'S256', 'state' => 's',
    ]))->headers->get('Location');
    parse_str((string) parse_url($start(), PHP_URL_QUERY), $query);
    Sanctum::actingAs($lea->user);
    $this->postJson('/api/v1/assistants/authorizations/deny', ['request' => $query['request']])->assertOk()
        ->assertJsonPath('data.redirect_url', 'http://127.0.0.1:6274/cb?error=access_denied&error_description=The%20member%20refused.&state=s');
    $this->postJson('/api/v1/assistants/authorizations/approve', ['request' => $query['request']])
        ->assertStatus(410)->assertJsonPath('message', 'Cette demande a expiré. Recommencez depuis votre assistant.');

    parse_str((string) parse_url($start(), PHP_URL_QUERY), $query);
    $redirect = $this->postJson('/api/v1/assistants/authorizations/approve', ['request' => $query['request']])->json('data.redirect_url');
    parse_str((string) parse_url($redirect, PHP_URL_QUERY), $back);
    app('auth')->forgetGuards();
    $this->post('/oauth/token', [
        'grant_type' => 'authorization_code', 'code' => $back['code'], 'client_id' => $client['client_id'],
        'redirect_uri' => 'http://127.0.0.1:6274/cb', 'code_verifier' => 'wrong-verifier-wrong-verifier-wrong-verifier',
    ])->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
    expect(AssistantConnection::count())->toBe(0);

    // The app's routes need an account.
    $this->postJson('/api/v1/assistants/authorizations/lookup', ['request' => 'x'])->assertUnauthorized();
});

it('reads and changes the library through the tools, in the words of the apps', function () {
    $lea = assistant_member('lea');
    $token = assistant_connect($lea)['access_token'];

    $search = mcp_tool($token, 'search_titles', ['query' => 'fight club', 'type' => 'movie']);
    expect($search['results'][0])->toMatchArray(['type' => 'movie', 'id' => 550, 'title' => 'Fight Club', 'year' => 1999]);

    expect(mcp_tool($token, 'set_watchlist', ['type' => 'movie', 'id' => 550]))->toMatchArray(['done' => true, 'in_watchlist' => true]);
    expect(mcp_tool($token, 'get_my_library', ['collection' => 'watchlist'])['titles'][0])
        ->toMatchArray(['type' => 'movie', 'id' => 550, 'title' => 'Fight Club', 'year' => 1999]);

    mcp_tool($token, 'mark_watched', ['type' => 'movie', 'id' => 550]);
    mcp_tool($token, 'set_liked', ['type' => 'film', 'id' => 550]);
    $title = mcp_tool($token, 'get_title', ['type' => 'movie', 'id' => 550]);
    expect($title['me'])->toBe(['in_watchlist' => true, 'watched' => true, 'liked' => true, 'my_rating_out_of_5' => null])
        ->and($title['runtime_minutes'])->toBe(139)
        ->and($title['genres'])->toBe(['Drame']);
    // Written by ProfileSync, as from the apps: the item has its display snapshot.
    expect(ProfileItem::where('item_id', 'movie:550')->sole())
        ->is_watched->toBeTrue()->poster_url->toBe('https://image.tmdb.org/t/p/w342/poster.jpg');

    // A season: its aired episodes only; then an episode and the ones before.
    expect(mcp_tool($token, 'mark_watched', ['type' => 'tv', 'id' => 1399, 'season' => 1])['episodes_marked'])->toBe(2);
    $season = mcp_tool($token, 'get_season', ['tv_id' => 1399, 'season' => 1]);
    expect(array_column($season['episodes'], 'watched'))->toBe([true, true, false]);
    expect(mcp_tool($token, 'mark_watched', ['type' => 'tv', 'id' => 1399, 'season' => 1, 'episode' => 5, 'include_previous' => true])['episodes_marked'])->toBe(5);
    expect(ProfileItem::where('parent_item_id', 'tv:1399')->where('is_watched', true)->count())->toBe(5);

    $progress = mcp_tool($token, 'get_shows_in_progress');
    expect($progress['shows'][0])->toMatchArray([
        'id' => 1399, 'title' => 'Game of Thrones', 'watched_episodes' => 5, 'aired_episodes' => 10,
        'remaining_episodes' => 5, 'next_episode' => ['season' => 1, 'episode' => 6],
    ]);

    $providers = mcp_tool($token, 'get_watch_providers', ['type' => 'tv', 'id' => 1399]);
    expect($providers['subscription'])->toBe(['Netflix'])->and($providers['country'])->toBe('FR');

    // Recommendations leave out what was watched.
    $recommendations = mcp_tool($token, 'get_recommendations', ['type' => 'movie']);
    expect(array_column($recommendations['titles'], 'id'))->toBe([807])
        ->and($recommendations['titles'][0]['because_of'])->toBe(['Fight Club']);

    // A mistake of the assistant is told to it.
    $error = mcp($token, 'tools/call', ['name' => 'get_title', 'arguments' => ['type' => 'book', 'id' => 1]])->json('result');
    expect($error['isError'])->toBeTrue()->and($error['content'][0]['text'])->toContain('"movie" or "tv"');
    mcp($token, 'tools/call', ['name' => 'delete_account'])->assertJsonPath('error.code', -32602);
});

it('shows another member only as the app does: public, or private to accepted followers', function () {
    $lea = assistant_member('lea');
    $max = assistant_member('max', ['is_private' => true]);
    $sam = assistant_member('sam');
    ProfileItem::factory()->for($sam, 'profile')->create([
        'source' => 'tmdb', 'item_id' => 'movie:550', 'type' => 'movie', 'title' => 'Fight Club', 'year' => 1999,
        'is_liked' => true, 'liked_at' => now(), 'is_watched' => true, 'watched_at' => now(),
    ]);
    $token = assistant_connect($lea)['access_token'];

    $sam = mcp_tool($token, 'get_member', ['username' => '@sam']);
    expect($sam['liked'][0])->toBe(['type' => 'movie', 'id' => 550, 'title' => 'Fight Club', 'year' => 1999])
        ->and($sam['watched_count'])->toBe(1);

    $private = mcp($token, 'tools/call', ['name' => 'get_member', 'arguments' => ['username' => 'max']])->json('result');
    expect($private['isError'])->toBeTrue()->and($private['content'][0]['text'])->toContain('private account');

    app(Follows::class)->follow($lea, $max);
    app(Follows::class)->accept($max, $lea);
    expect(mcp_tool($token, 'get_member', ['username' => 'max'])['username'])->toBe('max');

    // Together: neither has watched it.
    $together = mcp_tool($token, 'get_recommendations', ['with_username' => 'sam']);
    expect(array_column($together['titles'], 'id'))->not->toContain(550);
});
