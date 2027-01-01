<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use OpenAI\Contracts\ClientContract;
use OpenAI\Responses\Responses\Input\CustomToolCallOutput;
use OpenAI\Responses\Responses\Input\FunctionToolCallOutput;
use OpenAI\Responses\Responses\Input\FunctionToolCallOutputFile;
use OpenAI\Responses\Responses\Input\FunctionToolCallOutputImage;
use OpenAI\Responses\Responses\Input\FunctionToolCallOutputText;
use OpenAI\Responses\Responses\Input\InputMessageContentInputAudio;
use OpenAI\Responses\Responses\Output\OutputCustomToolCall;
use Throwable;

class ResponsesToolOutputListTest extends Command
{
    private const string TEXT = 'Screenshot of the page.';

    private const string PLAIN = 'plain screenshot description';

    protected $signature = 'app:responses-tool-output-list-test
        {--model=gpt-5.4-mini : Model to use}
        {--audio-model=gpt-6.3-astra : Model that takes audio input}
        {--file-url=https://www.w3.org/WAI/ER/tests/xhtml/testfiles/resources/pdf/dummy.pdf : Public PDF url}
        {--audio-url=https://upload.wikimedia.org/wikipedia/commons/4/40/Toreador_song_cleaned.ogg : Public audio url}
        {--image-url=https://api.nga.gov/iiif/a2e6da57-3cd1-4235-b20e-95dcaefed6c8/full/!800,800/0/default.jpg : Public image url}';

    protected $description = 'Test that a custom tool call output given as a list of text, images and files is parsed on response input items and conversation items, and that input_audio parts are parsed in tool call outputs.';

    private int $failures = 0;

    public function handle(ClientContract $client): int
    {
        $imageFileId = null;
        $audioFileId = null;
        $responseIds = [];
        $conversationIds = [];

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

            $parts = [
                ['type' => 'input_text', 'text' => self::TEXT],
                ['type' => 'input_image', 'file_id' => $imageFileId, 'detail' => 'low'],
                ['type' => 'input_image', 'image_url' => $this->option('image-url')],
                ['type' => 'input_file', 'file_url' => $this->option('file-url')],
            ];

            $tools = [[
                'type' => 'custom',
                'name' => 'take_screenshot',
                'description' => 'Take a screenshot of the page at the given url. The input is the url.',
            ]];

            $this->info('--- Create response that calls the custom tool ---');
            $first = $client->responses()->create([
                'model' => $this->option('model'),
                'input' => 'Take a screenshot of https://example.com and describe it in one short sentence.',
                'tools' => $tools,
                'tool_choice' => ['type' => 'custom', 'name' => 'take_screenshot'],
            ]);
            $responseIds[] = $first->id;
            $call = collect($first->output)->first(fn (object $item): bool => $item instanceof OutputCustomToolCall);
            $this->check('model called the custom tool', $call instanceof OutputCustomToolCall);
            $this->line($first->id.': '.$call->callId.' input='.$call->input);

            $this->info('--- Answer the call with a list of text, images and a file ---');
            $second = $client->responses()->create([
                'model' => $this->option('model'),
                'previous_response_id' => $first->id,
                'tools' => $tools,
                'input' => [['type' => 'custom_tool_call_output', 'call_id' => $call->callId, 'output' => $parts]],
            ]);
            $responseIds[] = $second->id;
            $this->check('response completed', $second->status === 'completed');
            $this->check('model answered with text', $second->outputText !== null && $second->outputText !== '');
            $this->line($second->id.': '.$second->outputText);

            $this->info('--- List response input items ---');
            $path = "responses/{$second->id}/input_items";
            $items = $client->responses()->list($second->id);
            $output = collect($items->data)->first(fn (object $item): bool => $item instanceof CustomToolCallOutput);
            $this->check('input items hold a custom tool call output', $output instanceof CustomToolCallOutput);
            $this->check('call id matches', $output->callId === $call->callId);
            $this->assertParts($output, $this->raw($path, $output->id), $imageFileId);

            $this->info('--- Create conversation with a plain and a list output ---');
            $conversation = $client->conversations()->create(['items' => [
                ['type' => 'message', 'role' => 'user', 'content' => 'Take two screenshots of https://example.com.'],
                ['type' => 'custom_tool_call', 'call_id' => 'call_plain', 'name' => 'take_screenshot', 'input' => 'https://example.com'],
                ['type' => 'custom_tool_call_output', 'call_id' => 'call_plain', 'output' => self::PLAIN],
                ['type' => 'custom_tool_call', 'call_id' => 'call_parts', 'name' => 'take_screenshot', 'input' => 'https://example.com'],
                ['type' => 'custom_tool_call_output', 'call_id' => 'call_parts', 'output' => $parts],
            ]]);
            $conversationId = $conversationIds[] = $conversation->id;
            $this->line($conversationId);

            $this->info('--- List conversation items ---');
            $path = "conversations/{$conversationId}/items";
            $list = $client->conversations()->items()->list($conversationId);
            $outputs = collect($list->data)
                ->map(fn (object $row): object => $row->item)
                ->filter(fn (object $item): bool => $item instanceof CustomToolCallOutput)
                ->keyBy(fn (CustomToolCallOutput $item): string => $item->callId);
            $this->check('2 custom tool call outputs listed', $outputs->count() === 2);

            $plain = $outputs->get('call_plain');
            $this->check('plain output is still a string', $plain->output === self::PLAIN);
            $this->check('plain output: toArray keeps the string', $plain->toArray()['output'] === self::PLAIN);

            $structured = $outputs->get('call_parts');
            $this->assertParts($structured, $this->raw($path, $structured->id), $imageFileId);

            $this->info('--- Retrieve conversation items ---');
            $retrieved = $client->conversations()->items()->retrieve($conversationId, $plain->id)->item;
            $this->check('retrieved plain output is a string', $retrieved instanceof CustomToolCallOutput && $retrieved->output === self::PLAIN);

            $retrieved = $client->conversations()->items()->retrieve($conversationId, $structured->id)->item;
            $this->check('retrieved list output is a custom tool call output', $retrieved instanceof CustomToolCallOutput);
            $this->assertParts($retrieved, $this->raw($path, $structured->id), $imageFileId);

            $this->info('--- Add items to conversation ---');
            $created = $client->conversations()->items()->create($conversationId, [
                'items' => [
                    ['type' => 'custom_tool_call', 'call_id' => 'call_added', 'name' => 'take_screenshot', 'input' => 'https://example.com'],
                    ['type' => 'custom_tool_call_output', 'call_id' => 'call_added', 'output' => $parts],
                ],
            ]);
            $added = $created->data[1]->item;
            $this->check('added item is a custom tool call output', $added instanceof CustomToolCallOutput);
            $this->assertParts($added, $this->raw($path, $added->id), $imageFileId);

            $this->info('--- Use the conversation in a response ---');
            $third = $client->responses()->create([
                'model' => $this->option('model'),
                'conversation' => $conversationId,
                'tools' => $tools,
                'input' => 'What did the first screenshot tool call return? Quote it exactly.',
            ]);
            $responseIds[] = $third->id;
            $this->check('response completed', $third->status === 'completed');
            $this->check('model read the plain output', str_contains((string) $third->outputText, self::PLAIN));
            $this->line($third->id.': '.$third->outputText);

            $this->info('--- Audio parts in tool call outputs ---');
            $audioFileId = $client->files()->upload([
                'purpose' => 'user_data',
                'file' => fopen(storage_path('samples/speech-quickbrownfox.mp3'), 'r'),
            ])->id;
            $this->line('audio file: '.$audioFileId);

            $dataUrl = 'data:audio/mpeg;base64,'.base64_encode((string) file_get_contents(storage_path('samples/speech-quickbrownfox.mp3')));

            // Audio is taken as a base64 data url or a file id, with an optional format object. A https url is rejected.
            $rejected = Http::withToken((string) config('openai.api_key'))->timeout(120)->post('https://api.openai.com/v1/responses', [
                'model' => $this->option('audio-model'),
                'input' => $this->audioItems('function_call', 'function_call_output', ['type' => 'input_audio', 'audio_url' => $this->option('audio-url')]),
            ]);
            $this->check('https audio url is rejected by the API', $rejected->status() === 400);
            $this->line((string) $rejected->json('error.message'));

            foreach (['function_call' => 'function_call_output', 'custom_tool_call' => 'custom_tool_call_output'] as $callType => $outputType) {
                foreach ([
                    'data url' => ['type' => 'input_audio', 'audio_url' => $dataUrl],
                    'data url + format' => ['type' => 'input_audio', 'audio_url' => $dataUrl, 'format' => ['type' => 'audio/mpeg']],
                    'file id' => ['type' => 'input_audio', 'file_id' => $audioFileId],
                    'file id + format' => ['type' => 'input_audio', 'file_id' => $audioFileId, 'format' => ['type' => 'audio/mpeg']],
                ] as $label => $audio) {
                    $responseIds[] = $this->audio($client, $callType, $outputType, $label, $audio);
                }
            }
        } catch (Throwable $e) {
            $this->failures++;
            $this->error('✘ '.$e::class.': '.$e->getMessage());
            $this->line($e->getFile().':'.$e->getLine());
        } finally {
            restore_error_handler();
            $this->info('--- Cleanup ---');
            foreach (array_reverse(array_filter($responseIds)) as $responseId) {
                $this->quietly(fn () => $client->responses()->delete($responseId));
            }
            foreach (array_filter($conversationIds) as $id) {
                $this->quietly(fn () => $client->conversations()->delete($id));
            }
            $this->quietly(fn () => $imageFileId && $client->files()->delete($imageFileId));
            $this->quietly(fn () => $audioFileId && $client->files()->delete($audioFileId));
        }

        if ($this->failures > 0) {
            $this->error("{$this->failures} check(s) failed.");

            return self::FAILURE;
        }

        $this->info('All checks passed.');

        return self::SUCCESS;
    }

    /**
     * @param  array<string, mixed>  $audio
     * @return array<int, array<string, mixed>>
     */
    private function audioItems(string $callType, string $outputType, array $audio): array
    {
        return [
            ['type' => 'message', 'role' => 'user', 'content' => 'Record the room and tell me in one short sentence what was said.'],
            $callType === 'function_call'
                ? ['type' => $callType, 'call_id' => 'call_audio', 'name' => 'record', 'arguments' => '{}']
                : ['type' => $callType, 'call_id' => 'call_audio', 'name' => 'record', 'input' => 'go'],
            ['type' => $outputType, 'call_id' => 'call_audio', 'output' => [
                ['type' => 'input_text', 'text' => self::TEXT],
                $audio,
            ]],
        ];
    }

    /**
     * Answer a tool call with an audio part and parse it back from the input items of the response.
     *
     * @param  array<string, mixed>  $audio
     */
    private function audio(ClientContract $client, string $callType, string $outputType, string $label, array $audio): ?string
    {
        $this->info("--- Audio part in a {$outputType}: {$label} ---");

        $response = $client->responses()->create([
            'model' => $this->option('audio-model'),
            'input' => $this->audioItems($callType, $outputType, $audio),
            'tools' => [$callType === 'function_call'
                ? ['type' => 'function', 'name' => 'record', 'description' => 'Record the room.', 'parameters' => ['type' => 'object', 'properties' => (object) [], 'additionalProperties' => false], 'strict' => true]
                : ['type' => 'custom', 'name' => 'record', 'description' => 'Record the room.']],
        ]);
        $this->check('response completed', $response->status === 'completed');
        $this->line($response->id.': '.$response->outputText);
        $this->check('model heard the audio', str_contains(strtolower((string) $response->outputText), 'fox'));

        try {
            $item = collect($client->responses()->list($response->id)->data)
                ->first(fn (object $item): bool => $item instanceof FunctionToolCallOutput || $item instanceof CustomToolCallOutput);
            $rawItem = $this->raw("responses/{$response->id}/input_items", (string) $item?->id);
            $rawAudio = collect($rawItem['output'] ?? [])->firstWhere('type', 'input_audio') ?? [];
            $this->line('raw audio part: '.substr((string) json_encode($rawAudio, JSON_UNESCAPED_SLASHES), 0, 160).' keys='.implode(',', array_keys($rawAudio)));

            $part = collect(is_array($item?->output) ? $item->output : [])
                ->first(fn (object $part): bool => $part instanceof InputMessageContentInputAudio);
            $this->check('audio part parsed as an input audio', $part instanceof InputMessageContentInputAudio);
            $this->check('audio part: audioUrl', $part?->audioUrl === ($audio['audio_url'] ?? null));
            $this->check('audio part: fileId', $part?->fileId === ($audio['file_id'] ?? null));
            $this->check('audio part: format type', $part?->format?->type === ($audio['format']['type'] ?? null));

            $expected = array_filter($rawAudio, fn (mixed $value): bool => $value !== null);
            $actual = $part?->toArray() ?? [];
            $this->check('toArray matches the raw audio part', $actual == $expected);

            $lost = array_diff(array_keys($expected), array_keys($actual));
            if ($lost !== []) {
                $this->warn('  audio part lost: '.implode(', ', $lost));
            }
        } catch (Throwable $e) {
            $this->failures++;
            $this->error('✘ '.$e::class.': '.$e->getMessage());
        }

        return $response->id;
    }

    /**
     * @param  array<string, mixed>|null  $raw  The item exactly as the API sends it.
     */
    private function assertParts(CustomToolCallOutput $item, ?array $raw, string $imageFileId): void
    {
        $this->line('raw: '.json_encode($raw['output'] ?? $raw, JSON_UNESCAPED_SLASHES));

        $this->check('type is custom_tool_call_output', $item->type === 'custom_tool_call_output');
        $this->check('output is an array of 4 parts', is_array($item->output) && count($item->output) === 4);

        if (! is_array($item->output) || count($item->output) !== 4) {
            return;
        }

        [$text, $imageById, $imageByUrl, $fileByUrl] = $item->output;

        $this->check('text is an output text', $text instanceof FunctionToolCallOutputText);
        $this->check('text: text', $text->text === self::TEXT);

        $this->check('image by id is an output image', $imageById instanceof FunctionToolCallOutputImage);
        $this->check('image by id: fileId set', $imageById->fileId === $imageFileId);
        $this->check('image by id: imageUrl null', $imageById->imageUrl === null);
        $this->check('image by id: detail echoed as low', $imageById->detail === 'low');

        $this->check('image by url is an output image', $imageByUrl instanceof FunctionToolCallOutputImage);
        $this->check('image by url: imageUrl set', $imageByUrl->imageUrl === $this->option('image-url'));
        $this->check('image by url: fileId null', $imageByUrl->fileId === null);

        $this->check('file by url is an output file', $fileByUrl instanceof FunctionToolCallOutputFile);
        $this->check('file by url: fileUrl set', $fileByUrl->fileUrl === $this->option('file-url'));
        $this->check('file by url: fileId null', $fileByUrl->fileId === null);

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
