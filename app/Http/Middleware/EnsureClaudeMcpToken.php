<?php

namespace App\Http\Middleware;

use App\Mcp\Servers\KitobiyServer;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureClaudeMcpToken
{
    /**
     * The read-only MCP server for Claude answers only to the secret bearer
     * token in CLAUDE_MCP_TOKEN. Without a configured token it does not exist.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $token = KitobiyServer::token();

        abort_if($token === null, 404);

        abort_unless(hash_equals($token, (string) $request->bearerToken()), 401);

        return $next($request);
    }
}
