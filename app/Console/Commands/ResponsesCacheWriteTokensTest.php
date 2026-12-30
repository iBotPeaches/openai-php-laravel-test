<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use OpenAI\Laravel\Facades\OpenAI;
use OpenAI\Responses\Responses\CreateResponse;
use OpenAI\Responses\Responses\RetrieveResponse;

class ResponsesCacheWriteTokensTest extends Command
{
    protected $signature = 'app:responses-cache-write-tokens-test {--model=gpt-6.3-astra}';

    protected $description = 'Test that the cache write tokens of a response (usage.input_tokens_details) are kept when created, retrieved and streamed.';

    private bool $failed = false;

    private bool $sawCacheWrite = false;

    public function handle(): int
    {
        // 1. The API creates, the client retrieves: both must report the same usage.
        $this->newLine();
        $this->line('Case: raw create, client retrieve');

        $raw = Http::withToken(config('openai.api_key'))
            ->post('https://api.openai.com/v1/responses', $this->request())
            ->throw()
            ->json();

        $this->line('Raw usage: '.json_encode($raw['usage'] ?? null));
        $this->checkResponse('retrieved', OpenAI::responses()->retrieve($raw['id']), $raw);
        OpenAI::responses()->delete($raw['id']);

        // 2. The client creates twice with one prompt: a cache write, then a cache read.
        $request = $this->request();

        foreach (['first (cache write)', 'second (cache read)'] as $label) {
            $this->newLine();
            $this->line("Case: client create, {$label}");

            $created = OpenAI::responses()->create($request);
            $expected = $this->raw($created->id);

            $this->line('Raw usage: '.json_encode($expected['usage'] ?? null));
            $this->checkResponse('created', $created, $expected);
            OpenAI::responses()->delete($created->id);

            // The cache is not readable right away.
            sleep(3);
        }

        // 3. Streamed.
        $this->newLine();
        $this->line('Case: client stream');

        $completed = false;

        foreach (OpenAI::responses()->createStreamed($this->request()) as $event) {
            if ($event->event !== 'response.completed') {
                continue;
            }

            $completed = true;
            $response = $event->response->response;
            $expected = $this->raw($response->id);

            $this->line('Raw usage: '.json_encode($expected['usage'] ?? null));
            $this->checkResponse('streamed', $response, $expected);
            OpenAI::responses()->delete($response->id);
        }

        $this->check('streamed response.completed seen', $completed, true);

        $this->newLine();
        $this->check('the API sent cache_write_tokens at least once', $this->sawCacheWrite, true);

        return $this->failed ? self::FAILURE : self::SUCCESS;
    }

    /**
     * A prompt long enough to be cached, and new on every call so that it is written, not read.
     *
     * @return array<string, mixed>
     */
    private function request(): array
    {
        $filler = str_repeat('The quick brown fox jumps over the lazy dog near the quiet river bank. ', 400);

        // The long text has to be in the input: instructions alone are not reported as a cache write.
        return [
            'model' => $this->option('model'),
            'input' => 'Run '.Str::uuid().". Ignore the following filler text.\n\n".$filler."\n\nSay hello in one short sentence.",
        ];
    }

    /**
     * What the API really sends, without the client in between.
     *
     * @return array<string, mixed>
     */
    private function raw(string $id): array
    {
        return Http::withToken(config('openai.api_key'))
            ->get("https://api.openai.com/v1/responses/{$id}")
            ->throw()
            ->json();
    }

    /**
     * @param  array<string, mixed>  $raw
     */
    private function checkResponse(string $label, CreateResponse|RetrieveResponse $response, array $raw): void
    {
        $expected = $raw['usage']['input_tokens_details'] ?? null;
        $details = $response->usage?->inputTokensDetails;

        if (! is_array($expected) || $details === null) {
            $this->failed = true;
            $this->error("  FAIL {$label}: no usage.input_tokens_details (raw: ".json_encode($expected).')');

            return;
        }

        if (($expected['cache_write_tokens'] ?? 0) > 0) {
            $this->sawCacheWrite = true;
        }

        $split = $expected['cache_write_tokens_details'] ?? null;

        $this->check("{$label} ->cachedTokens", $details->cachedTokens, $expected['cached_tokens']);
        $this->check("{$label} ->cacheWriteTokens", $details->cacheWriteTokens, $expected['cache_write_tokens'] ?? null);
        $this->check("{$label} ->cacheWriteTokensDetails->ttl30mTokens", $details->cacheWriteTokensDetails?->ttl30mTokens, $split['ttl_30m_tokens'] ?? null);
        $this->check("{$label} ->cacheWriteTokensDetails->ttl12hTokens", $details->cacheWriteTokensDetails?->ttl12hTokens, $split['ttl_12h_tokens'] ?? null);

        // Nothing the API sent may be dropped, and nothing it did not send may be invented.
        $array = $response->toArray()['usage']['input_tokens_details'] ?? [];
        $this->sort($array);
        $this->sort($expected);

        $this->check("{$label} toArray()[usage][input_tokens_details]", $array, $expected);
    }

    /**
     * The order of the keys is not part of what the API sends.
     *
     * @param  array<string, mixed>  $array
     */
    private function sort(array &$array): void
    {
        ksort($array);

        foreach ($array as &$value) {
            if (is_array($value)) {
                $this->sort($value);
            }
        }
    }

    private function check(string $label, mixed $actual, mixed $expected): void
    {
        if ($actual === $expected) {
            $this->info("  ok   {$label}: ".json_encode($actual));

            return;
        }

        $this->failed = true;
        $this->error("  FAIL {$label}: got ".json_encode($actual).', expected '.json_encode($expected));
    }
}
