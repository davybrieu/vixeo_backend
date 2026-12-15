<?php

namespace App\Services\Assistants;

use App\Models\AssistantConnection;
use App\Models\OAuthClient;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * The OAuth 2.1 authorization server of the AI assistants (docs/assistants-ia.md), as MCP asks:
 * dynamic client registration (RFC 7591), authorization code with PKCE S256 only, refresh tokens
 * that change at each use. There is no sign-in page in the API: the assistant's browser is sent to
 * the Vixeo app (VIXEO_APP_URL/assistants/authorize), where the signed-in member allows or refuses
 * (like the TV sign-in, docs/connexion-tv.md). Tokens are kept hashed, never in clear.
 */
class OAuthServer
{
    /** A pending authorization waits 10 minutes for the member. */
    public const REQUEST_TTL_SECONDS = 600;

    /** A code is exchanged within 5 minutes, once. */
    public const CODE_TTL_SECONDS = 300;

    /** An access token lives a day; the assistant then uses its refresh token. */
    public const ACCESS_TTL_SECONDS = 86_400;

    /** Unused for 180 days, a connection ends (as the tokens of the apps, docs/compte.md). */
    public const REFRESH_TTL_DAYS = 180;

    /** The only scope: what the tools of the MCP server do. */
    public const SCOPE = 'vixeo';

    private const REQUEST_KEY = 'assistants:request:';

    private const CODE_KEY = 'assistants:code:';

    /** Schemes an assistant may not be sent back to. */
    private const FORBIDDEN_SCHEMES = ['javascript', 'data', 'file', 'vbscript', 'blob', 'about'];

    /**
     * Registers an assistant (RFC 7591). Null and an error message when its redirect URIs are not
     * acceptable.
     *
     * @param  list<mixed>  $redirectUris
     * @return array{OAuthClient|null, string|null}
     */
    public function register(?string $name, array $redirectUris): array
    {
        $uris = [];
        foreach ($redirectUris as $uri) {
            if (! is_string($uri) || ! self::acceptableRedirect($uri)) {
                return [null, 'Invalid redirect_uri.'];
            }
            $uris[] = $uri;
        }
        if ($uris === [] || count($uris) > 10) {
            return [null, 'Between 1 and 10 redirect_uris are required.'];
        }

        $name = trim((string) $name);
        $client = OAuthClient::create([
            'id' => 'vxc_'.Str::random(32),
            'name' => $name === '' ? 'Assistant IA' : Str::limit($name, 117),
            'redirect_uris' => array_values(array_unique($uris)),
        ]);

        return [$client, null];
    }

    /** https, a loopback http address (assistants on a computer), or an app's own scheme. */
    public static function acceptableRedirect(string $uri): bool
    {
        if (strlen($uri) > 2000 || preg_match('/[\s#]/', $uri)) {
            return false;
        }
        $parts = parse_url($uri);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if ($scheme === '' || ! preg_match('/^[a-z][a-z0-9+.\-]*$/', $scheme) || in_array($scheme, self::FORBIDDEN_SCHEMES, true)) {
            return false;
        }
        if ($scheme === 'https') {
            return ($parts['host'] ?? '') !== '';
        }
        if ($scheme === 'http') {
            return in_array(strtolower((string) ($parts['host'] ?? '')), ['localhost', '127.0.0.1', '[::1]', '::1'], true);
        }

        // An app of the computer (cursor://…, vscode://…).
        return true;
    }

