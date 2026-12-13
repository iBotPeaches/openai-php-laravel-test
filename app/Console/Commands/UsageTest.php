<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use OpenAI;
use OpenAI\Contracts\ClientContract;
use OpenAI\Responses\Usage\UsageAudioSpeechesResult;
use OpenAI\Responses\Usage\UsageAudioTranscriptionsResult;
use OpenAI\Responses\Usage\UsageCodeInterpreterSessionsResult;
use OpenAI\Responses\Usage\UsageCompletionsResult;
use OpenAI\Responses\Usage\UsageCostsResult;
use OpenAI\Responses\Usage\UsageDecisionsResult;
use OpenAI\Responses\Usage\UsageEmbeddingsResult;
use OpenAI\Responses\Usage\UsageFileSearchCallsResult;
use OpenAI\Responses\Usage\UsageImagesResult;
use OpenAI\Responses\Usage\UsageModerationsResult;
use OpenAI\Responses\Usage\UsageResponse;
use OpenAI\Responses\Usage\UsageVectorStoresResult;
use OpenAI\Responses\Usage\UsageWebSearchCallsResult;
use Swis\Laravel\Bridge\PsrHttpClient\Client;
use Throwable;

class UsageTest extends Command
{
    private const BASE_URI = 'https://api.openai.com/v1/organization/';

    /**
     * Client method => [result class, result object, fields to group by].
     */
    private const USAGE = [
        'completions' => [UsageCompletionsResult::class, 'organization.usage.completions.result', ['project_id', 'model']],
        'decisions' => [UsageDecisionsResult::class, 'organization.usage.decisions.result', ['project_id', 'model']],
        'embeddings' => [UsageEmbeddingsResult::class, 'organization.usage.embeddings.result', ['project_id', 'model']],
        'moderations' => [UsageModerationsResult::class, 'organization.usage.moderations.result', ['project_id', 'model']],
        'images' => [UsageImagesResult::class, 'organization.usage.images.result', ['project_id', 'model']],
        'audioSpeeches' => [UsageAudioSpeechesResult::class, 'organization.usage.audio_speeches.result', ['project_id', 'model']],
        'audioTranscriptions' => [UsageAudioTranscriptionsResult::class, 'organization.usage.audio_transcriptions.result', ['project_id', 'model']],
        'vectorStores' => [UsageVectorStoresResult::class, 'organization.usage.vector_stores.result', ['project_id']],
        'codeInterpreterSessions' => [UsageCodeInterpreterSessionsResult::class, 'organization.usage.code_interpreter_sessions.result', ['project_id']],
        'fileSearchCalls' => [UsageFileSearchCallsResult::class, 'organization.usage.file_searches.result', ['project_id', 'vector_store_id']],
        'webSearchCalls' => [UsageWebSearchCallsResult::class, 'organization.usage.web_searches.result', ['project_id', 'model']],
    ];

    protected $signature = 'app:usage-test
        {--admin-key= : Admin API key (defaults to OPENAI_ADMIN_KEY)}
        {--days=7 : How many days back to look}
        {--pages=3 : How many pages to follow in the pagination test}';

    protected $description = 'Test the organization usage and costs endpoints (admin key): costs, pagination, grouping, and all 11 usage endpoints against the raw API response.';

    private string $adminKey;

    private ClientContract $client;

    private int $failures = 0;

