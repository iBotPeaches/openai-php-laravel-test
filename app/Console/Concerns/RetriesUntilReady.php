<?php

namespace App\Console\Concerns;

use OpenAI\Exceptions\ErrorException;
use RuntimeException;

trait RetriesUntilReady
{
    /**
     * Retry a read until it is ready, because reads that follow a write are eventually consistent.
     *
     * The wait starts at $seconds and is multiplied by $backoff after each attempt, up to $maxSeconds.
     *
     * @template TResult
     *
     * @param  callable(): TResult  $read
     * @param  (callable(TResult): bool)|null  $ready
     * @param  (callable(ErrorException): bool)|null  $retryIf
     * @return TResult
     */
    protected function eventually(
        callable $read,
        ?callable $ready = null,
        int $attempts = 10,
        float $seconds = 2,
        ?callable $retryIf = null,
        float $backoff = 1.0,
        float $maxSeconds = 30,
    ): mixed {
        $ready ??= static fn (): bool => true;
        $retryIf ??= static fn (): bool => true;
        $delay = (float) $seconds;

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            try {
                $result = $read();

                if ($ready($result)) {
                    return $result;
                }

                $status = $result->status ?? null;
            } catch (ErrorException $e) {
                if ($attempt === $attempts || ! $retryIf($e)) {
                    throw $e;
                }

                $status = $e->getMessage();
            }

            if ($attempt === $attempts) {
                break;
            }

            $wait = min($delay, $maxSeconds);
            $this->comment("Waiting {$wait}s (attempt {$attempt} of {$attempts})...".($status !== null ? " [{$status}]" : ''));
            usleep((int) ($wait * 1_000_000));
            $delay *= $backoff;
        }

        throw new RuntimeException('The resource never became ready.');
    }
}
