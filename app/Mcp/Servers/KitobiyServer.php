<?php

namespace App\Mcp\Servers;

use App\Mcp\Tools\CatalogSummaryTool;
use App\Mcp\Tools\IsbnLookupTool;
use App\Mcp\Tools\RecentErrorsTool;
use App\Mcp\Tools\ServerHealthTool;
use App\Mcp\Tools\TestSetReportTool;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Instructions;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;

#[Name('Kitobiy server')]
#[Version('1.0.0')]
#[Instructions('Read-only reports from a running Kitobiy site (a Laravel home-library catalog): server health, ISBN lookups against our catalog, Open Library and Google Books, catalog data counts, and recent log errors. Nothing here changes data. Secrets and personal details are removed from every answer.')]
class KitobiyServer extends Server
{
    /** Address of the server on this site (routes/ai.php). */
    public const PATH = '/mcp/kitobiy';

    /** Name Claude Code shows for this server. */
    public const CLIENT_NAME = 'kitobiy-server';

    public const MIN_TOKEN_LENGTH = 32;

    /**
     * The secret bearer token from CLAUDE_MCP_TOKEN, or null while it is
     * missing or too short (then the server does not exist).
     */
    public static function token(): ?string
    {
        $token = trim((string) config('services.claude_mcp.token'));

        return strlen($token) >= self::MIN_TOKEN_LENGTH ? $token : null;
    }

    public static function url(): string
    {
        return url(self::PATH);
    }

    /**
     * The command that connects Claude Code to this server.
     */
    public static function connectCommand(string $token): string
    {
        return sprintf('claude mcp add --transport http %s %s --header "Authorization: Bearer %s"', self::CLIENT_NAME, self::url(), $token);
    }

    protected array $tools = [
        ServerHealthTool::class,
        IsbnLookupTool::class,
        CatalogSummaryTool::class,
        RecentErrorsTool::class,
        TestSetReportTool::class,
    ];

    protected array $resources = [
        //
    ];

    protected array $prompts = [
        //
    ];
}