    public function handle(): int
    {
        $adminKey = $this->option('admin-key') ?: config('openai.admin_key');

        if (! is_string($adminKey) || $adminKey === '') {
            $this->error('These endpoints need an admin API key: set OPENAI_ADMIN_KEY or pass --admin-key.');

            return self::FAILURE;
        }

        $this->adminKey = $adminKey;
        $this->client = OpenAI::factory()
            ->withApiKey($adminKey)
            ->withOrganization(config('openai.organization'))
            ->withHttpClient(new Client)
            ->make();

        $days = max(1, (int) $this->option('days'));
        $startTime = strtotime("-{$days} days");

        $this->info('--- Costs ---');
        $costs = $this->request('costs', UsageCostsResult::class, 'organization.costs.result', [
            'start_time' => $startTime,
            'limit' => $days,
        ]);
        if ($costs !== null) {
            $total = 0.0;
            foreach ($costs->data as $bucket) {
                foreach ($bucket->results as $result) {
                    $total += $result->amount->value;
                    $this->check('amount is a float', is_float($result->amount->value));
                    $this->check('line item is null when not grouped', $result->lineItem === null);
                }
            }
            $this->info('total: '.number_format($total, 4).' over '.count($costs->data).' buckets');
            $this->check('at most `limit` buckets', count($costs->data) <= $days);
        }

        $this->newLine();
        $this->info('--- Costs grouped by line_item and project_id ---');
        $grouped = $this->request('costs', UsageCostsResult::class, 'organization.costs.result', [
            'start_time' => $startTime,
            'limit' => $days,
            'group_by' => ['line_item', 'project_id'],
        ]);
        if ($grouped !== null) {
            $lineItems = [];
            foreach ($grouped->data as $bucket) {
                foreach ($bucket->results as $result) {
                    $this->check('line item is set when grouped', $result->lineItem !== null);
                    $this->check('project id is set when grouped', $result->projectId !== null);
                    $lineItems[$result->lineItem ?? 'null'] = ($lineItems[$result->lineItem ?? 'null'] ?? 0.0) + $result->amount->value;
                }
            }
            arsort($lineItems);
            foreach (array_slice($lineItems, 0, 10, true) as $lineItem => $amount) {
                $this->line('  '.number_format($amount, 4).'  '.$lineItem);
            }
            if ($costs !== null) {
                $this->check('grouped total matches ungrouped total', abs(array_sum($lineItems) - $total) < 0.01);
            }
        }

        $this->newLine();
        $this->info('--- Costs pagination (limit 1) ---');
        $this->paginate($startTime, (int) $this->option('pages'));

        $this->newLine();
        $this->info('--- Completions per hour ---');
        $hourly = $this->request('completions', UsageCompletionsResult::class, 'organization.usage.completions.result', [
            'start_time' => strtotime('-1 day'),
            'bucket_width' => '1h',
            'limit' => 24,
        ]);
        if ($hourly !== null && $hourly->data !== []) {
            $this->check('buckets are one hour wide', $hourly->data[0]->endTime - $hourly->data[0]->startTime <= 3600);
        }

        foreach (self::USAGE as $method => [$class, $object, $groupBy]) {
            $this->newLine();
            $this->info("--- {$method} ---");
            $plain = $this->request($method, $class, $object, [
                'start_time' => $startTime,
                'bucket_width' => '1d',
                'limit' => $days,
            ]);
            foreach ($plain?->data ?? [] as $bucket) {
                foreach ($bucket->results as $result) {
                    $this->check('project id is null when not grouped', $result->projectId === null);
                }
            }

            $this->info("--- {$method} grouped by ".implode(', ', $groupBy).' ---');
            $byGroup = $this->request($method, $class, $object, [
                'start_time' => $startTime,
                'bucket_width' => '1d',
                'limit' => $days,
                'group_by' => $groupBy,
            ]);
            foreach ($byGroup?->data ?? [] as $bucket) {
                foreach ($bucket->results as $result) {
                    $this->check('project id is set when grouped', $result->projectId !== null);
                }
            }
        }

        $this->newLine();
        $this->failures === 0
            ? $this->info('All checks passed.')
            : $this->error("{$this->failures} check(s) failed.");

        return $this->failures === 0 ? self::SUCCESS : self::FAILURE;
    }

    /**
     * Calls one endpoint through the client, checks the response, and compares it with the raw JSON.
     *
     * @param  class-string  $class
     * @param  array<string, mixed>  $parameters
     */
    private function request(string $method, string $class, string $object, array $parameters): ?UsageResponse
    {
        try {
            /** @var UsageResponse $response */
            $response = $this->client->usage()->{$method}($parameters);
        } catch (Throwable $e) {
            $this->failed(get_class($e).': '.$e->getMessage());

            return null;
        }

        $results = array_merge(...array_map(static fn ($bucket): array => $bucket->results, $response->data), ...[[]]);
        $this->info(count($response->data).' buckets / '.count($results).' results / has_more '.var_export($response->hasMore, true).' / request id '.var_export($response->meta()->requestId, true));

        $this->check('object is page', $response->object === 'page');
        $this->check('next page set only when there is more', $response->hasMore === ($response->nextPage !== null));
        $this->check('array access works', $response['has_more'] === $response->hasMore);

        $starts = [];
        foreach ($response->data as $bucket) {
            $starts[] = $bucket->startTime;
            if ($bucket->object !== 'bucket' || $bucket->endTime <= $bucket->startTime) {
                $this->failed("bad bucket: {$bucket->object} {$bucket->startTime}-{$bucket->endTime}");
            }
        }
        $sorted = $starts;
        sort($sorted);
        $this->check('buckets are in ascending order and distinct', $starts === array_values(array_unique($sorted)));

        if ($results === []) {
            $this->warn("no results in this window, {$class} was not exercised");
        } else {
            $this->check('results are '.class_basename($class), array_all($results, static fn ($result): bool => $result instanceof $class));
            $this->check("result object is {$object}", array_all($results, static fn ($result): bool => $result->object === $object));
            $this->line('  first result: '.json_encode(array_filter($results[0]->toArray(), static fn ($value): bool => $value !== null), JSON_UNESCAPED_SLASHES));
        }

        $rebuilt = UsageResponse::from($response->toArray(), $response->meta());
        $this->check('toArray round trip', $rebuilt->toArray() === $response->toArray());

        $this->compareWithRaw($method, $parameters, $response);

        return $response;
    }

