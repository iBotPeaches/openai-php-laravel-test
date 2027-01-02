<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use OpenAI\Contracts\ClientContract;
use OpenAI\Responses\Responses\Output\OutputFileSearchToolCall;
use OpenAI\Responses\Responses\Output\OutputWebSearchToolCall;
use Throwable;

/**
 * Live test for openai-php/client#970: the `name` of a web search source that
 * is one of OpenAI's own feeds, and the `vector_store_id` of a file search result.
 */
class ResponsesSearchSourcesTest extends Command
{
    protected $signature = 'app:responses-search-sources-test
        {--model=gpt-5.4-mini : Model to use for both searches}
        {--web-input=What is the weather in Tampa, Florida right now? Use web search. : Prompt meant to make web search use an OpenAI feed (weather, sports, finance)}
        {--stores=2 : Number of vector stores to search, 1 or 2 (one file each)}
        {--skip-web : Skip the web search part}
        {--skip-file : Skip the file search part}';

    protected $description = 'Test that web search sources keep their name (type "api") and file search results keep their vector_store_id, on create and stream.';

    private const WEB_INCLUDE = ['web_search_call.action.sources'];

    private const FILE_INCLUDE = ['file_search_call.results'];

    private int $failures = 0;

    private bool $sawNamedSource = false;

    /** @var array<string, true> */
    private array $seenStoreIds = [];

    public function handle(ClientContract $client): int
    {
        $responseIds = [];
        $storeIds = [];
        $fileIds = [];

        set_error_handler(function (int $severity, string $message, string $file, int $line): bool {
            $this->failures++;
            $this->error("✘ PHP warning: {$message} at {$file}:{$line}");

            return true;
        }, E_WARNING | E_NOTICE | E_DEPRECATED);

        try {
            if (! $this->option('skip-web')) {
                $this->webSearch($client, $responseIds);
            }

            if (! $this->option('skip-file')) {
                $this->fileSearch($client, $responseIds, $storeIds, $fileIds);
            }
        } catch (Throwable $e) {
            $this->failures++;
            $this->error('✘ '.$e::class.': '.$e->getMessage());
            $this->line($e->getFile().':'.$e->getLine());
        } finally {
            restore_error_handler();
            $this->info('--- Cleanup ---');
            $this->cleanup(fn (string $id) => $client->responses()->delete($id), $responseIds);
            $this->cleanup(fn (string $id) => $client->vectorStores()->delete($id), $storeIds);
            $this->cleanup(fn (string $id) => $client->files()->delete($id), $fileIds);
        }

        if ($this->failures > 0) {
            $this->error("{$this->failures} check(s) failed.");

            return self::FAILURE;
        }

        $this->info('All checks passed.');

        return self::SUCCESS;
    }

    /**
     * @param  array<int, string>  $responseIds
     */
    private function webSearch(ClientContract $client, array &$responseIds): void
    {
        $parameters = [
            'model' => $this->option('model'),
            'reasoning' => ['effort' => 'low'],
            'tools' => [['type' => 'web_search']],
            'tool_choice' => 'required',
            'include' => self::WEB_INCLUDE,
            'input' => $this->option('web-input'),
        ];

        $this->info('--- Web search: create ---');
        $response = $client->responses()->create($parameters);
        $responseIds[] = $response->id;
        $this->line($response->id.': '.$response->outputText);
        $this->compareWeb(
            $this->raw($response->id, 'web_search_call', self::WEB_INCLUDE),
            $this->only($response->output, OutputWebSearchToolCall::class),
        );

        $this->info('--- Web search: stream ---');
        [$streamedId, $streamed] = $this->stream($client, $parameters, OutputWebSearchToolCall::class, $responseIds);
        $this->compareWeb($this->raw($streamedId, 'web_search_call', self::WEB_INCLUDE), $streamed);

        $this->sawNamedSource
            ? $this->info('✔ saw a source with a name (type "api")')
            : $this->warn('⚠ the API never sent a source with a name, so `name` is untested in this run; try another --web-input');
    }

