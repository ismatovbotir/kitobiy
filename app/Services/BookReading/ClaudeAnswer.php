<?php

namespace App\Services\BookReading;

/**
 * One answer from Claude: the parsed JSON (null when there was none) and what it
 * cost, kept as a BookIntakeReading.
 */
final readonly class ClaudeAnswer
{
    /**
     * @param  array<string, mixed>|null  $data
     */
    public function __construct(
        public string $model,
        public ?array $data,
        public int $inputTokens = 0,
        public int $outputTokens = 0,
        public int $cacheReadTokens = 0,
        public int $cacheWriteTokens = 0,
        public int $durationMs = 0,
        public ?string $stopReason = null,
        public ?string $error = null,
        /** A network problem, rate limit or overload: worth trying again later. */
        public bool $isTemporaryFailure = false,
    ) {}

    public function succeeded(): bool
    {
        return $this->data !== null && $this->error === null;
    }

    /**
     * The price in millionths of a US dollar, from config('services.anthropic.prices').
     * Writing to the prompt cache costs 1.25 times the input price.
     */
    public function costMicros(): int
    {
        $price = config("services.anthropic.prices.{$this->model}");

        if (! is_array($price)) {
            return 0;
        }

        return (int) round(
            $this->inputTokens * $price['input']
            + $this->cacheWriteTokens * $price['input'] * 1.25
            + $this->cacheReadTokens * $price['cache_read']
            + $this->outputTokens * $price['output']
        );
    }

    /**
     * @return array{model: string, input_tokens: int, output_tokens: int, cache_read_tokens: int, cost_micros: int, duration_ms: int, stop_reason: ?string, error: ?string}
     */
    public function toReadingAttributes(): array
    {
        return [
            'model' => $this->model,
            'input_tokens' => $this->inputTokens + $this->cacheWriteTokens,
            'output_tokens' => $this->outputTokens,
            'cache_read_tokens' => $this->cacheReadTokens,
            'cost_micros' => $this->costMicros(),
            'duration_ms' => $this->durationMs,
            'stop_reason' => $this->stopReason,
            'error' => $this->error === null ? null : mb_substr($this->error, 0, 2000),
        ];
    }
}
