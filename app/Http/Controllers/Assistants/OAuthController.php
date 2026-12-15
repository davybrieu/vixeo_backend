<?php

namespace App\Http\Controllers\Assistants;

use App\Http\Controllers\Controller;
use App\Services\Assistants\OAuthServer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The OAuth side of the AI assistants (docs/assistants-ia.md): where to sign in (RFC 9728 and
 * RFC 8414), registration of an assistant (RFC 7591), authorization (sent on to the Vixeo app),
 * tokens and their revocation. Errors in the shape of OAuth ({error, error_description}).
 */
class OAuthController extends Controller
{
    public function __construct(private OAuthServer $oauth) {}

    /** GET /.well-known/oauth-protected-resource: the MCP server and who signs its users in. */
    public function protectedResource(): JsonResponse
    {
        return response()->json([
            'resource' => OAuthServer::resource(),
            'authorization_servers' => [OAuthServer::issuer()],
            'scopes_supported' => [OAuthServer::SCOPE],
            'bearer_methods_supported' => ['header'],
            'resource_name' => 'Vixeo',
            'resource_documentation' => rtrim((string) config('vixeo.app_url'), '/').'/settings/assistants',
        ]);
    }

    /** GET /.well-known/oauth-authorization-server. */
    public function authorizationServer(): JsonResponse
    {
        $issuer = OAuthServer::issuer();

        return response()->json([
            'issuer' => $issuer,
            'authorization_endpoint' => "{$issuer}/oauth/authorize",
            'token_endpoint' => "{$issuer}/oauth/token",
            'registration_endpoint' => "{$issuer}/oauth/register",
            'revocation_endpoint' => "{$issuer}/oauth/revoke",
            'scopes_supported' => [OAuthServer::SCOPE],
            'response_types_supported' => ['code'],
            'response_modes_supported' => ['query'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['none'],
            'revocation_endpoint_auth_methods_supported' => ['none'],
            'authorization_response_iss_parameter_supported' => true,
            'service_documentation' => rtrim((string) config('vixeo.app_url'), '/').'/settings/assistants',
        ]);
    }

    /** POST /oauth/register: an assistant registers itself (public client, no secret). */
    public function register(Request $request): JsonResponse
    {
        $redirectUris = $request->input('redirect_uris');
        [$client, $error] = $this->oauth->register(
            is_string($request->input('client_name')) ? $request->input('client_name') : null,
            is_array($redirectUris) ? array_values($redirectUris) : [],
        );
        if ($client === null) {
            return self::oauthError('invalid_redirect_uri', (string) $error);
        }

        return response()->json([
            'client_id' => $client->id,
            'client_id_issued_at' => $client->created_at->getTimestamp(),
            'client_name' => $client->name,
            'redirect_uris' => $client->redirect_uris,
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
            'token_endpoint_auth_method' => 'none',
            'scope' => OAuthServer::SCOPE,
        ], 201);
    }

    /**
     * GET /oauth/authorize: the assistant's browser comes here; the member allows it in the Vixeo
     * app (VIXEO_APP_URL/assistants/authorize?request=…), signed in.
     */
    public function authorize(Request $request): RedirectResponse|JsonResponse
    {
        $params = $request->query();
        [$id, $error] = $this->oauth->startAuthorization($params);
        if ($id === null) {
            [$code, $description, $redirectable] = $error;
            if ($redirectable) {
                return redirect()->away(OAuthServer::errorRedirect(
                    (string) $params['redirect_uri'], $code, is_string($params['state'] ?? null) ? $params['state'] : null, $description,
                ));
            }

            return self::oauthError($code, $description);
        }

        return redirect()->away(rtrim((string) config('vixeo.app_url'), '/').'/assistants/authorize?request='.$id);
    }

    /** POST /oauth/token: a code (with its PKCE verifier) or a refresh token for new tokens. */
    public function token(Request $request): JsonResponse
    {
        [$tokens, $error] = $this->oauth->token($request->all());
        if ($tokens === null) {
            return self::oauthError(...$error);
        }

        return response()->json($tokens, 200, ['Cache-Control' => 'no-store', 'Pragma' => 'no-cache']);
    }

    /** POST /oauth/revoke (RFC 7009): always 200. */
    public function revoke(Request $request): JsonResponse
    {
        $token = $request->input('token');
        if (is_string($token) && $token !== '') {
            $this->oauth->revokeToken($token);
        }

        return response()->json([]);
    }

    private static function oauthError(string $error, string $description): JsonResponse
    {
        return response()->json(['error' => $error, 'error_description' => $description], $error === 'invalid_client' ? 401 : 400, [
            'Cache-Control' => 'no-store',
        ]);
    }
}
