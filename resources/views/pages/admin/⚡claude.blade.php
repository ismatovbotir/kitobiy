<?php

use App\Mcp\Servers\KitobiyServer;
use App\Support\Concerns\RequiresSuperAdmin;
use Livewire\Attributes\Renderless;
use Livewire\Component;

/**
 * How Claude Code connects to this site's read-only MCP server (routes/ai.php).
 * The token lives in .env only; the full command reaches the browser only when
 * a super admin asks for it.
 */
new class extends Component {
    use RequiresSuperAdmin;

    /**
     * The `claude mcp add` command, with the token, or null while no token is set.
     */
    #[Renderless]
    public function connectCommand(): ?string
    {
        $token = KitobiyServer::token();

        return $token === null ? null : KitobiyServer::connectCommand($token);
    }

    public function render()
    {
        return $this->view()->layout('layouts::admin')->title(__('Claude'));
    }
};
?>

@php
    $isConfigured = \App\Mcp\Servers\KitobiyServer::token() !== null;
    $tools = [
        'server-health-tool' => __('Server health: PHP, migrations, queue, cron, which keys are set, outside services.'),
        'isbn-lookup-tool' => __('What our catalog, Open Library and Google Books know about up to 10 ISBNs.'),
        'catalog-summary-tool' => __('Catalog counts and missing details, without names or emails.'),
        'recent-errors-tool' => __('The latest errors from the log, with secrets and personal details removed.'),
        'test-set-report-tool' => __('The photo-reading test: books collected, the latest reading and its report.'),
    ];
@endphp

<div>
    <h1 class="font-serif text-3xl font-semibold">{{ __('Claude') }}</h1>
    <p class="mt-2 text-ink-soft">{{ __('Claude Code can read reports about this site through a read-only MCP server. Nothing there changes data, and secrets and personal details are removed from every answer.') }}</p>

    <dl class="mt-6 grid gap-3 sm:grid-cols-2">
        <div class="rounded-xl border border-ink/10 bg-white px-4 py-3">
            <dt class="text-sm text-ink-soft">{{ __('Secret token') }}</dt>
            <dd class="mt-1 font-medium">
                @if ($isConfigured)
                    <span class="rounded-full bg-green-100 px-2 py-0.5 text-xs font-medium text-green-800">{{ __('Set') }}</span>
                @else
                    <span class="rounded-full bg-red-100 px-2 py-0.5 text-xs font-medium text-red-800">{{ __('Missing') }}</span>
                @endif
            </dd>
        </div>
        <div class="rounded-xl border border-ink/10 bg-white px-4 py-3">
            <dt class="text-sm text-ink-soft">{{ __('Address') }}</dt>
            <dd class="mt-1 font-medium break-all">{{ \App\Mcp\Servers\KitobiyServer::url() }}</dd>
        </div>
    </dl>

    <section class="mt-10 rounded-xl border border-ink/10 bg-white p-4 sm:p-6">
        <h2 class="font-serif text-2xl font-semibold">{{ __('Connect Claude Code') }}</h2>

        @if ($isConfigured)
            <p class="mt-1 text-sm text-ink-soft">{{ __('Run this command once in your own terminal. It contains the secret token: do not paste it into a chat, a message or a document.') }}</p>

            <div x-data="{ command: null, copied: false }" class="mt-4">
                <button type="button" x-show="command === null" x-on:click="command = await $wire.connectCommand()"
                        class="min-h-11 cursor-pointer rounded-lg border border-accent px-3 text-sm font-medium text-accent hover:bg-accent hover:text-white">{{ __('Show command') }}</button>

                <div x-show="command !== null" x-cloak>
                    <pre class="overflow-x-auto rounded-lg bg-ink px-3 py-2 text-sm text-paper"><code x-text="command"></code></pre>
                    <div class="mt-2 flex flex-wrap gap-x-4 gap-y-2 text-sm">
                        <button type="button" class="link"
                                x-on:click="navigator.clipboard.writeText(command); copied = true; setTimeout(() => copied = false, 2000)">
                            <span x-show="! copied">{{ __('Copy') }}</span>
                            <span x-show="copied" x-cloak>{{ __('Copied!') }}</span>
                        </button>
                        <button type="button" class="text-ink-soft hover:text-ink" x-on:click="command = null">{{ __('Hide') }}</button>
                    </div>
                </div>
            </div>

            <p class="mt-4 text-xs text-ink-soft">{{ __('To stop access, change or remove CLAUDE_MCP_TOKEN in the .env file and run php artisan config:cache.') }}</p>
        @else
            <p class="mt-1 text-sm text-ink-soft">{{ __('Add a secret token of at least :count characters to the .env file, then run php artisan config:cache and open this page again.', ['count' => \App\Mcp\Servers\KitobiyServer::MIN_TOKEN_LENGTH]) }}</p>
            <pre class="mt-3 overflow-x-auto rounded-lg bg-paper px-3 py-2 text-sm">php -r "echo bin2hex(random_bytes(32));"</pre>
            <pre class="mt-2 overflow-x-auto rounded-lg bg-paper px-3 py-2 text-sm">CLAUDE_MCP_TOKEN=…</pre>
        @endif
    </section>

    <section class="mt-6 rounded-xl border border-ink/10 bg-white p-4 sm:p-6">
        <h2 class="font-serif text-2xl font-semibold">{{ __('What Claude can read') }}</h2>
        <ul class="mt-3 divide-y divide-ink/10">
            @foreach ($tools as $name => $description)
                <li class="py-2">
                    <code class="text-sm font-medium">{{ $name }}</code>
                    <p class="text-sm text-ink-soft">{{ $description }}</p>
                </li>
            @endforeach
        </ul>
    </section>
</div>
