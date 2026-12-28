<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use OpenAI\Laravel\Facades\OpenAI;
use OpenAI\Responses\Batches\BatchResponse;
use OpenAI\Responses\Responses\CreateResponseUsage;
use Throwable;

class BatchesUsageTest extends Command
{
    protected $signature = 'app:batches-usage-test
        {--model=gpt-6.3-astra : Model the batched requests ask for}
        {--requests=2 : Number of requests in the batch}
        {--wait=900 : Seconds to wait for the batch to complete}
        {--batch= : Only check this existing batch, instead of creating one}';

    protected $description = 'Test that a batch keeps its model and token usage when created, retrieved, listed and cancelled.';

    private const TERMINAL = ['completed', 'failed', 'expired', 'cancelled'];

    private bool $failed = false;

    /** @var array<int, string> */
    private array $fileIds = [];

    public function handle(): int
    {
        if ($id = $this->option('batch')) {
            $this->info("--- Retrieve {$id} ---");
            $this->retrieveAndCheck($id);

            return $this->failed ? self::FAILURE : self::SUCCESS;
        }

        try {
            $this->runBatches();
        } catch (Throwable $e) {
            $this->failed = true;
            $this->error(get_class($e).': '.$e->getMessage());
        } finally {
            foreach ($this->fileIds as $fileId) {
                try {
                    OpenAI::files()->delete($fileId);
                } catch (Throwable) {
                    // Already gone.
                }
            }
        }

        return $this->failed ? self::FAILURE : self::SUCCESS;
    }

    private function runBatches(): void
    {
        $this->info('--- Create ---');
        $inputFileId = $this->uploadInput();
        $created = OpenAI::batches()->create([
            'input_file_id' => $inputFileId,
            'endpoint' => '/v1/responses',
            'completion_window' => '24h',
            'metadata' => ['source' => 'batches-usage-test'],
        ]);
        $this->printBatch($created);
        $this->compare('created', $created, $this->raw($created->id));

        $this->newLine();
        $this->info('--- List ---');
        $list = OpenAI::batches()->list(['limit' => 20]);
        $rawList = collect($this->rawGet('batches', ['limit' => 20])['data'])->keyBy('id');
        $this->check('list has the new batch', collect($list->data)->contains(fn (BatchResponse $b) => $b->id === $created->id), true);

        foreach ($list->data as $batch) {
            if ($rawList->has($batch->id)) {
                $this->compare("listed {$batch->id} ({$batch->status})", $batch, $rawList[$batch->id]);
            }
        }

        $this->check('list toArray() data has model key', array_key_exists('model', $list->toArray()['data'][0]), true);
        $this->check('list toArray() data has usage key', array_key_exists('usage', $list->toArray()['data'][0]), true);

        $this->newLine();
        $this->info('--- Cancel a second batch ---');
        $second = OpenAI::batches()->create([
            'input_file_id' => $inputFileId,
            'endpoint' => '/v1/responses',
            'completion_window' => '24h',
        ]);
        $cancelled = OpenAI::batches()->cancel($second->id);
        $this->printBatch($cancelled);
        $this->check('cancel status', in_array($cancelled->status, ['cancelling', 'cancelled'], true), true);
        $this->compare('cancelled', $cancelled, $this->raw($second->id));

        $this->newLine();
        $this->info('--- Wait for the first batch ---');
        $deadline = time() + (int) $this->option('wait');
        $batch = $created;
        $lastStatus = null;

        while (true) {
            $batch = OpenAI::batches()->retrieve($created->id);

            if ($batch->status !== $lastStatus) {
                $lastStatus = $batch->status;
                $this->printBatch($batch);
                $this->compare("retrieved ({$batch->status})", $batch, $this->raw($batch->id));
            }

            if (in_array($batch->status, self::TERMINAL, true)) {
                break;
            }

            if (time() >= $deadline) {
                $this->warn("Batch {$batch->id} is still {$batch->status} after {$this->option('wait')}s.");
                $this->warn("Check it later with: php artisan app:batches-usage-test --batch={$batch->id}");

                return;
            }

            sleep(10);
        }

        $this->newLine();
        $this->info('--- Completed batch ---');
        $this->check('status', $batch->status, 'completed');
        $this->check('model is a string', is_string($batch->model) && $batch->model !== '', true);
        $this->check('usage is a CreateResponseUsage', $batch->usage instanceof CreateResponseUsage, true);
        $this->check('usage total tokens above zero', ($batch->usage?->totalTokens ?? 0) > 0, true);
        $this->check(
            'usage total is input plus output',
            $batch->usage?->totalTokens,
            ($batch->usage?->inputTokens ?? 0) + ($batch->usage?->outputTokens ?? 0),
        );

        if ($batch->outputFileId !== null) {
            $this->fileIds[] = $batch->outputFileId;
            $sum = ['input_tokens' => 0, 'output_tokens' => 0, 'total_tokens' => 0, 'cached_tokens' => 0, 'reasoning_tokens' => 0];
            $models = [];

            foreach (array_filter(explode("\n", OpenAI::files()->download($batch->outputFileId))) as $line) {
                $body = json_decode($line, true)['response']['body'] ?? [];
                $models[] = $body['model'] ?? null;
                $sum['input_tokens'] += $body['usage']['input_tokens'] ?? 0;
                $sum['output_tokens'] += $body['usage']['output_tokens'] ?? 0;
                $sum['total_tokens'] += $body['usage']['total_tokens'] ?? 0;
                $sum['cached_tokens'] += $body['usage']['input_tokens_details']['cached_tokens'] ?? 0;
                $sum['reasoning_tokens'] += $body['usage']['output_tokens_details']['reasoning_tokens'] ?? 0;
            }

            $this->line('Output file models: '.json_encode(array_values(array_unique($models))));
            $this->check('usage matches the sum of the output file', [
                'input_tokens' => $batch->usage?->inputTokens,
                'output_tokens' => $batch->usage?->outputTokens,
                'total_tokens' => $batch->usage?->totalTokens,
                'cached_tokens' => $batch->usage?->inputTokensDetails->cachedTokens,
                'reasoning_tokens' => $batch->usage?->outputTokensDetails->reasoningTokens,
            ], $sum);
            $this->check('model matches the output file', in_array($batch->model, $models, true), true);
        }
    }