    /**
     * Fetches the same page without the client, to spot fields the response classes drop or change.
     *
     * @param  array<string, mixed>  $parameters
     */
    private function compareWithRaw(string $method, array $parameters, UsageResponse $response): void
    {
        $path = $method === 'costs' ? 'costs' : 'usage/'.Str::snake($method);

        $raw = Http::withToken($this->adminKey)
            ->withHeaders(array_filter(['OpenAI-Organization' => config('openai.organization')]))
            ->get(self::BASE_URI.$path.'?'.http_build_query($parameters));

        if (! $raw->successful()) {
            $this->failed("raw request failed with {$raw->status()}: {$raw->body()}");

            return;
        }

        $parsed = $response->toArray();
        $dropped = array_diff(array_keys($raw->json()), array_keys($parsed));
        $changed = [];

        foreach ($raw->json('data') as $i => $rawBucket) {
            $dropped = [...$dropped, ...array_map(static fn (string $key): string => "bucket.{$key}", array_diff(array_keys($rawBucket), array_keys($parsed['data'][$i] ?? [])))];

            foreach ($rawBucket['results'] as $j => $rawResult) {
                $parsedResult = $parsed['data'][$i]['results'][$j] ?? null;
                if ($parsedResult === null) {
                    continue; // The usage moved between the two requests.
                }

                foreach ($rawResult as $key => $value) {
                    if (! array_key_exists($key, $parsedResult)) {
                        $dropped[] = "result.{$key}";
                    } elseif (is_array($value)) {
                        $dropped = [...$dropped, ...array_map(static fn (string $nested): string => "result.{$key}.{$nested}", array_diff(array_keys($value), array_keys($parsedResult[$key])))];
                    } elseif ($value !== $parsedResult[$key] && ! (is_numeric($value) && is_numeric($parsedResult[$key]))) {
                        $changed[] = "result.{$key} (".gettype($value).' → '.gettype($parsedResult[$key]).')';
                    }
                }
            }
        }

        $dropped = array_unique($dropped);
        $changed = array_unique($changed);
        $this->check('no raw fields dropped'.($dropped === [] ? '' : ': '.implode(', ', $dropped)), $dropped === []);
        $this->check('no raw values changed'.($changed === [] ? '' : ': '.implode(', ', $changed)), $changed === []);
    }

    private function paginate(int $startTime, int $pages): void
    {
        $parameters = ['start_time' => $startTime, 'limit' => 1];
        $starts = [];

        try {
            do {
                $response = $this->client->usage()->costs($parameters);
                $this->info('page '.(count($starts) + 1).': '.count($response->data).' bucket(s) / next_page '.var_export($response->nextPage, true));
                $this->check('one bucket per page', count($response->data) === 1);
                $this->check('next page set only when there is more', $response->hasMore === ($response->nextPage !== null));
                $starts[] = $response->data[0]->startTime ?? null;
                $parameters['page'] = $response->nextPage;
            } while ($response->hasMore && count($starts) < $pages);
        } catch (Throwable $e) {
            $this->failed(get_class($e).': '.$e->getMessage());

            return;
        }

        $this->check('each page is a different bucket', count(array_unique($starts)) === count($starts));
        $sorted = $starts;
        sort($sorted);
        $this->check('pages move forward in time', $starts === $sorted);
    }

    private function check(string $label, bool $passed): void
    {
        $passed ? $this->info('✔ '.$label) : $this->failed($label);
    }

    private function failed(string $message): void
    {
        $this->failures++;
        $this->error('✘ '.$message);
    }
}
