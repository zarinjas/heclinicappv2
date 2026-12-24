<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\McpAuditLog;
use App\Services\McpService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

/**
 * Minimal Model Context Protocol server using the Streamable HTTP transport.
 *
 * Clients (Claude Desktop via `mcp-remote`, Claude Code, etc.) POST JSON-RPC
 * 2.0 messages to /api/mcp and receive JSON responses. Server-initiated
 * streams (GET/SSE) are intentionally not offered, which the spec permits.
 */
class McpServerController extends Controller
{
    private const PROTOCOL_VERSIONS = ['2024-11-05', '2025-03-26', '2025-06-18'];

    private const LATEST_PROTOCOL = '2025-06-18';

    public function handle(Request $request, McpService $service): Response|JsonResponse
    {
        if (! $request->isMethod('post')) {
            return response()->json([
                'jsonrpc' => '2.0',
                'id' => null,
                'error' => ['code' => -32600, 'message' => 'Use POST for MCP requests. GET/SSE is not supported.'],
            ], 405)->header('Allow', 'POST');
        }

        $decoded = json_decode($request->getContent(), true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            return $this->error(null, -32700, 'Parse error: body is not valid JSON.');
        }

        // JSON-RPC batch support (defensive — some clients still send arrays).
        if (is_array($decoded) && array_is_list($decoded)) {
            $responses = [];

            foreach ($decoded as $message) {
                if (! is_array($message)) {
                    $responses[] = $this->error(null, -32600, 'Invalid request.');

                    continue;
                }

                $response = $this->handleMessage($message, $service, $request);

                if ($response !== null) {
                    $responses[] = $response;
                }
            }

            return response()->json($responses);
        }

        if (! is_array($decoded)) {
            return $this->error(null, -32600, 'Invalid request.');
        }

        $response = $this->handleMessage($decoded, $service, $request);

        return $response ?? response('', 202);
    }

    /**
     * @param  array<string, mixed>  $message
     */
    private function handleMessage(array $message, McpService $service, Request $request): Response|JsonResponse|null
    {
        $id = $message['id'] ?? null;
        $method = $message['method'] ?? null;
        $params = is_array($message['params'] ?? null) ? $message['params'] : [];
        $isNotification = ! array_key_exists('id', $message);

        if (! is_string($method) || $method === '') {
            return $this->error($id, -32600, 'Invalid request: missing method.');
        }

        try {
            switch ($method) {
                case 'initialize':
                    $result = [
                        'protocolVersion' => $this->negotiateVersion($params['protocolVersion'] ?? null),
                        'capabilities' => ['tools' => ['listChanged' => false]],
                        'serverInfo' => [
                            'name' => 'he-clinic-admin',
                            'version' => McpService::SERVER_VERSION,
                        ],
                        'instructions' => $this->instructions(),
                    ];
                    break;

                case 'notifications/initialized':
                case 'notifications/cancelled':
                    return null;

                case 'ping':
                case 'logging/setLevel':
                    $result = new \stdClass;
                    break;

                case 'tools/list':
                    $result = ['tools' => $service->tools()];
                    break;

                case 'tools/call':
                    $result = $this->callTool($service, $request, $params);
                    break;

                case 'resources/list':
                    $result = ['resources' => []];
                    break;

                case 'resources/templates/list':
                    $result = ['resourceTemplates' => []];
                    break;

                case 'prompts/list':
                    $result = ['prompts' => []];
                    break;

                default:
                    if ($isNotification) {
                        return null;
                    }

                    return $this->error($id, -32601, "Method not found: {$method}");
            }
        } catch (\Throwable $e) {
            Log::channel('plato')->error('MCP request failed', [
                'method' => $method,
                'error' => $e->getMessage(),
            ]);

            if ($isNotification) {
                return null;
            }

            return $this->error($id, -32603, 'Internal error: '.$e->getMessage());
        }

        if ($isNotification) {
            return null;
        }

        return response()->json([
            'jsonrpc' => '2.0',
            'id' => $id,
            'result' => $result,
        ]);
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function callTool(McpService $service, Request $request, array $params): array
    {
        $name = (string) ($params['name'] ?? '');
        $arguments = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];

        if ($name === '') {
            throw new \InvalidArgumentException('Missing tool name.');
        }

        $sensitive = str_starts_with($name, 'plato_')
            || in_array($name, ['book_clinic_appointment', 'list_clinic_records', 'list_patient_documents', 'save_patient_metadata', 'get_mobile_settings'], true);

        try {
            $result = $service->call($name, $arguments, $request->attributes->get('mcp_actor'));

            $this->audit($request, $name, $sensitive ? [] : $arguments, 'success', $sensitive ? 'Tool completed.' : $this->summarize($result));

            return $result;
        } catch (\Throwable $e) {
            $message = match (true) {
                $e instanceof ModelNotFoundException => 'The requested record was not found.',
                $e instanceof QueryException => 'The database rejected this operation.',
                default => $e->getMessage(),
            };
            $this->audit($request, $name, $sensitive ? [] : $arguments, 'error', $sensitive ? 'Tool failed.' : $message);

            // Report tool failures to the model instead of breaking the session.
            return [
                'content' => [[
                    'type' => 'text',
                    'text' => 'Error: '.$message,
                ]],
                'isError' => true,
            ];
        }
    }

    private function negotiateVersion(mixed $requested): string
    {
        if (is_string($requested) && in_array($requested, self::PROTOCOL_VERSIONS, true)) {
            return $requested;
        }

        return self::LATEST_PROTOCOL;
    }

    private function instructions(): string
    {
        return implode(' ', [
            'You are connected to the He Clinic admin panel.',
            'This server provides read and write tools for authorized administration of clinic, mobile app, and Plato workflows.',
            'Use get_connection_access to inspect the server tool catalogue and linked admin identity before describing access permissions.',
            'For example, save_clinic_record can create or update supported CMS and clinic records, and book_clinic_appointment can create appointments.',
            'Claude or ChatGPT may separately restrict tool use. A blocked client permission must be changed in that client.',
            'Some tools mask contact details; Plato tools return the records provided by Plato.',
            'Tools marked as writes can change clinic and mobile app data, create appointments, or message real patients.',
            'Before calling a write tool, show the user the proposed changes and exact records or recipients, and wait for confirmation.',
        ]);
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function audit(Request $request, string $tool, array $arguments, string $status, string $summary): void
    {
        try {
            McpAuditLog::create([
                'tool' => $tool,
                'arguments' => $this->sanitizeArguments($arguments),
                'status' => $status,
                'summary' => mb_strimwidth($summary, 0, 1000, '…'),
                'ip' => $request->ip(),
            ]);
        } catch (\Throwable $e) {
            Log::channel('plato')->warning('Failed to write MCP audit log', ['error' => $e->getMessage()]);
        }
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function sanitizeArguments(array $arguments): array
    {
        array_walk_recursive($arguments, function (&$value): void {
            if (is_string($value) && mb_strlen($value) > 500) {
                $value = mb_strimwidth($value, 0, 500, '…');
            }
        });

        return $arguments;
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function summarize(array $result): string
    {
        return (string) ($result['content'][0]['text'] ?? '');
    }

    private function error(mixed $id, int $code, string $message): JsonResponse
    {
        return response()->json([
            'jsonrpc' => '2.0',
            'id' => $id,
            'error' => ['code' => $code, 'message' => $message],
        ]);
    }
}
