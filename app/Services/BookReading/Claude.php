<?php

namespace App\Services\BookReading;

use Anthropic\Client;
use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\APIException;
use Anthropic\Core\Exceptions\InternalServerException;
use Anthropic\Core\Exceptions\RateLimitException;
use Anthropic\Core\Exceptions\RequestTimeoutException;
use App\Support\Redactor;
use GuzzleHttp\Client as GuzzleClient;

/**
 * Asks Claude for JSON that follows a schema (structured outputs), through the
 * official SDK. Never throws: failures come back as a ClaudeAnswer with an error,
 * so every attempt can be recorded. Tests swap this class for a fake.
 */
class Claude
{
    public const int MAX_OUTPUT_TOKENS = 16000;

    public function isConfigured(): bool
    {
        return filled(config('services.anthropic.key'));
    }

    /**
     * @param  list<array<string, mixed>>  $content  Text and image blocks of the user message.
     * @param  array<string, mixed>  $schema  JSON schema of the answer.
     */
    public function structured(string $model, string $system, array $content, array $schema, ?string $effort = null): ClaudeAnswer
    {
        if (! $this->isConfigured()) {
            return new ClaudeAnswer($model, null, error: 'ANTHROPIC_API_KEY is not set.');
        }

        $started = hrtime(true);
        $outputConfig = ['format' => ['type' => 'json_schema', 'schema' => $schema]];

        if (filled($effort)) {
            $outputConfig['effort'] = $effort;
        }

        try {
            $message = $this->client()->messages->create(
                maxTokens: self::MAX_OUTPUT_TOKENS,
                model: $model,
                system: [['type' => 'text', 'text' => $system, 'cacheControl' => ['type' => 'ephemeral']]],
                messages: [['role' => 'user', 'content' => $content]],
                outputConfig: $outputConfig,
            );
        } catch (APIException $exception) {
            return new ClaudeAnswer(
                $model,
                null,
                durationMs: $this->millisecondsSince($started),
                error: Redactor::clean(class_basename($exception).': '.$exception->getMessage()),
                isTemporaryFailure: $exception instanceof APIConnectionException
                    || $exception instanceof RateLimitException
                    || $exception instanceof RequestTimeoutException
                    || $exception instanceof InternalServerException,
            );
        }

        $text = '';

        foreach ($message->content as $block) {
            if ($block->type === 'text') {
                $text .= $block->text;
            }
        }

        $data = json_decode($text, true);
        $usage = $message->usage;
        $stopReason = $message->stopReason;
        $error = match (true) {
            $stopReason === 'refusal' => 'The model declined to read these photos.',
            $stopReason === 'max_tokens' => 'The answer was cut off (max_tokens).',
            ! is_array($data) => 'The answer was not valid JSON.',
            default => null,
        };

        return new ClaudeAnswer(
            $model,
            $error === null ? $data : null,
            inputTokens: $usage->inputTokens,
            outputTokens: $usage->outputTokens,
            cacheReadTokens: (int) $usage->cacheReadInputTokens,
            cacheWriteTokens: (int) $usage->cacheCreationInputTokens,
            durationMs: $this->millisecondsSince($started),
            stopReason: $stopReason,
            error: $error,
        );
    }

    private function client(): Client
    {
        return new Client(
            apiKey: config('services.anthropic.key'),
            baseUrl: config('services.anthropic.url'),
            requestOptions: [
                'transporter' => new GuzzleClient(['timeout' => (float) config('services.anthropic.timeout')]),
                'maxRetries' => 2,
            ],
        );
    }

    private function millisecondsSince(int|float $started): int
    {
        return (int) round((hrtime(true) - $started) / 1_000_000);
    }
}