    /**
     * Two stores with one file each, so the vector_store_id says which store a result is from.
     *
     * @param  array<int, string>  $responseIds
     * @param  array<int, string>  $storeIds
     * @param  array<int, string>  $fileIds
     */
    private function fileSearch(ClientContract $client, array &$responseIds, array &$storeIds, array &$fileIds): void
    {
        $this->info('--- File search: vector stores ---');
        $documents = [
            'zorblax' => 'The Zorblax protocol was invented in 2031 by Mirela Quint. Its default port is 48211.',
            'quindle' => 'The Quindle engine was invented in 2029 by Tobar Nesh. Its default port is 39177.',
        ];

        $documents = array_slice($documents, 0, max(1, min(2, (int) $this->option('stores'))), true);

        /** @var array<string, string> $storeOfFile file id => vector store id */
        $storeOfFile = [];

        foreach ($documents as $name => $text) {
            $path = storage_path("app/search-sources-{$name}.txt");
            file_put_contents($path, $text);

            try {
                $file = $client->files()->upload(['purpose' => 'assistants', 'file' => fopen($path, 'r')]);
            } finally {
                @unlink($path);
            }
            $fileIds[] = $file->id;

            $store = $client->vectorStores()->create(['name' => "search_sources_{$name}_".uniqid(), 'file_ids' => [$file->id]]);
            $storeIds[] = $store->id;
            $storeOfFile[$file->id] = $store->id;
            $this->line("{$name}: file {$file->id} in store {$store->id}");
        }

        foreach ($storeIds as $storeId) {
            for ($i = 0; $i < 60; $i++) {
                $store = $client->vectorStores()->retrieve($storeId);
                if ($store->status === 'completed' && $store->fileCounts->completed >= 1) {
                    break;
                }
                sleep(2);
            }
            $this->check("store {$storeId} indexed its file", $store->status === 'completed' && $store->fileCounts->completed >= 1);
        }

        $parameters = [
            'model' => $this->option('model'),
            'reasoning' => ['effort' => 'low'],
            'tools' => [['type' => 'file_search', 'vector_store_ids' => $storeIds]],
            'tool_choice' => 'required',
            'include' => self::FILE_INCLUDE,
            'input' => 'Using file search, tell me the default port of the Zorblax protocol and of the Quindle engine.',
        ];

        $this->info('--- File search: create ---');
        $response = $client->responses()->create($parameters);
        $responseIds[] = $response->id;
        $this->line($response->id.': '.$response->outputText);
        $this->compareFile(
            $this->raw($response->id, 'file_search_call', self::FILE_INCLUDE),
            $this->only($response->output, OutputFileSearchToolCall::class),
            $storeOfFile,
        );

        $this->info('--- File search: stream ---');
        [$streamedId, $streamed] = $this->stream($client, $parameters, OutputFileSearchToolCall::class, $responseIds);
        $rawStreamed = $this->raw($streamedId, 'file_search_call', self::FILE_INCLUDE);
        // The stream may leave the results out of the item; only compare them when it sent them.
        if (array_filter($streamed, fn (OutputFileSearchToolCall $call): bool => $call->results !== null) === []) {
            $this->warn('⚠ the stream sent no results in its file search items, so only the retrieved shape is known');
        } else {
            $this->compareFile($rawStreamed, $streamed, $storeOfFile);
        }

        count($this->seenStoreIds) === count($storeIds)
            ? $this->info(sprintf('✔ results named all %d store(s)', count($storeIds)))
            : $this->warn(sprintf('⚠ results named %d of %d store(s); the API sent an empty vector_store_id, so only the empty value is proven to be kept', count($this->seenStoreIds), count($storeIds)));
    }