    /**
     * Checks an authorization request of an assistant's browser and keeps it for the member.
     * Returns its id, or an error: [error code, description, may the browser be sent back?].
     *
     * @param  array<string, mixed>  $params
     * @return array{string|null, array{string, string, bool}|null}
     */
    public function startAuthorization(array $params): array
    {
        $client = is_string($params['client_id'] ?? null) ? OAuthClient::find($params['client_id']) : null;
        if ($client === null) {
            return [null, ['invalid_client', 'Unknown client_id.', false]];
        }
        $redirect = $params['redirect_uri'] ?? null;
        if (! is_string($redirect) || ! in_array($redirect, $client->redirect_uris, true)) {
            return [null, ['invalid_request', 'Unknown redirect_uri.', false]];
        }
        if (($params['response_type'] ?? null) !== 'code') {
            return [null, ['unsupported_response_type', 'Only response_type=code is supported.', true]];
        }
        $challenge = $params['code_challenge'] ?? null;
        if (! is_string($challenge) || ! preg_match('/^[A-Za-z0-9\-._~]{43,128}$/', $challenge)
            || ($params['code_challenge_method'] ?? null) !== 'S256') {
            return [null, ['invalid_request', 'PKCE with code_challenge_method=S256 is required.', true]];
        }

        $id = Str::random(40);
        Cache::put(self::REQUEST_KEY.$id, [
            'client_id' => $client->id,
            'redirect_uri' => $redirect,
            'code_challenge' => $challenge,
            'state' => is_string($params['state'] ?? null) ? $params['state'] : null,
        ], self::REQUEST_TTL_SECONDS);

        return [$id, null];
    }

    /** Where an error goes back to the assistant: its redirect URI with error and state. */
    public static function errorRedirect(string $redirectUri, string $error, ?string $state, string $description = ''): string
    {
        return self::withQuery($redirectUri, array_filter([
            'error' => $error,
            'error_description' => $description,
            'state' => $state,
        ], fn ($value) => $value !== null && $value !== ''));
    }

    /**
     * A pending request, for the page of the app: the assistant's name and where it goes back.
     *
     * @return array{client: OAuthClient, redirect_uri: string, state: string|null, code_challenge: string}|null
     */
    public function pending(string $id): ?array
    {
        $request = Cache::get(self::REQUEST_KEY.$id);
        if (! is_array($request)) {
            return null;
        }
        $client = OAuthClient::find($request['client_id']);

        return $client === null ? null : [...$request, 'client' => $client];
    }

    /** The member allows: a code for the assistant. Returns where its browser goes, or null when expired. */
    public function approve(User $user, string $id): ?string
    {
        $request = Cache::pull(self::REQUEST_KEY.$id);
        if (! is_array($request) || ! OAuthClient::whereKey($request['client_id'])->exists()) {
            return null;
        }
        $code = Str::random(48);
        Cache::put(self::CODE_KEY.hash('sha256', $code), [
            'user_id' => $user->id,
            'client_id' => $request['client_id'],
            'redirect_uri' => $request['redirect_uri'],
            'code_challenge' => $request['code_challenge'],
        ], self::CODE_TTL_SECONDS);

        return self::withQuery($request['redirect_uri'], array_filter([
            'code' => $code,
            'state' => $request['state'],
            'iss' => self::issuer(),
        ], fn ($value) => $value !== null));
    }

    /** The member refuses. Returns where the assistant's browser goes, or null when expired. */
    public function deny(string $id): ?string
    {
        $request = Cache::pull(self::REQUEST_KEY.$id);

        return is_array($request)
            ? self::errorRedirect($request['redirect_uri'], 'access_denied', $request['state'], 'The member refused.')
            : null;
    }

