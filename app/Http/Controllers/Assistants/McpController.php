<?php

namespace App\Http\Controllers\Assistants;

use App\Http\Controllers\Controller;
use App\Services\Assistants\McpServer;
use App\Services\Assistants\OAuthServer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * POST /mcp: the MCP server of the AI assistants (docs/assistants-ia.md). The address given to
 * Claude, ChatGPT, Le Chat… is https://api.vixeo.app/mcp. Without a valid token: 401 and where
 * to sign in (RFC 9728), which starts the OAuth sign-in of the assistant.
 */
class McpController extends Controller
{
    public function __construct(private OAuthServer $oauth, private McpServer $server) {}

    public function handle(Request $request): JsonResponse|Response
    {
        $connection = $this->oauth->authenticate($request->bearerToken());
        if ($connection === null) {
            return response()->json(['error' => 'invalid_token', 'error_description' => 'Sign in to Vixeo first.'], 401, [
                'WWW-Authenticate' => 'Bearer resource_metadata="'.OAuthServer::issuer().'/.well-known/oauth-protected-resource", scope="'.OAuthServer::SCOPE.'"',
            ]);
        }

        $body = json_decode($request->getContent(), true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            return response()->json(McpServer::error(null, -32700, 'Parse error'), 400);
        }

        // A batch (older versions of the protocol) gets a list of answers.
        if (is_array($body) && array_is_list($body) && $body !== []) {
            $answers = array_values(array_filter(array_map(fn (mixed $message) => $this->server->handle($message, $connection), $body)));

            return $answers === [] ? response()->noContent(202) : response()->json($answers);
        }

        $answer = $this->server->handle($body, $connection);

        // A notification or a response of the client: accepted, no answer.
        return $answer === null ? response()->noContent(202) : response()->json($answer, options: JSON_UNESCAPED_UNICODE);
    }

    /** No stream from the server, no session to end: POST only. */
    public function notAllowed(): JsonResponse
    {
        return response()->json(['message' => __('Method Not Allowed.')], 405, ['Allow' => 'POST']);
    }
}
