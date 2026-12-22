<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\McpAuditLog;
use App\Models\Setting;
use App\Services\McpService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * Admin page that turns the MCP integration on/off, shows the bearer token and
 * walks a non-technical admin through connecting Claude Desktop / Claude Code.
 */
class McpController extends Controller
{
    public function __construct(private readonly McpService $service) {}

    public function index(): View
    {
        $settings = Setting::pluck('value', 'key');

        $token = $this->decryptToken($settings['mcp_token'] ?? null);
        $appUrl = rtrim((string) ($settings['app_url'] ?? config('app.url')), '/');

        return view('admin.mcp.index', [
            'enabled' => ($settings['mcp_enabled'] ?? '0') === '1',
            'token' => $token,
            'endpoint' => $appUrl.'/api/mcp',
            'generatedAt' => $settings['mcp_token_generated_at'] ?? null,
            'tokenHasOwner' => filled($settings['mcp_token_owner_id'] ?? null),
            'lastUsedAt' => $settings['mcp_last_used_at'] ?? null,
            'tools' => $this->service->tools(),
            'logs' => McpAuditLog::query()->latest()->limit(20)->get(),
        ]);
    }

    public function toggle(Request $request): RedirectResponse
    {
        $enable = $request->boolean('enable');

        if ($enable && Setting::where('key', 'mcp_token')->doesntExist()) {
            $this->generateToken($request->user()->id);
        }

        Setting::updateOrCreate(
            ['key' => 'mcp_enabled'],
            ['value' => $enable ? '1' : '0', 'description' => 'MCP access enabled'],
        );

        return back()->with('success', $enable ? 'Akses MCP diaktifkan untuk Claude dan ChatGPT.' : 'Akses MCP dimatikan.');
    }

    public function regenerate(Request $request): RedirectResponse
    {
        $this->generateToken($request->user()->id);

        Setting::updateOrCreate(
            ['key' => 'mcp_enabled'],
            ['value' => '1', 'description' => 'MCP access enabled'],
        );

        return back()->with('success', 'New MCP token generated. Copy the new token into your Claude config — the old one no longer works.');
    }

    private function generateToken(int $ownerId): void
    {
        $token = 'hecl_'.Str::random(48);

        DB::transaction(function () use ($token, $ownerId) {
            Setting::updateOrCreate(
                ['key' => 'mcp_token'],
                ['value' => Crypt::encryptString($token), 'description' => 'MCP bearer token (encrypted)'],
            );
            Setting::updateOrCreate(
                ['key' => 'mcp_token_generated_at'],
                ['value' => now()->toDateTimeString(), 'description' => 'MCP token generated at'],
            );
            Setting::updateOrCreate(
                ['key' => 'mcp_token_owner_id'],
                ['value' => (string) $ownerId, 'description' => 'Super admin who generated the MCP token'],
            );
        });
    }

    private function decryptToken(?string $encrypted): string
    {
        if (! is_string($encrypted) || $encrypted === '') {
            return '';
        }

        try {
            return Crypt::decryptString($encrypted);
        } catch (\Throwable) {
            return '';
        }
    }
}
