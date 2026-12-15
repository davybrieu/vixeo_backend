<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\AssistantAuthorizationRequest;
use App\Models\AssistantConnection;
use App\Services\Assistants\OAuthServer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * « Assistants IA » (docs/assistants-ia.md): the app allows or refuses an AI assistant that asks to
 * use the account (its MCP server, https://api.vixeo.app/mcp), and lists and disconnects them.
 *
 * @tags Assistants IA
 */
class AssistantController extends Controller
{
    public function __construct(private OAuthServer $oauth) {}

    /**
     * An assistant's request.
     *
     * What the page « Autoriser l'accès » of the app shows: the assistant's name and where it goes
     * back. 410 once expired (10 minutes) or answered.
     */
    public function lookup(AssistantAuthorizationRequest $request): JsonResponse
    {
        $pending = $this->oauth->pending($request->validated('request'));
        abort_if($pending === null, 410, __('This request has expired. Start again from your assistant.'));

        return response()->json([
            'data' => [
                /** As the assistant named itself (« Claude », « ChatGPT »…). */
                'client_name' => (string) $pending['client']->name,
                /** The host it goes back to, e.g. « claude.ai » (null for an app of the computer). */
                'redirect_host' => self::host($pending['redirect_uri']),
            ],
        ]);
    }

    /**
     * Allow an assistant.
     *
     * The account is connected to it; the app sends the browser to `redirect_url` (the assistant).
     */
    public function approve(AssistantAuthorizationRequest $request): JsonResponse
    {
        $url = $this->oauth->approve($request->user(), $request->validated('request'));
        abort_if($url === null, 410, __('This request has expired. Start again from your assistant.'));

        return response()->json(['data' => ['redirect_url' => $url]]);
    }

    /**
     * Refuse an assistant.
     *
     * The app sends the browser to `redirect_url` (the assistant, which says it was refused).
     */
    public function deny(AssistantAuthorizationRequest $request): JsonResponse
    {
        $url = $this->oauth->deny($request->validated('request'));
        abort_if($url === null, 410, __('This request has expired. Start again from your assistant.'));

        return response()->json(['data' => ['redirect_url' => $url]]);
    }

    /**
     * Connected assistants.
     *
     * The assistants connected to the account, the most recently used first.
     */
    public function index(Request $request): JsonResponse
    {
        $connections = AssistantConnection::query()->with('client')
            ->where('user_id', $request->user()->id)
            ->where('refresh_expires_at', '>', now())
            ->orderByRaw('last_used_at is null')->orderByDesc('last_used_at')->orderByDesc('id')
            ->get();

        return response()->json([
            /** @var list<array{id: int, name: string, connected_at: string, last_used_at: string|null}> */
            'data' => $connections->map(fn (AssistantConnection $connection) => [
                'id' => (int) $connection->id,
                'name' => (string) ($connection->client?->name ?? 'Assistant IA'),
                'connected_at' => $connection->created_at->toIso8601String(),
                'last_used_at' => $connection->last_used_at?->toIso8601String(),
            ])->values()->all(),
        ]);
    }

    /**
     * Disconnect an assistant.
     *
     * Its tokens stop working at once.
     */
    public function destroy(Request $request, int $connection): Response
    {
        AssistantConnection::query()->where('user_id', $request->user()->id)->whereKey($connection)->firstOrFail()->delete();

        return response()->noContent();
    }

    private static function host(string $uri): ?string
    {
        $scheme = strtolower((string) parse_url($uri, PHP_URL_SCHEME));

        return in_array($scheme, ['http', 'https'], true) ? (string) parse_url($uri, PHP_URL_HOST) : null;
    }
}
