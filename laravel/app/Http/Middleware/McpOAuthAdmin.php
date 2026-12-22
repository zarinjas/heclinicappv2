<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class McpOAuthAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->is('oauth/authorize') && $request->user() && ! $request->user()->isSuperAdmin()) {
            abort(403, 'Only a super administrator can authorize MCP access.');
        }

        return $next($request);
    }
}
