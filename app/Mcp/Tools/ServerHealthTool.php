<?php

namespace App\Mcp\Tools;

use App\Services\Telegram;
use App\Support\Redactor;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use PDO;
use Throwable;

#[IsReadOnly]
#[Description('Health of the running Kitobiy server: app and PHP settings, PHP extensions (GD/WebP, Imagick), pending migrations, queue and scheduler (cron) state, which keys are configured (yes/no only), storage, the Telegram webhook, and whether Open Library, Google Books and the Claude API answer. Set check_services=false to skip the outside calls.')]
class ServerHealthTool extends Tool
{
    /** Cache key the scheduler refreshes every minute (routes/console.php). */
    public const HEARTBEAT_KEY = 'scheduler:last-run';

    public function handle(Request $request): Response
    {
        $checkServices = (bool) $request->get('check_services', true);

        return Response::json([
            'app' => $this->app(),
            'php' => $this->php(),
            'database' => $this->database(),
            'queue_and_scheduler' => $this->queueAndScheduler(),
            'configured' => $this->configured(),
            'storage' => $this->storage(),
            'services' => $checkServices ? $this->services() : 'skipped',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function app(): array
    {
        return [
            'environment' => app()->environment(),
            'debug' => (bool) config('app.debug'),
            'url' => config('app.url'),
            'laravel' => app()->version(),
            'timezone' => config('app.timezone'),
            'locale' => config('app.locale'),
            'config_cached' => app()->configurationIsCached(),
            'routes_cached' => app()->routesAreCached(),
            'cache_store' => config('cache.default'),
            'session_driver' => config('session.driver'),
            'mailer' => config('mail.default'),
            'cover_disk' => config('catalog.cover_disk'),
            'market_enabled' => (bool) config('market.enabled'),
            'server_time' => now()->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function php(): array
    {
        $gd = function_exists('gd_info') ? gd_info() : [];

        return [
            'version' => PHP_VERSION,
            'memory_limit' => ini_get('memory_limit'),
            'upload_max_filesize' => ini_get('upload_max_filesize'),
            'post_max_size' => ini_get('post_max_size'),
            'max_execution_time' => ini_get('max_execution_time'),
            'extensions' => collect(['gd', 'imagick', 'exif', 'intl', 'mbstring', 'curl', 'fileinfo', 'pdo_mysql', 'pdo_sqlite', 'zip', 'bcmath'])
                ->mapWithKeys(fn (string $name): array => [$name => extension_loaded($name)])
                ->all(),
            'gd_webp' => (bool) ($gd['WebP Support'] ?? false),
            'gd_jpeg' => (bool) ($gd['JPEG Support'] ?? false),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function database(): array
    {
        try {
            $connection = DB::connection();
            $migrator = app('migrator');
            $files = array_keys($migrator->getMigrationFiles([database_path('migrations')]));
            $ran = $migrator->repositoryExists() ? $migrator->getRepository()->getRan() : [];
            $pending = array_values(array_diff($files, $ran));

            return [
                'driver' => $connection->getDriverName(),
                'server_version' => $connection->getPdo()->getAttribute(PDO::ATTR_SERVER_VERSION),
                'migrations_ran' => count($ran),
                'migrations_pending' => count($pending),
                'pending' => $pending,
            ];
        } catch (Throwable $exception) {
            return ['error' => Redactor::clean($exception->getMessage())];
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function queueAndScheduler(): array
    {
        $connection = config('queue.default');
        $table = config('queue.connections.database.table', 'jobs');
        $lastRun = Cache::get(self::HEARTBEAT_KEY);

        return [
            'queue_connection' => $connection,
            'jobs_waiting' => $connection === 'database' && Schema::hasTable($table) ? DB::table($table)->count() : null,
            'oldest_job_waiting_since' => $connection === 'database' && Schema::hasTable($table)
                ? (($createdAt = DB::table($table)->min('created_at')) ? date(DATE_ATOM, (int) $createdAt) : null)
                : null,
            'failed_jobs' => Schema::hasTable('failed_jobs') ? DB::table('failed_jobs')->count() : null,
            'scheduler_last_run' => $lastRun,
            'scheduler_running' => $lastRun !== null && now()->diffInMinutes($lastRun, absolute: true) <= 5,
        ];
    }

    /**
     * Only whether each setting is filled in, never its value.
     *
     * @return array<string, bool>
     */
    private function configured(): array
    {
        return collect([
            'APP_KEY' => 'app.key',
            'TELEGRAM_BOT_TOKEN' => 'services.telegram.token',
            'TELEGRAM_ADMIN_ID' => 'services.telegram.admin_id',
            'TELEGRAM_ADMIN_GROUP_ID' => 'services.telegram.admin_group_id',
            'GOOGLE_BOOKS_KEY' => 'services.google_books.key',
            'ANTHROPIC_API_KEY' => 'services.anthropic.key',
            'CLAUDE_MCP_TOKEN' => 'services.claude_mcp.token',
        ])->map(fn (string $key): bool => filled(config($key)))->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function storage(): array
    {
        $free = @disk_free_space(storage_path());

        return [
            'storage_writable' => is_writable(storage_path('app')),
            'logs_writable' => is_writable(storage_path('logs')),
            'public_storage_link' => is_link(public_path('storage')) || is_dir(public_path('storage')),
            'disk_free_mb' => $free === false ? null : (int) round($free / 1048576),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function services(): array
    {
        return [
            'open_library' => $this->ping(fn () => Http::baseUrl(config('services.open_library.url'))
                ->timeout(5)
                ->get('/search.json', ['q' => 'kitob', 'limit' => 1])),
            'google_books' => $this->ping(fn () => Http::baseUrl(config('services.google_books.url'))
                ->timeout(5)
                ->get('/books/v1/volumes', array_filter(['q' => 'isbn:9780132350884', 'key' => config('services.google_books.key')]))),
            'claude_api' => filled(config('services.anthropic.key'))
                ? $this->ping(fn () => Http::baseUrl(config('services.anthropic.url'))
                    ->timeout(10)
                    ->withHeaders(['x-api-key' => config('services.anthropic.key'), 'anthropic-version' => '2023-06-01'])
                    ->get('/v1/models', ['limit' => 1]))
                : 'no key',
            'telegram_webhook' => $this->telegramWebhook(),
        ];
    }

    /**
     * @param  callable(): \Illuminate\Http\Client\Response  $call
     * @return array<string, mixed>
     */
    private function ping(callable $call): array
    {
        $started = microtime(true);

        try {
            $response = $call();
        } catch (ConnectionException $exception) {
            return ['reachable' => false, 'error' => Redactor::clean($exception->getMessage())];
        }

        return array_filter([
            'reachable' => true,
            'status' => $response->status(),
            'ms' => (int) round((microtime(true) - $started) * 1000),
            'error' => $response->successful() ? null : Redactor::clean((string) ($response->json('error.message') ?? mb_substr($response->body(), 0, 200))),
        ], fn ($value): bool => $value !== null);
    }

    /**
     * @return array<string, mixed>|string
     */
    private function telegramWebhook(): array|string
    {
        $telegram = app(Telegram::class);

        if (! $telegram->hasToken()) {
            return 'no token';
        }

        $info = $telegram->webhookInfo();

        if ($info === null) {
            return ['reachable' => false];
        }

        $url = $info['url'] ?? '';

        return [
            'state' => match (true) {
                $url === '' => 'not set',
                $url === $telegram->webhookUrl() => 'this site',
                default => 'another address',
            },
            'pending_updates' => $info['pending_update_count'] ?? null,
            'last_error' => isset($info['last_error_message']) ? Redactor::clean($info['last_error_message']) : null,
            'last_error_at' => isset($info['last_error_date']) ? date(DATE_ATOM, $info['last_error_date']) : null,
        ];
    }

    /**
     * @return array<string, Type>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'check_services' => $schema->boolean()->description('Also call Open Library, Google Books, the Claude API and Telegram (default true).'),
        ];
    }
}