    /**
     * POST /oauth/token. Tokens, or an OAuth error code and its description.
     *
     * @param  array<string, mixed>  $params
     * @return array{array<string, mixed>|null, array{string, string}|null}
     */
    public function token(array $params): array
    {
        return match ($params['grant_type'] ?? null) {
            'authorization_code' => $this->exchangeCode($params),
            'refresh_token' => $this->refresh($params),
            default => [null, ['unsupported_grant_type', 'Use authorization_code or refresh_token.']],
        };
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array{array<string, mixed>|null, array{string, string}|null}
     */
    private function exchangeCode(array $params): array
    {
        $code = $params['code'] ?? null;
        $grant = is_string($code) ? Cache::pull(self::CODE_KEY.hash('sha256', $code)) : null;
        if (! is_array($grant)) {
            return [null, ['invalid_grant', 'The code is invalid or has expired.']];
        }
        if (($params['client_id'] ?? null) !== $grant['client_id'] || ($params['redirect_uri'] ?? null) !== $grant['redirect_uri']) {
            return [null, ['invalid_grant', 'The code was given to another client or redirect_uri.']];
        }
        $verifier = $params['code_verifier'] ?? null;
        if (! is_string($verifier) || ! hash_equals($grant['code_challenge'], self::challenge($verifier))) {
            return [null, ['invalid_grant', 'Wrong code_verifier.']];
        }
        $user = User::find($grant['user_id']);
        if ($user === null) {
            return [null, ['invalid_grant', 'The account no longer exists.']];
        }

        $connection = new AssistantConnection(['user_id' => $user->id, 'client_id' => $grant['client_id']]);

        return [$this->issue($connection), null];
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array{array<string, mixed>|null, array{string, string}|null}
     */
    private function refresh(array $params): array
    {
        $token = $params['refresh_token'] ?? null;
        $connection = is_string($token)
            ? AssistantConnection::query()->where('refresh_token_hash', hash('sha256', $token))->first()
            : null;
        if ($connection === null || $connection->refresh_expires_at->isPast()) {
            return [null, ['invalid_grant', 'The refresh token is invalid or has expired.']];
        }
        if (isset($params['client_id']) && $params['client_id'] !== $connection->client_id) {
            return [null, ['invalid_grant', 'The refresh token was given to another client.']];
        }

        return [$this->issue($connection), null];
    }

    /** New tokens for [connection] (the old ones stop working). @return array<string, mixed> */
    private function issue(AssistantConnection $connection): array
    {
        $access = 'vxa_'.Str::random(48);
        $refresh = 'vxr_'.Str::random(48);
        $connection->forceFill([
            'access_token_hash' => hash('sha256', $access),
            'access_expires_at' => now()->addSeconds(self::ACCESS_TTL_SECONDS),
            'refresh_token_hash' => hash('sha256', $refresh),
            'refresh_expires_at' => now()->addDays(self::REFRESH_TTL_DAYS),
        ])->save();

        return [
            'access_token' => $access,
            'token_type' => 'Bearer',
            'expires_in' => self::ACCESS_TTL_SECONDS,
            'refresh_token' => $refresh,
            'scope' => self::SCOPE,
        ];
    }

    /** The connection of a bearer token of the MCP server, or null. */
    public function authenticate(?string $token): ?AssistantConnection
    {
        if ($token === null || $token === '') {
            return null;
        }
        $connection = AssistantConnection::query()->with('user')
            ->where('access_token_hash', hash('sha256', $token))->first();
        if ($connection === null || $connection->access_expires_at->isPast() || $connection->user === null) {
            return null;
        }
        if ($connection->last_used_at === null || $connection->last_used_at->lt(now()->subMinutes(5))) {
            $connection->forceFill(['last_used_at' => now()])->saveQuietly();
        }

        return $connection;
    }

    /** RFC 7009: the token stops working (a refresh token ends the whole connection). */
    public function revokeToken(string $token): void
    {
        $hash = hash('sha256', $token);
        AssistantConnection::query()->where('refresh_token_hash', $hash)->orWhere('access_token_hash', $hash)->delete();
    }

    /**
     * The base address of the API, as the assistant called it (https://api.vixeo.app): issuer of
     * the authorization server and host of /mcp. Never APP_URL, which may name another host
     * (www.vixeo.app in production on 15/12/2026: the assistants then registered on the web app).
     * Proxies are trusted (bootstrap/app.php): the scheme is the client's.
     */
    public static function issuer(): string
    {
        $request = request();

        return $request->getHost() !== ''
            ? $request->getSchemeAndHttpHost()
            : rtrim((string) config('app.url'), '/');
    }

    /** The address of the MCP server, as the assistants are given it. */
    public static function resource(): string
    {
        return self::issuer().'/mcp';
    }

    /** BASE64URL(SHA256(verifier)), RFC 7636. */
    public static function challenge(string $verifier): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }

    /** @param  array<string, string>  $query */
    private static function withQuery(string $uri, array $query): string
    {
        return $uri.(str_contains($uri, '?') ? '&' : '?').http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }
}