    private function retrieveAndCheck(string $id): void
    {
        $batch = OpenAI::batches()->retrieve($id);
        $this->printBatch($batch);
        $this->compare("retrieved ({$batch->status})", $batch, $this->raw($id));
    }

    /**
     * Checks the model and usage of the client's batch against what the API really sends.
     *
     * @param  array<string, mixed>  $raw
     */
    private function compare(string $label, BatchResponse $batch, array $raw): void
    {
        $array = $batch->toArray();

        $this->check("{$label} toArray() has model key", array_key_exists('model', $array), true);
        $this->check("{$label} toArray() has usage key", array_key_exists('usage', $array), true);
        $this->check("{$label} ->usage type", $batch->usage === null ? 'null' : get_class($batch->usage), isset($raw['usage']) ? CreateResponseUsage::class : 'null');

        // A batch can move on between the client's call and the raw one, and then its numbers differ.
        if (($raw['status'] ?? null) !== $batch->status) {
            $this->warn("  skip {$label}: status moved from {$batch->status} to ".($raw['status'] ?? 'unknown').' before the raw call');

            return;
        }

        $this->check("{$label} ->model", $batch->model, $raw['model'] ?? null);
        $this->check("{$label} toArray()[model]", $array['model'], $raw['model'] ?? null);
        $this->check("{$label} toArray()[usage]", $this->sorted($array['usage']), $this->sorted($raw['usage'] ?? null));

        $dropped = array_values(array_diff(array_keys($raw), array_keys($array)));

        if ($dropped !== []) {
            $this->line("  note {$label}: raw keys the client does not keep: ".implode(', ', $dropped));
        }
    }

    private function uploadInput(): string
    {
        $path = sys_get_temp_dir().'/batches-usage-test-'.uniqid().'.jsonl';
        $lines = [];

        for ($i = 1; $i <= (int) $this->option('requests'); $i++) {
            $lines[] = json_encode([
                'custom_id' => "request-{$i}",
                'method' => 'POST',
                'url' => '/v1/responses',
                'body' => [
                    'model' => $this->option('model'),
                    'input' => "What is {$i} + {$i}? Answer with the number only.",
                ],
            ]);
        }

        file_put_contents($path, implode("\n", $lines)."\n");

        try {
            $file = OpenAI::files()->upload(['purpose' => 'batch', 'file' => fopen($path, 'r')]);
        } finally {
            @unlink($path);
        }

        $this->line("Input file: {$file->id}");

        return $this->fileIds[] = $file->id;
    }

    /**
     * @return array<string, mixed>
     */
    private function raw(string $id): array
    {
        return $this->rawGet("batches/{$id}");
    }

    /**
     * What the API really sends, without the client in between.
     *
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    private function rawGet(string $path, array $query = []): array
    {
        return Http::withToken(config('openai.api_key'))
            ->get("https://api.openai.com/v1/{$path}", $query)
            ->throw()
            ->json();
    }

    private function printBatch(BatchResponse $batch): void
    {
        $this->line("Batch {$batch->id}: status={$batch->status} model=".json_encode($batch->model).' usage='.json_encode($batch->usage?->toArray()));
    }

    /**
     * Sorts the keys at every level, as the client does not keep the API's key order.
     */
    private function sorted(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        ksort($value);

        return array_map(fn (mixed $item) => $this->sorted($item), $value);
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
