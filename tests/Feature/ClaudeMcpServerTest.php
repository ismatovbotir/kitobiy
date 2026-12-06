<?php

namespace Tests\Feature;

use App\Mcp\Servers\KitobiyServer;
use App\Mcp\Tools\CatalogSummaryTool;
use App\Mcp\Tools\IsbnLookupTool;
use App\Mcp\Tools\RecentErrorsTool;
use App\Mcp\Tools\ServerHealthTool;
use App\Models\Copy;
use App\Models\Edition;
use App\Models\User;
use App\Support\Redactor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class ClaudeMcpServerTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'test-token-0123456789abcdef0123456789abcdef';

    public function test_the_endpoint_does_not_exist_without_a_configured_token(): void
    {
        config(['services.claude_mcp.token' => null]);

        $this->postJson('/mcp/kitobiy', $this->initialize(), ['Authorization' => 'Bearer anything'])->assertNotFound();
    }

    public function test_the_endpoint_needs_the_right_bearer_token(): void
    {
        config(['services.claude_mcp.token' => self::TOKEN]);

        $this->postJson('/mcp/kitobiy', $this->initialize())->assertUnauthorized();
        $this->postJson('/mcp/kitobiy', $this->initialize(), ['Authorization' => 'Bearer wrong'])->assertUnauthorized();

        $this->postJson('/mcp/kitobiy', $this->initialize(), ['Authorization' => 'Bearer '.self::TOKEN])
            ->assertOk()
            ->assertJsonPath('result.serverInfo.name', 'Kitobiy server');
    }

    public function test_server_health_reports_settings_as_yes_or_no_and_checks_services(): void
    {
        config(['services.google_books.key' => 'AIzaSecretGoogleKey1234567890abcdefghij', 'services.anthropic.key' => null, 'services.telegram.token' => null]);
        Cache::forever(ServerHealthTool::HEARTBEAT_KEY, now()->subMinute()->toIso8601String());
        Http::preventStrayRequests();
        Http::fake([
            'openlibrary.org/*' => Http::response(['docs' => []]),
            'www.googleapis.com/*' => Http::response(['error' => ['message' => 'API key not valid']], 400),
        ]);

        KitobiyServer::tool(ServerHealthTool::class)
            ->assertOk()
            ->assertSee(['"GOOGLE_BOOKS_KEY":true', '"ANTHROPIC_API_KEY":false', '"scheduler_running":true', 'API key not valid', '"claude_api":"no key"'])
            ->assertDontSee('AIzaSecretGoogleKey');
    }

    public function test_server_health_can_skip_outside_calls(): void
    {
        Http::preventStrayRequests();

        KitobiyServer::tool(ServerHealthTool::class, ['check_services' => false])
            ->assertOk()
            ->assertSee(['"services":"skipped"', '"migrations_pending":0']);
    }

    public function test_isbn_lookup_shows_each_source(): void
    {
        $edition = Edition::factory()->create(['isbn_13' => '9789943000001', 'title' => 'O‘tkan kunlar']);
        Http::preventStrayRequests();
        Http::fake([
            'openlibrary.org/*' => Http::response([]),
            'www.googleapis.com/*' => Http::response(['totalItems' => 1, 'items' => [[
                'id' => 'abc',
                'volumeInfo' => [
                    'title' => 'O‘tkan kunlar',
                    'authors' => ['Abdulla Qodiriy'],
                    'industryIdentifiers' => [['type' => 'ISBN_13', 'identifier' => '9789943000001']],
                ],
            ]]]),
        ]);

        KitobiyServer::tool(IsbnLookupTool::class, ['isbns' => ['978-9943-0000-0-1', '123']])
            ->assertOk()
            ->assertSee(['"id":'.$edition->id, 'Abdulla Qodiriy', '"valid":false']);
    }

    public function test_isbn_lookup_takes_at_most_ten_isbns(): void
    {
        KitobiyServer::tool(IsbnLookupTool::class, ['isbns' => array_fill(0, 11, '9789943000001')])->assertHasErrors();
    }

    public function test_catalog_summary_counts_without_personal_details(): void
    {
        User::factory()->create(['name' => 'Maryam', 'email' => 'maryam@example.com']);
        Copy::factory()->count(2)->create();

        KitobiyServer::tool(CatalogSummaryTool::class)
            ->assertOk()
            ->assertSee(['"copies":2', '"editions_by_source"'])
            ->assertDontSee(['Maryam', 'maryam@example.com']);
    }

    public function test_recent_errors_are_newest_first_and_cleaned(): void
    {
        config(['services.telegram.token' => '123456789:AAHsecretTelegramTokenValue1234567890']);
        $logs = storage_path('logs');
        File::ensureDirectoryExists($logs);
        $path = $logs.'/zz-mcp-test.log';
        File::put($path, implode("\n", [
            '[2026-12-06 10:00:00] production.ERROR: First failure for user ali@example.com {"exception":"[object] (RuntimeException(code: 0): at '.base_path('app/Foo.php').':12)',
            '[stacktrace]',
            '#0 '.base_path('app/Bar.php').'(5): call()',
            '#1 {main}',
            '"} ',
            '[2026-12-06 11:00:00] production.WARNING: Google Books lookup failed',
            '[2026-12-06 12:00:00] production.ERROR: Telegram call https://api.telegram.org/bot123456789:AAHsecretTelegramTokenValue1234567890/getMe failed, phone +998 90 123 45 67',
            '',
        ]));
        touch($path, time() + 60);

        try {
            KitobiyServer::tool(RecentErrorsTool::class, ['limit' => 5])
                ->assertOk()
                ->assertSee(['zz-mcp-test.log', 'First failure', 'app/Bar.php', '[email]', '[phone]'])
                ->assertDontSee(['AAHsecretTelegramToken', 'ali@example.com', 'Google Books lookup failed', base_path().'/app']);

            KitobiyServer::tool(RecentErrorsTool::class, ['include_warnings' => true])->assertSee('Google Books lookup failed');
        } finally {
            File::delete($path);
        }
    }

    public function test_super_admins_see_the_connect_command_only_when_they_ask_for_it(): void
    {
        config(['services.claude_mcp.token' => self::TOKEN]);
        $admin = User::factory()->superAdmin()->create();

        $this->actingAs($admin)->get(route('admin.claude'))
            ->assertOk()
            ->assertSee(url('/mcp/kitobiy'))
            ->assertDontSee(self::TOKEN);

        $command = Livewire::actingAs($admin)->test('pages::admin.claude')->instance()->connectCommand();

        $this->assertSame(
            'claude mcp add --transport http kitobiy-server '.url('/mcp/kitobiy').' --header "Authorization: Bearer '.self::TOKEN.'"',
            $command,
        );
    }

    public function test_the_page_explains_how_to_set_a_missing_token_and_is_for_super_admins_only(): void
    {
        config(['services.claude_mcp.token' => 'too-short']);
        $admin = User::factory()->superAdmin()->create();

        $this->actingAs($admin)->get(route('admin.claude'))->assertOk()->assertSee('CLAUDE_MCP_TOKEN=');
        $this->assertNull(Livewire::actingAs($admin)->test('pages::admin.claude')->instance()->connectCommand());

        $this->actingAs(User::factory()->create())->get(route('admin.claude'))->assertForbidden();
    }

    public function test_redactor_removes_configured_secrets(): void
    {
        config(['services.claude_mcp.token' => self::TOKEN]);

        $this->assertSame('token [secret] here', Redactor::clean('token '.self::TOKEN.' here'));
    }

    /**
     * @return array<string, mixed>
     */
    private function initialize(): array
    {
        return [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
            'params' => [
                'protocolVersion' => '2025-06-18',
                'capabilities' => (object) [],
                'clientInfo' => ['name' => 'test', 'version' => '1.0'],
            ],
        ];
    }
}
