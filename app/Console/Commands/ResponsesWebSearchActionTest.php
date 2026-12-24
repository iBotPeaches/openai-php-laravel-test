<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use OpenAI\Contracts\ClientContract;
use OpenAI\Responses\Responses\Output\OutputWebSearchToolCall;
use Throwable;

class ResponsesWebSearchActionTest extends Command
{
    protected $signature = 'app:responses-web-search-action-test
        {--model=gpt-5.4-mini : Reasoning model to use, as only those open pages and search inside them}
        {--page-url=https://connortumbleson.com/ : Page the model is asked to open and search inside}
        {--pattern=Apktool : Text the model is asked to find in the page}';

    protected $description = 'Test that web search actions (search, open_page, find_in_page) keep their queries, url and pattern on create, retrieve, stream and input item listing.';

    private const INCLUDE = ['web_search_call.action.sources'];

    private int $failures = 0;

    /** @var array<string, true> */
    private array $seenTypes = [];

    public function handle(ClientContract $client): int
    {
        $responseIds = [];

        set_error_handler(function (int $severity, string $message, string $file, int $line): bool {
            $this->failures++;
            $this->error("✘ PHP warning: {$message} at {$file}:{$line}");

            return true;
        }, E_WARNING | E_NOTICE | E_DEPRECATED);

        $parameters = [
            'model' => $this->option('model'),
            'reasoning' => ['effort' => 'low'],
            'tools' => [['type' => 'web_search']],
            'include' => self::INCLUDE,
            'input' => sprintf(
                'Do these three things with the web search tool, in order, and do not skip any: '
                .'1) search the web for "Connor Tumbleson blog", '
                .'2) open the page %s, '
                .'3) use find in page to look for "%s" inside that page. '
                .'Then tell me in one sentence what you found.',
                $this->option('page-url'),
                $this->option('pattern'),
            ),
        ];

        try {
            $this->info('--- Create response ---');
            $response = $client->responses()->create($parameters);
            $responseIds[] = $response->id;
            $this->line($response->id.': '.$response->outputText);
            $raw = $this->rawCalls("responses/{$response->id}", 'output');
            $this->compare($raw, $this->calls($response->output));

            $this->info('--- Retrieve response ---');
            // retrieve() takes no parameters, so the sources cannot be asked for here.
            $retrieved = $client->responses()->retrieve($response->id);
            $this->compare($this->rawCalls("responses/{$response->id}", 'output', include: false), $this->calls($retrieved->output));

            $this->info('--- Follow up response, list its input items ---');
            $followUp = $client->responses()->create([
                'model' => $this->option('model'),
                'reasoning' => ['effort' => 'low'],
                'previous_response_id' => $response->id,
                'input' => 'Thanks. Reply with just the word done.',
            ]);
            $responseIds[] = $followUp->id;
            $items = $client->responses()->list($followUp->id, ['include' => self::INCLUDE, 'limit' => 100]);
            $this->compare(
                $this->rawCalls("responses/{$followUp->id}/input_items", 'data', ['limit' => 100]),
                $this->calls($items->data),
            );

            $this->info('--- Streamed response ---');
            $streamed = [];
            $streamedId = null;
            foreach ($client->responses()->createStreamed($parameters) as $event) {
                if ($event->event === 'response.created') {
                    $streamedId = $event->response->response->id;
                    $responseIds[] = $streamedId;
                }

                if ($event->event === 'response.output_item.done' && $event->response->item instanceof OutputWebSearchToolCall) {
                    $streamed[] = $event->response->item;
                }
            }
            $this->line((string) $streamedId);
            $this->compare($this->rawCalls("responses/{$streamedId}", 'output'), $streamed);

            $this->info('--- Action types seen ---');
            foreach (['search', 'open_page', 'find_in_page'] as $type) {
                isset($this->seenTypes[$type])
                    ? $this->info("✔ saw a {$type} action")
                    : $this->warn("⚠ the model never made a {$type} action, so it is untested in this run");
            }
        } catch (Throwable $e) {
            $this->failures++;
            $this->error('✘ '.$e::class.': '.$e->getMessage());
            $this->line($e->getFile().':'.$e->getLine());
        } finally {
            restore_error_handler();
            $this->info('--- Cleanup ---');
            foreach (array_reverse($responseIds) as $id) {
                try {
                    $client->responses()->delete($id);
                } catch (Throwable $e) {
                    $this->warn('cleanup: '.$e->getMessage());
                }
            }
        }

        if ($this->failures > 0) {
            $this->error("{$this->failures} check(s) failed.");

            return self::FAILURE;
        }

        $this->info('All checks passed.');

        return self::SUCCESS;
    }

    /**
     * Compare what the API sent with what the client kept, one web search call at a time.
     *
     * @param  array<int, array<string, mixed>>  $raw
     * @param  array<int, OutputWebSearchToolCall>  $parsed
     */
    private function compare(array $raw, array $parsed): void
    {
        $this->check(sprintf('%d web search call(s), same count as the raw payload (%d)', count($parsed), count($raw)), count($raw) === count($parsed) && $raw !== []);

        foreach ($raw as $index => $rawCall) {
            $call = $parsed[$index] ?? null;
            if ($call === null) {
                continue;
            }

            $rawAction = $rawCall['action'] ?? [];
            $type = $rawAction['type'] ?? 'none';
            $this->seenTypes[$type] = true;

            $summary = $rawAction;
            if (isset($summary['sources'])) {
                $summary['sources'] = count($summary['sources']).' source(s)';
            }
            $this->line("  [{$index}] raw: ".json_encode($summary, JSON_UNESCAPED_SLASHES));

            $action = $call->action;
            $this->check("[{$index}] {$type}: type", $action?->type === $type);

            foreach (['query' => 'query', 'queries' => 'queries', 'url' => 'url', 'pattern' => 'pattern'] as $key => $property) {
                if (array_key_exists($key, $rawAction)) {
                    $this->check("[{$index}] {$type}: {$property} kept", $action?->{$property} === $rawAction[$key]);
                }
            }

            $rawSorted = $this->sorted($rawCall);
            $parsedSorted = $this->sorted($call->toArray());
            $same = $rawSorted === $parsedSorted;
            $this->check("[{$index}] {$type}: toArray() equals the raw item", $same);
            if (! $same) {
                $this->line('      raw:    '.json_encode($rawSorted, JSON_UNESCAPED_SLASHES));
                $this->line('      client: '.json_encode($parsedSorted, JSON_UNESCAPED_SLASHES));
            }
        }
    }

    /**
     * @param  array<int, object>  $items
     * @return array<int, OutputWebSearchToolCall>
     */
    private function calls(array $items): array
    {
        return array_values(array_filter($items, fn (object $item): bool => $item instanceof OutputWebSearchToolCall));
    }

    /**
     * The web search calls exactly as the API sends them.
     *
     * @param  array<string, mixed>  $query
     * @return array<int, array<string, mixed>>
     */
    private function rawCalls(string $path, string $key, array $query = [], bool $include = true): array
    {
        $json = Http::withToken((string) config('openai.api_key'))
            ->timeout(60)
            ->get('https://api.openai.com/v1/'.$path, ($include ? ['include' => self::INCLUDE] : []) + $query)
            ->throw()
            ->json();

        return array_values(array_filter($json[$key] ?? [], fn (array $item): bool => ($item['type'] ?? null) === 'web_search_call'));
    }

    private function sorted(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        // The API does not send the sources in the same order on every read.
        array_is_list($value)
            ? usort($value, fn (mixed $a, mixed $b): int => json_encode($a) <=> json_encode($b))
            : ksort($value);

        return array_map(fn (mixed $item): mixed => $this->sorted($item), $value);
    }

    private function check(string $label, bool $passed): void
    {
        if (! $passed) {
            $this->failures++;
        }

        $passed ? $this->info('✔ '.$label) : $this->error('✘ '.$label);
    }
}
