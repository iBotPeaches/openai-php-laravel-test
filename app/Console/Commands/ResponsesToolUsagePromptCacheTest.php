<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use OpenAI\Laravel\Facades\OpenAI;
use OpenAI\Responses\Responses\CreateResponse;
use OpenAI\Responses\Responses\RetrieveResponse;

class ResponsesToolUsagePromptCacheTest extends Command
{
    private const FIELDS = ['tool_usage', 'prompt_cache_options', 'prompt_cache_retention', 'prompt_cache_diagnostics'];

    protected $signature = 'app:responses-tool-usage-prompt-cache-test {--model=gpt-6.3-astra} {--image : Also generate an image, to get image_gen tokens in tool_usage}';

    protected $description = 'Test that tool_usage, prompt_cache_options, prompt_cache_retention and prompt_cache_diagnostics of a response are kept when created, retrieved and streamed.';

    private bool $failed = false;

    /** @var array<string, bool> */
    private array $seen = [];

    /** @var array<int, string> */
    private array $ids = [];

    public function handle(): int
    {
        // 1. Nothing asked for: tool_usage is sent, the prompt cache options and diagnostics are not.
        $this->case('plain: raw create, client retrieve');
        $raw = $this->rawCreate($this->request());
        $this->checkResponse('retrieved', OpenAI::responses()->retrieve($raw['id']), $raw);

        $this->case('plain: client create');
        $created = $this->track(OpenAI::responses()->create($this->request()));
        $this->checkResponse('created', $created, $this->raw($created->id));

        // 2. A forced web search: tool_usage.web_search.num_requests is billed apart from usage.
        $this->case('web search: client create and retrieve');
        $search = [
            'model' => $this->option('model'),
            'input' => 'Search the web for the latest stable PHP version and answer in one short sentence.',
            'tools' => [['type' => 'web_search']],
            'tool_choice' => 'required',
        ];
        $created = $this->track(OpenAI::responses()->create($search));
        $raw = $this->raw($created->id);
        $this->checkResponse('created', $created, $raw);
        $this->checkResponse('retrieved', OpenAI::responses()->retrieve($created->id), $raw);

        // The API does not count a request for every forced search, so this is no failure of the client.
        if ($created->toolUsage?->webSearch->numRequests === 0) {
            $this->warn('  note the API reported no web search request this time: run again to test a count above zero');
        }

        // 3. Prompt cache options and retention.
        $this->case('prompt cache options: client create and retrieve');
        $run = (string) Str::uuid();
        $cached = [
            'model' => $this->option('model'),
            'input' => $this->messages("Run {$run}."),
            'prompt_cache_options' => ['mode' => 'implicit', 'ttl' => '30m'],
            'prompt_cache_retention' => '24h',
        ];
        $first = $this->track(OpenAI::responses()->create($cached));
        $raw = $this->raw($first->id);
        $this->checkResponse('created', $first, $raw);
        $this->checkResponse('retrieved', OpenAI::responses()->retrieve($first->id), $raw);
        $this->check('created ->promptCacheOptions->mode', $first->promptCacheOptions?->mode, 'implicit');
        $this->check('created ->promptCacheOptions->ttl', $first->promptCacheOptions?->ttl, '30m');
        $this->check('created ->promptCacheRetention', $first->promptCacheRetention, '24h');

        // The cache is not readable right away.
        sleep(3);

        // 4. Diagnostics: a hit, two misses that come with a reason and token counts, and a response that does not exist.
        // Each one is sent twice, raw and by the client: the second of a pair has its own change, or it would be a hit.
        $comparisons = [
            'same prompt' => [$cached, $cached],
            'changed first message' => [
                ['input' => $this->messages("Run {$run}!")] + $cached,
                ['input' => $this->messages("Run {$run}?")] + $cached,
            ],
            'changed reasoning effort' => [
                $cached + ['reasoning' => ['effort' => 'low']],
                $cached + ['reasoning' => ['effort' => 'high']],
            ],
        ];

        foreach ($comparisons as $label => [$rawRequest, $clientRequest]) {
            $expectedType = $label === 'same prompt' ? 'cache_hit' : 'cache_miss';
            $rawRequest['prompt_cache_options']['comparison_response_id'] = $first->id;
            $clientRequest['prompt_cache_options']['comparison_response_id'] = $first->id;

            $this->case("diagnostics, {$label}: raw create, client retrieve");
            $raw = $this->rawCreate($rawRequest);
            $this->line('Raw diagnostics: '.json_encode($raw['prompt_cache_diagnostics'] ?? null));
            $retrieved = OpenAI::responses()->retrieve($raw['id']);
            $this->checkResponse('retrieved', $retrieved, $raw);
            $this->check('retrieved ->promptCacheDiagnostics->type', $retrieved->promptCacheDiagnostics?->type, $expectedType);

            $this->case("diagnostics, {$label}: client create");
            $created = $this->track(OpenAI::responses()->create($clientRequest));
            $expected = $this->raw($created->id);
            $this->line('Raw diagnostics: '.json_encode($expected['prompt_cache_diagnostics'] ?? null));
            $this->checkResponse('created', $created, $expected);
            $this->check('created ->promptCacheOptions->comparisonResponseId', $created->promptCacheOptions?->comparisonResponseId, $first->id);
            $this->check('created ->promptCacheDiagnostics->type', $created->promptCacheDiagnostics?->type, $expectedType);

            if ($expectedType === 'cache_miss') {
                $this->check('created ->promptCacheDiagnostics->reason is set', $created->promptCacheDiagnostics?->reason !== null, true);
                $this->check('created ->promptCacheDiagnostics->cacheMissedTokens > 0', ($created->promptCacheDiagnostics?->cacheMissedTokens ?? 0) > 0, true);
            }
        }

        $this->case('diagnostics, unknown comparison response: client create');
        $created = $this->track(OpenAI::responses()->create($this->request() + [
            'prompt_cache_options' => ['ttl' => '30m', 'comparison_response_id' => 'resp_does_not_exist'],
        ]));
        $this->checkResponse('created', $created, $this->raw($created->id));
        $this->check('created ->promptCacheDiagnostics->type', $created->promptCacheDiagnostics?->type, 'comparison_response_not_found');

        // 5. Streamed.
        $this->case('prompt cache options and web search: client stream');
        $completed = false;
        $stream = OpenAI::responses()->createStreamed($search + [
            'prompt_cache_options' => ['ttl' => '30m', 'comparison_response_id' => $first->id],
        ]);

        foreach ($stream as $event) {
            if ($event->event !== 'response.completed') {
                continue;
            }

            $completed = true;
            $response = $this->track($event->response->response);
            $this->checkResponse('streamed', $response, $this->raw($response->id));
        }

        $this->check('streamed response.completed seen', $completed, true);

        // 6. Image generation: slow and billed, so only when asked for.
        if ($this->option('image')) {
            $this->case('image generation: client create and retrieve');
            $created = $this->track(OpenAI::responses()->create([
                'model' => $this->option('model'),
                'input' => 'Generate a tiny image of a single red dot on a white background.',
                'tools' => [['type' => 'image_generation', 'size' => '1024x1024', 'quality' => 'low']],
                'tool_choice' => 'required',
            ]));
            $raw = $this->raw($created->id);
            $this->checkResponse('created', $created, $raw);
            $this->checkResponse('retrieved', OpenAI::responses()->retrieve($created->id), $raw);
            $this->check('created ->toolUsage->imageGen->totalTokens > 0', ($created->toolUsage?->imageGen->totalTokens ?? 0) > 0, true);
        }

        // A field the API never sent was not tested at all.
        $this->newLine();

        foreach (self::FIELDS as $field) {
            $this->check("the API sent {$field} at least once", $this->seen[$field] ?? false, true);
        }

        foreach ($this->ids as $id) {
            OpenAI::responses()->delete($id);
        }

        return $this->failed ? self::FAILURE : self::SUCCESS;
    }

