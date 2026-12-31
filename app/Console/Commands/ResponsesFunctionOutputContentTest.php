<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use OpenAI\Contracts\ClientContract;
use OpenAI\Responses\Responses\Input\FunctionToolCallOutput;
use OpenAI\Responses\Responses\Input\FunctionToolCallOutputFile;
use OpenAI\Responses\Responses\Input\FunctionToolCallOutputImage;
use OpenAI\Responses\Responses\Input\FunctionToolCallOutputText;
use OpenAI\Responses\Responses\Output\OutputFunctionToolCall;
use Throwable;

class ResponsesFunctionOutputContentTest extends Command
{
    private const string TEXT = 'Inventory report attached: a logo and two PDFs.';

    private const string PLAIN = '{"widgets":12}';

    protected $signature = 'app:responses-function-output-content-test
        {--model=gpt-4.1-mini : Model to use}
        {--file-url=https://www.w3.org/WAI/ER/tests/xhtml/testfiles/resources/pdf/dummy.pdf : Public PDF url}
        {--image-url=https://api.nga.gov/iiif/a2e6da57-3cd1-4235-b20e-95dcaefed6c8/full/!800,800/0/default.jpg : Public image url}';

    protected $description = 'Test that a function call output holding text, images and files (instead of a plain string) is parsed on response input items and conversation items, and that a plain string output still works.';

    private int $failures = 0;

    public function handle(ClientContract $client): int
    {
        $imageFileId = null;
        $pdfFileId = null;
        $responseIds = [];
        $conversationId = null;

        set_error_handler(function (int $severity, string $message, string $file, int $line): bool {
            $this->failures++;
            $this->error("✘ PHP warning: {$message} at {$file}:{$line}");

            return true;
        }, E_WARNING | E_NOTICE | E_DEPRECATED);

        try {
            $this->info('--- Upload files ---');
            $imageFileId = $client->files()->upload([
                'purpose' => 'vision',
                'file' => fopen(storage_path('samples/logo_small.png'), 'r'),
            ])->id;
            $this->line('image file: '.$imageFileId);

            $pdfPath = sys_get_temp_dir().'/function-output-content-test.pdf';
            file_put_contents($pdfPath, Http::get($this->option('file-url'))->throw()->body());
            $pdfFileId = $client->files()->upload([
                'purpose' => 'user_data',
                'file' => fopen($pdfPath, 'r'),
            ])->id;
            $this->line('pdf file: '.$pdfFileId);

            $parts = [
                ['type' => 'input_text', 'text' => self::TEXT],
                ['type' => 'input_image', 'file_id' => $imageFileId, 'detail' => 'low'],
                ['type' => 'input_image', 'image_url' => $this->option('image-url')],
                ['type' => 'input_file', 'file_id' => $pdfFileId],
                ['type' => 'input_file', 'file_url' => $this->option('file-url')],
            ];

            $tools = [[
                'type' => 'function',
                'name' => 'get_inventory_report',
                'description' => 'Fetch the inventory report with its attachments.',
                'parameters' => ['type' => 'object', 'properties' => (object) [], 'additionalProperties' => false],
                'strict' => true,
            ]];

            $this->info('--- Create response that calls the function ---');
            $first = $client->responses()->create([
                'model' => $this->option('model'),
                'input' => 'Fetch the inventory report and describe each attachment in one short sentence.',
                'tools' => $tools,
                'tool_choice' => ['type' => 'function', 'name' => 'get_inventory_report'],
            ]);
            $responseIds[] = $first->id;
            $call = collect($first->output)->first(fn (object $item): bool => $item instanceof OutputFunctionToolCall);
            $this->check('model called the function', $call instanceof OutputFunctionToolCall);
            $this->line($first->id.': '.$call->callId);

            $this->info('--- Answer the call with text, images and files ---');
            $second = $client->responses()->create([
                'model' => $this->option('model'),
                'previous_response_id' => $first->id,
                'tools' => $tools,
                'input' => [['type' => 'function_call_output', 'call_id' => $call->callId, 'output' => $parts]],
            ]);
            $responseIds[] = $second->id;
            $this->check('response completed', $second->status === 'completed');
            $this->check('model answered with text', $second->outputText !== null && $second->outputText !== '');
            $this->line($second->id.': '.$second->outputText);

            $this->info('--- List response input items ---');
            $path = "responses/{$second->id}/input_items";
            $items = $client->responses()->list($second->id);
            $output = collect($items->data)->first(fn (object $item): bool => $item instanceof FunctionToolCallOutput);
            $this->check('input items hold a function call output', $output instanceof FunctionToolCallOutput);
            $this->check('call id matches', $output->callId === $call->callId);
            $this->assertParts($output, $this->raw($path, $output->id), $imageFileId, $pdfFileId);

            $this->info('--- Create conversation with a plain and a structured output ---');
            $conversationItems = [
                ['type' => 'message', 'role' => 'user', 'content' => 'Fetch the inventory count and the inventory report.'],
                ['type' => 'function_call', 'call_id' => 'call_plain', 'name' => 'get_inventory_count', 'arguments' => '{}'],
                ['type' => 'function_call_output', 'call_id' => 'call_plain', 'output' => self::PLAIN],
                ['type' => 'function_call', 'call_id' => 'call_parts', 'name' => 'get_inventory_report', 'arguments' => '{}'],
                ['type' => 'function_call_output', 'call_id' => 'call_parts', 'output' => $parts],
            ];
            $conversation = $client->conversations()->create(['items' => $conversationItems]);
            $conversationId = $conversation->id;
            $this->line($conversationId);

            $this->info('--- List conversation items ---');
            $path = "conversations/{$conversationId}/items";
            $list = $client->conversations()->items()->list($conversationId);
            $outputs = collect($list->data)
                ->map(fn (object $row): object => $row->item)
                ->filter(fn (object $item): bool => $item instanceof FunctionToolCallOutput)
                ->keyBy(fn (FunctionToolCallOutput $item): string => $item->callId);
            $this->check('2 function call outputs listed', $outputs->count() === 2);

            $plain = $outputs->get('call_plain');
            $this->check('plain output is still a string', $plain->output === self::PLAIN);
            $this->check('plain output: toArray keeps the string', $plain->toArray()['output'] === self::PLAIN);

            $structured = $outputs->get('call_parts');
            $this->assertParts($structured, $this->raw($path, $structured->id), $imageFileId, $pdfFileId);

            $this->info('--- Retrieve conversation items ---');
            $retrieved = $client->conversations()->items()->retrieve($conversationId, $plain->id)->item;
            $this->check('retrieved plain output is a string', $retrieved instanceof FunctionToolCallOutput && $retrieved->output === self::PLAIN);

            $retrieved = $client->conversations()->items()->retrieve($conversationId, $structured->id)->item;
            $this->check('retrieved structured output is a function call output', $retrieved instanceof FunctionToolCallOutput);
            $this->assertParts($retrieved, $this->raw($path, $structured->id), $imageFileId, $pdfFileId);

            $this->info('--- Add items to conversation ---');
            $created = $client->conversations()->items()->create($conversationId, [
                'items' => [
                    ['type' => 'function_call', 'call_id' => 'call_added', 'name' => 'get_inventory_report', 'arguments' => '{}'],
                    ['type' => 'function_call_output', 'call_id' => 'call_added', 'output' => $parts],
                ],
            ]);
            $added = $created->data[1]->item;
            $this->check('added item is a function call output', $added instanceof FunctionToolCallOutput);
            $this->assertParts($added, $this->raw($path, $added->id), $imageFileId, $pdfFileId);

            $this->info('--- Use the conversation in a response ---');
            $third = $client->responses()->create([
                'model' => $this->option('model'),
                'conversation' => $conversationId,
                'input' => 'How many widgets are there, and what was attached to the report?',
            ]);
            $responseIds[] = $third->id;
            $this->check('response completed', $third->status === 'completed');
            $this->check('model read the plain output', str_contains((string) $third->outputText, '12'));
            $this->line($third->id.': '.$third->outputText);
        } catch (Throwable $e) {
            $this->failures++;
            $this->error('✘ '.$e::class.': '.$e->getMessage());
            $this->line($e->getFile().':'.$e->getLine());
        } finally {
            restore_error_handler();
            $this->info('--- Cleanup ---');
            foreach (array_reverse($responseIds) as $responseId) {
                $this->quietly(fn () => $client->responses()->delete($responseId));
            }
            $this->quietly(fn () => $conversationId && $client->conversations()->delete($conversationId));
            $this->quietly(fn () => $imageFileId && $client->files()->delete($imageFileId));
            $this->quietly(fn () => $pdfFileId && $client->files()->delete($pdfFileId));
        }

        if ($this->failures > 0) {
            $this->error("{$this->failures} check(s) failed.");

            return self::FAILURE;
        }

        $this->info('All checks passed.');

        return self::SUCCESS;
    }

    /**
     * @param  array<string, mixed>|null  $raw  The item exactly as the API sends it.
     */
    private function assertParts(FunctionToolCallOutput $item, ?array $raw, string $imageFileId, string $pdfFileId): void
    {
        $this->line('raw: '.json_encode($raw['output'] ?? $raw, JSON_UNESCAPED_SLASHES));

        $this->check('type is function_call_output', $item->type === 'function_call_output');
        $this->check('output is an array of 5 parts', is_array($item->output) && count($item->output) === 5);

        if (! is_array($item->output) || count($item->output) !== 5) {
            return;
        }

        [$text, $imageById, $imageByUrl, $fileById, $fileByUrl] = $item->output;

        $this->check('text is an output text', $text instanceof FunctionToolCallOutputText);
        $this->check('text: type', $text->type === 'input_text');
        $this->check('text: text', $text->text === self::TEXT);

        $this->check('image by id is an output image', $imageById instanceof FunctionToolCallOutputImage);
        $this->check('image by id: type', $imageById->type === 'input_image');
        $this->check('image by id: fileId set', $imageById->fileId === $imageFileId);
        $this->check('image by id: imageUrl null', $imageById->imageUrl === null);
        $this->check('image by id: detail echoed as low', $imageById->detail === 'low');

        $this->check('image by url is an output image', $imageByUrl instanceof FunctionToolCallOutputImage);
        $this->check('image by url: imageUrl set', $imageByUrl->imageUrl === $this->option('image-url'));
        $this->check('image by url: fileId null', $imageByUrl->fileId === null);
        $this->check('image by url: detail defaults to auto', $imageByUrl->detail === 'auto');

        $this->check('file by id is an output file', $fileById instanceof FunctionToolCallOutputFile);
        $this->check('file by id: type', $fileById->type === 'input_file');
        $this->check('file by id: fileId set', $fileById->fileId === $pdfFileId);
        $this->check('file by id: fileUrl null', $fileById->fileUrl === null);
        $this->line('  filename: '.var_export($fileById->filename, true));

        $this->check('file by url is an output file', $fileByUrl instanceof FunctionToolCallOutputFile);
        $this->check('file by url: fileUrl set', $fileByUrl->fileUrl === $this->option('file-url'));
        $this->check('file by url: fileId null', $fileByUrl->fileId === null);
        $this->line('  filename: '.var_export($fileByUrl->filename, true));

        // toArray leaves out null values, so the raw parts are compared without theirs.
        $expected = array_map(
            fn (array $part): array => array_filter($part, fn (mixed $value): bool => $value !== null),
            $raw['output'] ?? [],
        );
        $actual = $item->toArray()['output'];
        $this->check('toArray output matches the raw output', $actual == $expected);

        foreach ($expected as $index => $part) {
            $lost = array_diff(array_keys($part), array_keys($actual[$index] ?? []));

            if ($lost !== []) {
                $this->warn("  part {$index} ({$part['type']}) lost: ".implode(', ', $lost));
            }
        }
    }

    /**
     * Fetch a single item of a list exactly as the API sends it.
     *
     * @return array<string, mixed>|null
     */
    private function raw(string $path, string $itemId): ?array
    {
        $json = Http::withToken((string) config('openai.api_key'))
            ->get('https://api.openai.com/v1/'.$path)
            ->json();

        return collect($json['data'] ?? [])->firstWhere('id', $itemId);
    }

    private function quietly(callable $callback): void
    {
        try {
            $callback();
        } catch (Throwable $e) {
            $this->warn('cleanup: '.$e->getMessage());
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
