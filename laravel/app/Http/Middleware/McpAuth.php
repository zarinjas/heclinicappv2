<?php

namespace App\Http\Middleware;

use App\Models\Setting;
use App\Models\User;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authenticates MCP (`/api/mcp`) requests with a bearer token generated in the
 * admin panel. The token is stored encrypted in `settings` and can be rotated
 * or disabled at any time.
 */
class McpAuth
{
    public function handle(Request $request, Closure $next): Response
    {
        $settings = Setting::whereIn('key', ['mcp_enabled', 'mcp_token', 'mcp_token_owner_id'])->pluck('value', 'key');
        if (($settings['mcp_enabled'] ?? null) !== '1') {
            return $this->error('MCP access is disabled. Enable it from the admin MCP page.', -32000, 503);
        }

        $stored = $settings['mcp_token'] ?? null;

        $expected = null;
        try {
            if (is_string($stored) && $stored !== '') {
                $expected = Crypt::decryptString($stored);
            }
        } catch (\Throwable) {
            // OAuth remains available if the independently managed Claude token is unreadable.
        }

        $provided = $request->bearerToken() ?: $request->header('X-Mcp-Token');

        if (is_string($provided) && $provided !== '' && is_string($expected) && hash_equals($expected, $provided)) {
            $ownerId = $settings['mcp_token_owner_id'] ?? null;
            $user = $ownerId ? User::find($ownerId) : null;
            if ($ownerId && ! $user?->isSuperAdmin()) {
                return $this->error('MCP token owner is no longer a super admin. Generate a new token.', -32001, 401);
            }
        } else {
            $user = is_string($provided) && substr_count($provided, '.') === 2
                ? Auth::guard('mcp-oauth')->user()
                : null;

            if (! $user || ! $user->isSuperAdmin() || ! $user->tokenCan('mcp:use')) {
                return $this->error('Invalid or missing MCP token.', -32001, 401);
            }

        }

        $request->attributes->set('mcp_actor', $user);
        if ($user) {
            $request->setUserResolver(fn () => $user);
        }

        // Visible on the admin page so the client can confirm Claude connected.
        Setting::updateOrCreate(
            ['key' => 'mcp_last_used_at'],
            ['value' => now()->toDateTimeString(), 'description' => 'Last MCP request received'],
        );

        return $next($request);
    }

    private function error(string $message, int $code, int $status): JsonResponse
    {
        return response()->json([
            'jsonrpc' => '2.0',
            'id' => null,
            'error' => ['code' => $code, 'message' => $message],
        ], $status)->header('WWW-Authenticate', 'Bearer resource_metadata="'.url('/.well-known/oauth-protected-resource/api/mcp').'"');
    }
}