    private function case(string $title): void
    {
        $this->newLine();
        $this->line("Case: {$title}");
    }

    /**
     * @return array<string, mixed>
     */
    private function request(): array
    {
        return [
            'model' => $this->option('model'),
            'input' => 'Run '.Str::uuid().'. Say hello in one short sentence.',
        ];
    }

    /**
     * A conversation long enough to be cached. The API only explains a miss when the input is a list of messages.
     *
     * @return array<int, array{role: string, content: string}>
     */
    private function messages(string $opening): array
    {
        $filler = str_repeat('The quick brown fox jumps over the lazy dog near the quiet river bank. ', 400);

        return [
            ['role' => 'user', 'content' => "{$opening} Remember this filler text.\n\n{$filler}"],
            ['role' => 'assistant', 'content' => 'Ok.'],
            ['role' => 'user', 'content' => 'Say hello in one short sentence.'],
        ];
    }

    /**
     * @param  array<string, mixed>  $request
     * @return array<string, mixed>
     */
    private function rawCreate(array $request): array
    {
        $raw = Http::withToken(config('openai.api_key'))
            ->timeout(180)
            ->post('https://api.openai.com/v1/responses', $request)
            ->throw()
            ->json();

        $this->ids[] = $raw['id'];

        return $raw;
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

    private function track(CreateResponse $response): CreateResponse
    {
        $this->ids[] = $response->id;

        return $response;
    }

    /**
     * @param  array<string, mixed>  $raw
     */
    private function checkResponse(string $label, CreateResponse|RetrieveResponse $response, array $raw): void
    {
        $array = $response->toArray();

        foreach (self::FIELDS as $field) {
            $expected = $raw[$field] ?? null;

            if ($expected !== null) {
                $this->seen[$field] = true;
            }

            $property = Str::camel($field);
            $value = $response->{$property};
            $actual = is_object($value) ? $value->toArray() : $value;

            $this->sort($actual);
            $this->sort($expected);
            $this->check("{$label} ->{$property}", $actual, $expected);

            // Nothing the API sent may be dropped, and nothing it did not send may be invented.
            $inArray = $array[$field] ?? null;
            $this->sort($inArray);
            $this->check("{$label} toArray()[{$field}]", $inArray, $expected);
            $this->check("{$label} toArray() has {$field}", array_key_exists($field, $array), $expected !== null);
        }

        $this->checkProperties($label, $response, $raw);
    }

    /**
     * The typed properties, one by one, against what the API sent.
     *
     * @param  array<string, mixed>  $raw
     */
    private function checkProperties(string $label, CreateResponse|RetrieveResponse $response, array $raw): void
    {
        $usage = $raw['tool_usage'] ?? null;

        if (is_array($usage)) {
            $image = $usage['image_gen'];
            $imageGen = $response->toolUsage?->imageGen;

            $this->check("{$label} ->toolUsage->webSearch->numRequests", $response->toolUsage?->webSearch->numRequests, $usage['web_search']['num_requests']);
            $this->check("{$label} ->toolUsage->imageGen->inputTokens", $imageGen?->inputTokens, $image['input_tokens']);
            $this->check("{$label} ->toolUsage->imageGen->outputTokens", $imageGen?->outputTokens, $image['output_tokens']);
            $this->check("{$label} ->toolUsage->imageGen->totalTokens", $imageGen?->totalTokens, $image['total_tokens']);
            $this->check("{$label} ->toolUsage->imageGen->inputTokensDetails->imageTokens", $imageGen?->inputTokensDetails->imageTokens, $image['input_tokens_details']['image_tokens']);
            $this->check("{$label} ->toolUsage->imageGen->inputTokensDetails->textTokens", $imageGen?->inputTokensDetails->textTokens, $image['input_tokens_details']['text_tokens']);
            $this->check("{$label} ->toolUsage->imageGen->outputTokensDetails->imageTokens", $imageGen?->outputTokensDetails?->imageTokens, $image['output_tokens_details']['image_tokens'] ?? null);
            $this->check("{$label} ->toolUsage->imageGen->outputTokensDetails->textTokens", $imageGen?->outputTokensDetails?->textTokens, $image['output_tokens_details']['text_tokens'] ?? null);
            $this->check("{$label} ->toolUsage->imageGen->cachedTokens", $imageGen?->cachedTokens, $image['cached_tokens'] ?? null);
            $this->check("{$label} ->toolUsage->imageGen->cachedTokensDetails->cachedImageTokens", $imageGen?->cachedTokensDetails?->cachedImageTokens, $image['cached_tokens_details']['cached_image_tokens'] ?? null);
            $this->check("{$label} ->toolUsage->imageGen->cachedTokensDetails->cachedTextTokens", $imageGen?->cachedTokensDetails?->cachedTextTokens, $image['cached_tokens_details']['cached_text_tokens'] ?? null);
        }

        $diagnostics = $raw['prompt_cache_diagnostics'] ?? null;

        if (is_array($diagnostics)) {
            $this->check("{$label} ->promptCacheDiagnostics->type", $response->promptCacheDiagnostics?->type, $diagnostics['type']);
            $this->check("{$label} ->promptCacheDiagnostics->reason", $response->promptCacheDiagnostics?->reason, $diagnostics['reason'] ?? null);
            $this->check("{$label} ->promptCacheDiagnostics->cacheMissedTokens", $response->promptCacheDiagnostics?->cacheMissedTokens, $diagnostics['cache_missed_tokens'] ?? null);
            $this->check("{$label} ->promptCacheDiagnostics->comparisonReusableTokens", $response->promptCacheDiagnostics?->comparisonReusableTokens, $diagnostics['comparison_reusable_tokens'] ?? null);
        }
    }

    /**
     * The order of the keys is not part of what the API sends.
     */
    private function sort(mixed &$array): void
    {
        if (! is_array($array)) {
            return;
        }

        ksort($array);

        foreach ($array as &$value) {
            $this->sort($value);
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
