<?php

use App\Http\Middleware\EnsureClaudeMcpToken;
use App\Mcp\Servers\KitobiyServer;
use Laravel\Mcp\Facades\Mcp;

// Read-only reports about this server for Claude: health, lookups, catalog counts, recent errors.
Mcp::web(KitobiyServer::PATH, KitobiyServer::class)
    ->middleware([EnsureClaudeMcpToken::class, 'throttle:60,1']);
