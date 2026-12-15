<?php

namespace App\Services\Assistants;

use App\Models\AssistantConnection;
use App\Models\Profile;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The MCP server of Vixeo (Model Context Protocol, « Streamable HTTP » transport without a stream:
 * each JSON-RPC request gets one JSON answer; docs/assistants-ia.md). Stateless: no session id,
 * every request carries the member's access token.
 */
class McpServer
{
    /** The protocol versions understood, the newest first. */
    public const VERSIONS = ['2025-11-25', '2025-06-18', '2025-03-26', '2024-11-05'];

    public const INSTRUCTIONS = <<<'TEXT'
        Vixeo is the member's movie and TV show tracker (a French app). Use these tools to answer
        about what they watched, liked, rated and want to watch, to recommend what to watch next,
        and to mark movies or episodes as watched. Titles are identified by their TMDb id and type
        ("movie" or "tv"): find them with search_titles. Ratings of members are out of 5. Answer in
        the member's language.
        TEXT;

    public function __construct(private AssistantTools $tools) {}

    /**
     * Answers one JSON-RPC message; null for a notification (no answer).
     *
     * @return array<string, mixed>|null
     */
    public function handle(mixed $message, AssistantConnection $connection): ?array
    {
        if (! is_array($message) || ($message['jsonrpc'] ?? null) !== '2.0' || ! is_string($message['method'] ?? null)) {
            return self::error(is_array($message) ? ($message['id'] ?? null) : null, -32600, 'Invalid Request');
        }
        $method = $message['method'];
        $isNotification = ! array_key_exists('id', $message);
        if ($isNotification) {
            return null;
        }
        $id = $message['id'];
        $params = is_array($message['params'] ?? null) ? $message['params'] : [];

        return match ($method) {
            'initialize' => self::result($id, $this->initialize($params)),
            'ping' => self::result($id, (object) []),
            'tools/list' => self::result($id, ['tools' => AssistantTools::definitions()]),
            'tools/call' => $this->callTool($id, $params, $connection),
            'resources/list' => self::result($id, ['resources' => []]),
            'prompts/list' => self::result($id, ['prompts' => []]),
            default => self::error($id, -32601, "Method not found: {$method}"),
        };
    }

    /** @param array<string, mixed> $params @return array<string, mixed> */
    private function initialize(array $params): array
    {
        $asked = $params['protocolVersion'] ?? null;

        return [
            'protocolVersion' => in_array($asked, self::VERSIONS, true) ? $asked : self::VERSIONS[0],
            'capabilities' => ['tools' => ['listChanged' => false]],
            'serverInfo' => [
                'name' => 'vixeo',
                'title' => 'Vixeo',
                'version' => '1.0.0',
                'websiteUrl' => (string) config('vixeo.app_url'),
            ],
            'instructions' => trim(preg_replace('/\s+/', ' ', self::INSTRUCTIONS) ?? ''),
        ];
    }

    /** @param array<string, mixed> $params @return array<string, mixed> */
    private function callTool(mixed $id, array $params, AssistantConnection $connection): array
    {
        $name = $params['name'] ?? null;
        if (! is_string($name) || ! in_array($name, array_column(AssistantTools::definitions(), 'name'), true)) {
            return self::error($id, -32602, 'Unknown tool: '.(is_string($name) ? $name : '?'));
        }
        $arguments = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];
        $profile = Profile::query()->find($connection->user_id);
        if ($profile === null) {
            return self::toolError($id, 'This Vixeo account has no profile yet: finish signing up in the app.');
        }
        if ($profile->suspended_at !== null && in_array($name, AssistantTools::WRITES, true)) {
            return self::toolError($id, 'This Vixeo profile is suspended.');
        }

        try {
            $data = $this->tools->call($profile, $name, $arguments);
        } catch (AssistantToolError $e) {
            return self::toolError($id, $e->getMessage());
        } catch (Throwable $e) {
            Log::warning('Assistant tool failed', ['tool' => $name, 'exception' => $e]);

            return self::toolError($id, 'Vixeo could not answer right now (TMDb or the server is unavailable). Try again later.');
        }

        return self::result($id, [
            'content' => [['type' => 'text', 'text' => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION)]],
            'structuredContent' => (object) $data,
            'isError' => false,
        ]);
    }

    /** @return array<string, mixed> */
    private static function result(mixed $id, mixed $result): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
    }

    /** A tool that ran but failed: the assistant reads why. @return array<string, mixed> */
    private static function toolError(mixed $id, string $message): array
    {
        return self::result($id, ['content' => [['type' => 'text', 'text' => $message]], 'isError' => true]);
    }

    /** @return array<string, mixed> */
    public static function error(mixed $id, int $code, string $message): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]];
    }
}