    /**
     * @param  array<int, array<string, mixed>>  $raw
     * @param  array<int, OutputWebSearchToolCall>  $parsed
     */
    private function compareWeb(array $raw, array $parsed): void
    {
        $this->check(sprintf('%d web search call(s), same count as the raw payload (%d)', count($parsed), count($raw)), count($raw) === count($parsed) && $raw !== []);

        foreach ($raw as $index => $rawCall) {
            $call = $parsed[$index] ?? null;
            if ($call === null) {
                continue;
            }

            $rawSources = $rawCall['action']['sources'] ?? [];
            $sources = $call->action?->sources ?? [];
            $types = array_count_values(array_column($rawSources, 'type'));
            $this->line("  [{$index}] raw sources by type: ".json_encode($types));
            $this->check("[{$index}] same number of sources (".count($rawSources).')', count($rawSources) === count($sources));

            // The order is the same within one payload, so the sources pair up by position.
            foreach ($rawSources as $position => $rawSource) {
                if (! array_key_exists('name', $rawSource)) {
                    continue;
                }

                $this->sawNamedSource = true;
                $source = $sources[$position] ?? null;
                $this->line('      raw: '.json_encode($rawSource, JSON_UNESCAPED_SLASHES));
                $this->check("[{$index}] source {$position}: type is {$rawSource['type']}", $source?->type === $rawSource['type']);
                $this->check("[{$index}] source {$position}: name kept ({$rawSource['name']})", $source?->name === $rawSource['name']);
                $this->check("[{$index}] source {$position}: name in toArray()", ($source?->toArray()['name'] ?? null) === $rawSource['name']);
            }

            $unnamed = array_filter($sources, fn (object $source): bool => $source->name === null);
            $this->check("[{$index}] sources without a name leave it out of toArray()", array_filter($unnamed, fn (object $source): bool => array_key_exists('name', $source->toArray())) === []);

            $this->sameItem("[{$index}] web search call", $rawCall, $call->toArray());
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $raw
     * @param  array<int, OutputFileSearchToolCall>  $parsed
     * @param  array<string, string>  $storeOfFile
     */
    private function compareFile(array $raw, array $parsed, array $storeOfFile): void
    {
        $this->check(sprintf('%d file search call(s), same count as the raw payload (%d)', count($parsed), count($raw)), count($raw) === count($parsed) && $raw !== []);

        foreach ($raw as $index => $rawCall) {
            $call = $parsed[$index] ?? null;
            if ($call === null) {
                continue;
            }

            $rawResults = $rawCall['results'] ?? [];
            $results = $call->results ?? [];
            $this->check("[{$index}] same number of results (".count($rawResults).')', count($rawResults) === count($results) && $rawResults !== []);

            foreach ($rawResults as $position => $rawResult) {
                $result = $results[$position] ?? null;
                $rawStoreId = $rawResult['vector_store_id'] ?? null;
                $this->line("      raw: file {$rawResult['file_id']}, vector_store_id ".json_encode($rawStoreId));

                $this->check("[{$index}] result {$position}: the API sent a vector_store_id", is_string($rawStoreId));
                $this->check("[{$index}] result {$position}: vectorStoreId kept", $result?->vectorStoreId === $rawStoreId);
                $this->check("[{$index}] result {$position}: vector_store_id in toArray()", ($result?->toArray()['vector_store_id'] ?? null) === $rawStoreId);

                // What the API puts in the value is not the client's doing, so an empty one is only a warning.
                $rawStoreId === ($storeOfFile[$rawResult['file_id']] ?? false)
                    ? $this->info("✔ [{$index}] result {$position}: it is the store that holds the file")
                    : $this->warn("⚠ [{$index}] result {$position}: the API sent ".json_encode($rawStoreId).', not the store that holds the file ('.($storeOfFile[$rawResult['file_id']] ?? 'unknown').')');

                if (is_string($result?->vectorStoreId) && $result->vectorStoreId !== '') {
                    $this->seenStoreIds[$result->vectorStoreId] = true;
                }
            }

            $this->sameItem("[{$index}] file search call", $rawCall, $call->toArray());
        }
    }

    /**
     * @template T of object
     *
     * @param  array<string, mixed>  $parameters
     * @param  class-string<T>  $class
     * @param  array<int, string>  $responseIds
     * @return array{string, array<int, T>}
     */
    private function stream(ClientContract $client, array $parameters, string $class, array &$responseIds): array
    {
        $items = [];
        $id = '';

        foreach ($client->responses()->createStreamed($parameters) as $event) {
            if ($event->event === 'response.created') {
                $id = $event->response->response->id;
                $responseIds[] = $id;
            }

            if ($event->event === 'response.output_item.done' && $event->response->item instanceof $class) {
                $items[] = $event->response->item;
            }
        }

        $this->line($id);

        return [$id, $items];
    }

    /**
     * The output items of one type exactly as the API sends them.
     *
     * @param  array<int, string>  $include
     * @return array<int, array<string, mixed>>
     */
    private function raw(string $responseId, string $type, array $include): array
    {
        $json = Http::withToken((string) config('openai.api_key'))
            ->timeout(60)
            ->get("https://api.openai.com/v1/responses/{$responseId}", ['include' => $include])
            ->throw()
            ->json();

        return array_values(array_filter($json['output'] ?? [], fn (array $item): bool => ($item['type'] ?? null) === $type));
    }

    /**
     * @template T of object
     *
     * @param  array<int, object>  $items
     * @param  class-string<T>  $class
     * @return array<int, T>
     */
    private function only(array $items, string $class): array
    {
        return array_values(array_filter($items, fn (object $item): bool => $item instanceof $class));
    }

    /**
     * @param  array<string, mixed>  $raw
     * @param  array<string, mixed>  $parsed
     */
    private function sameItem(string $label, array $raw, array $parsed): void
    {
        $rawSorted = $this->sorted($raw);
        $parsedSorted = $this->sorted($parsed);
        $same = $rawSorted === $parsedSorted;
        $this->check("{$label}: toArray() equals the raw item", $same);

        if (! $same) {
            $this->line('      raw:    '.json_encode($rawSorted, JSON_UNESCAPED_SLASHES));
            $this->line('      client: '.json_encode($parsedSorted, JSON_UNESCAPED_SLASHES));
        }
    }

    private function sorted(mixed $value): mixed
    {
        // The API sends 1 where the client holds 1.0.
        if (is_int($value)) {
            return (float) $value;
        }

        if (! is_array($value)) {
            return $value;
        }

        // The API does not send the sources in the same order on every read.
        array_is_list($value)
            ? usort($value, fn (mixed $a, mixed $b): int => json_encode($a) <=> json_encode($b))
            : ksort($value);

        return array_map(fn (mixed $item): mixed => $this->sorted($item), $value);
    }

    /**
     * @param  array<int, string>  $ids
     */
    private function cleanup(callable $delete, array $ids): void
    {
        foreach (array_reverse($ids) as $id) {
            try {
                $delete($id);
            } catch (Throwable $e) {
                $this->warn("cleanup {$id}: ".$e->getMessage());
            }
        }
    }

    private function check(string $label, bool $passed): void
    {
        if (! $passed) {
            $this->failures++;
        }

        $passed ? $this->info('✔ '.$label) : $this->error('✘ '.$label);
    }
}
