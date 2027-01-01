<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use OpenAI\Actions\Responses\ItemObjects;
use OpenAI\Actions\Responses\OutputObjects;
use OpenAI\Laravel\Facades\OpenAI;
use OpenAI\Responses\Meta\MetaInformation;
use OpenAI\Responses\Responses\CreateStreamedResponse;
use OpenAI\Responses\Responses\Format\JsonSchemaFormat;
use OpenAI\Responses\Responses\Format\TextFormat;
use OpenAI\Responses\Responses\Output\OutputConfigurationUpdate;
use OpenAI\Responses\Responses\Tool\FunctionTool;
use OpenAI\Responses\Responses\Tool\RemoteMcpTool;
use Throwable;

/**
 * @see https://github.com/openai-php/client/pull/959
 */
class ResponsesConfigurationUpdateTest extends Command
{
    private const FUNCTION = [
        'type' => 'function',
        'name' => 'list_open_orders',
        'description' => 'List open orders for a customer ID.',
        'parameters' => [
            'type' => 'object',
            'properties' => ['customer_id' => ['type' => 'string']],
            'required' => ['customer_id'],
            'additionalProperties' => false,
        ],
        'strict' => true,
    ];

    private const SCHEMA = [
        'type' => 'object',
        'properties' => ['greeting' => ['type' => 'string']],
        'required' => ['greeting'],
        'additionalProperties' => false,
    ];

    // The item is only accepted from gpt-5.6 on, and persistent reasoning only by this model.
    protected $signature = 'app:responses-configuration-update-test {--model=gpt-6.3-astra}';

    protected $description = 'Test that a configuration_update item (reasoning, text format, tools) is parsed in the input items of a response and in conversation items, and that the response around it still parses when created, retrieved and streamed (openai-php/client#959).';

    private bool $failed = false;

    /** @var array<string, bool> */
    private array $seen = [];

    public function handle(): int
    {
        $hi = ['role' => 'user', 'content' => 'Say hi.'];
        $hiJson = ['role' => 'user', 'content' => 'Say hi as JSON.'];

        // 1. The settings the API accepts for this organization.
        $this->live('reasoning effort', ['reasoning' => ['effort' => 'low']], $hi);

        $this->live(
            'persistent reasoning',
            ['reasoning' => ['experimental' => ['persistent' => ['deadline' => '24h']]]],
            $hi,
            // Persistent reasoning is only accepted alongside the hosted clock.
            ['tools' => [['type' => 'clock']], 'reasoning' => ['experimental' => ['persistent' => ['deadline' => '24h']]]],
            // And a conversation cannot retain it.
            conversation: false,
        );

        $this->live('text format: text', ['text' => ['format' => ['type' => 'text']]], $hi);

        $this->live('text format: json_schema', ['text' => ['format' => ['type' => 'json_schema', 'name' => 'result', 'schema' => self::SCHEMA]]], $hiJson);

        $this->live(
            'reasoning and text format: json_schema with a description and strict',
            [
                'reasoning' => ['effort' => 'low'],
                'text' => ['format' => ['type' => 'json_schema', 'name' => 'result', 'description' => 'A greeting', 'strict' => true, 'schema' => self::SCHEMA]],
            ],
            $hiJson,
        );

        // 2. Tool updates.
        $toolUpdates = [
            'tools add a definition' => [['add' => [['definition' => self::FUNCTION]]], []],
            'tools replace with nothing' => [['replace' => []], ['tools' => [self::FUNCTION]]],
            'tools remove a reference' => [['remove' => [['type' => 'function', 'name' => 'list_open_orders']]], ['tools' => [self::FUNCTION]]],
        ];

        foreach ($toolUpdates as $title => [$tools, $extra]) {
            $this->live($title, ['tools' => $tools], $hi, $extra);
        }

        // 3. Compaction.
        $this->case('responses()->compact() with a configuration_update item');

        try {
            $compacted = OpenAI::responses()->compact([
                'model' => $this->option('model'),
                'input' => [['type' => 'configuration_update', 'reasoning' => ['effort' => 'low']], $hi, ['role' => 'assistant', 'content' => 'Hi!']],
            ]);
            $this->check('compacted output parsed', count($compacted->output) > 0, true);
            $this->seen['compaction'] = collect($compacted->output)->contains(fn ($item) => $item instanceof OutputConfigurationUpdate);
        } catch (Throwable $e) {
            $this->warn('  note the API refused it: '.$e->getMessage());
        }

        // 4. Not live: what the API did not send, as payloads built from the openai-python types.
        $this->notLive();

        // What the API never sent was not tested live.
        $this->newLine();

        foreach (['reasoning effort', 'text format text', 'text format json_schema'] as $what) {
            $this->check("the API sent an item with {$what} as an input item and as a conversation item", ($this->seen["input item {$what}"] ?? false) && ($this->seen["conversation item {$what}"] ?? false), true);
        }

        $this->check('the API sent an item with persistent reasoning as an input item', $this->seen['input item persistent reasoning'] ?? false, true);

        foreach (['tools' => 'an item with tools', 'output' => 'an item in the output of a response', 'stream' => 'an item in a stream', 'compaction' => 'an item in a compacted response'] as $key => $what) {
            if (! ($this->seen[$key] ?? false)) {
                $this->warn("  note the API never sent {$what}: only tested not live");
            }
        }

        return $this->failed ? self::FAILURE : self::SUCCESS;
    }

    /**
     * One configuration update, sent in a conversation: created, retrieved, listed as input items and as conversation items, and streamed.
     *
     * @param  array<string, mixed>  $update
     * @param  array<string, mixed>  $message
     * @param  array<string, mixed>  $extra
     */
    private function live(string $title, array $update, array $message, array $extra = [], bool $conversation = true): void
    {
        $this->case($title.': '.json_encode($update));

        $conversation = $conversation ? OpenAI::conversations()->create([]) : null;
        $request = ['model' => $this->option('model'), 'input' => [['type' => 'configuration_update'] + $update, $message]] + $extra;

        try {
            try {
                $created = OpenAI::responses()->create($request + ($conversation !== null ? ['conversation' => $conversation->id] : []));
            } catch (Throwable $e) {
                // A setting that this organization or this model may not use is not a parsing error.
                $this->warn('  note the API refused it: '.$e->getMessage());

                return;
            }

            $this->line('  output: '.json_encode(array_map(fn ($item) => $item->type, $created->output)).' '.json_encode($created->outputText));
            $this->noteOutput($created->output);
            $this->noteOutput(OpenAI::responses()->retrieve($created->id)->output);

            // Listed as input items.
            $rawItems = $this->raw("responses/{$created->id}/input_items")['data'];
            $this->checkItems('input item', OpenAI::responses()->list($created->id)->data, $rawItems, $update);

            // Listed and retrieved as conversation items.
            if ($conversation !== null) {
                $rawItems = $this->raw("conversations/{$conversation->id}/items")['data'];
                $items = array_map(fn ($entry) => $entry->item, OpenAI::conversations()->items()->list($conversation->id)->data);
                $this->checkItems('conversation item', $items, $rawItems, $update);

                foreach ($this->updates($rawItems) as $rawItem) {
                    $retrieved = OpenAI::conversations()->items()->retrieve($conversation->id, $rawItem['id']);
                    $this->check('retrieved conversation item toArray() is what the API sent', $this->sorted($retrieved->item->toArray()), $this->sorted($rawItem), quiet: true);
                }
            }

            // The items come back as input items of the response that follows.
            $followUp = OpenAI::responses()->create(['model' => $this->option('model'), 'previous_response_id' => $created->id, 'input' => 'Again.'] + $extra);
            $this->checkItems('follow-up input item', OpenAI::responses()->list($followUp->id)->data, $this->raw("responses/{$followUp->id}/input_items")['data'], $update);

            // Streamed.
            $types = [];

            foreach (OpenAI::responses()->createStreamed($request) as $event) {
                $types[$event->event] = ($types[$event->event] ?? 0) + 1;

                if (($event->response->item ?? null) instanceof OutputConfigurationUpdate) {
                    $this->seen['stream'] = true;
                    $this->line("  {$event->event}: ".json_encode($event->response->item->toArray()));
                }

                if ($event->event === 'response.completed') {
                    $this->noteOutput($event->response->response->output);
                    OpenAI::responses()->delete($event->response->response->id);
                }
            }

            $this->check('streamed response.completed parsed', $types['response.completed'] ?? 0, 1);

            OpenAI::responses()->delete($followUp->id);
            OpenAI::responses()->delete($created->id);
        } finally {
            if ($conversation !== null) {
                OpenAI::conversations()->delete($conversation->id);
            }
        }
    }

    /**
     * Every configuration update the API sent, against the one the client parsed with the same id.
     *
     * @param  array<int, object>  $items
     * @param  array<int, array<string, mixed>>  $rawItems
     * @param  array<string, mixed>  $update  what was sent
     */
    private function checkItems(string $label, array $items, array $rawItems, array $update): void
    {
        $parsed = [];

        foreach ($items as $item) {
            if ($item instanceof OutputConfigurationUpdate) {
                $parsed[$item->id] = $item;
            }
        }

        $rawUpdates = $this->updates($rawItems);

        $this->check("{$label}: the API sent a configuration_update", count($rawUpdates), 1);
        $this->check("{$label}: configuration updates parsed", count($parsed), count($rawUpdates));

        foreach ($rawUpdates as $raw) {
            $item = $parsed[$raw['id']] ?? null;

            if ($item === null) {
                continue;
            }

            $this->line("  {$label}: ".json_encode($raw));

            // Nothing the API sent may be dropped, and nothing it did not send may be invented.
            $this->check("{$label} toArray() is what the API sent", $this->sorted($item->toArray()), $this->sorted($raw), quiet: true);
            $this->check("{$label} holds the settings that were sent", $this->sorted(array_diff_key($raw, ['id' => 0, 'type' => 0])), $this->sorted($update), quiet: true);

            $this->check("{$label} ->reasoning?->effort", $item->reasoning?->effort, $raw['reasoning']['effort'] ?? null);
            $this->check("{$label} ->reasoning?->experimental?->persistent->deadline", $item->reasoning?->experimental?->persistent->deadline, $raw['reasoning']['experimental']['persistent']['deadline'] ?? null);
            $this->check("{$label} ->text?->format->type", $item->text?->format->type, $raw['text']['format']['type'] ?? null);
            $this->check("{$label} ->tools is parsed", $item->tools !== null, isset($raw['tools']));

            $format = $raw['text']['format'] ?? null;

            if (($format['type'] ?? null) === 'json_schema') {
                $this->check("{$label} ->text->format is a JsonSchemaFormat", $item->text->format instanceof JsonSchemaFormat, true);
                $this->check("{$label} ->text->format->name", $item->text->format->name, $format['name']);
                $this->check("{$label} ->text->format->schema", $this->sorted($item->text->format->schema), $this->sorted($format['schema']), quiet: true);
                $this->check("{$label} ->text->format->description", $item->text->format->description, $format['description'] ?? null);
                $this->check("{$label} ->text->format->strict", $item->text->format->strict, $format['strict'] ?? null);
            }

            if (($format['type'] ?? null) === 'text') {
                $this->check("{$label} ->text->format is a TextFormat", $item->text->format instanceof TextFormat, true);
            }

            foreach ([
                'reasoning effort' => isset($raw['reasoning']['effort']),
                'persistent reasoning' => isset($raw['reasoning']['experimental']['persistent']),
                'text format text' => ($format['type'] ?? null) === 'text',
                'text format json_schema' => ($format['type'] ?? null) === 'json_schema',
            ] as $what => $sent) {
                if ($sent && str_contains($label, 'input item') && ! str_contains($label, 'follow-up')) {
                    $this->seen["input item {$what}"] = true;
                }

                if ($sent && $label === 'conversation item') {
                    $this->seen["conversation item {$what}"] = true;
                }
            }

            if (isset($raw['tools'])) {
                $this->seen['tools'] = true;
            }
        }
    }

    /**
     * Payloads built from the openai-python types, run through the parsers of the client.
     */
    private function notLive(): void
    {
        $items = [
            'tools add a definition and a reference' => ['tools' => ['add' => [
                ['definition' => self::FUNCTION],
                ['reference' => ['type' => 'web_search']],
            ]]],
            'tools remove references' => ['tools' => ['remove' => [
                ['type' => 'function', 'name' => 'list_open_orders'],
                ['type' => 'function', 'name' => 'get_order', 'namespace' => 'orders'],
                ['type' => 'mcp', 'server_label' => 'deepwiki'],
            ]]],
            'tools replace with nothing' => ['tools' => ['replace' => []]],
            'tools replace with definitions' => ['tools' => ['replace' => [
                ['definition' => self::FUNCTION],
                ['reference' => ['type' => 'mcp', 'server_label' => 'deepwiki']],
            ]]],
            'tools add and remove, with reasoning and text' => [
                'reasoning' => ['effort' => 'high'],
                'text' => ['format' => ['type' => 'text']],
                'tools' => ['add' => [['reference' => ['type' => 'function', 'name' => 'list_open_orders']]], 'remove' => [['type' => 'web_search']]],
            ],
        ];

        foreach ($items as $title => $settings) {
            $this->case("not live: {$title}");
            $item = ['id' => 'cnfu_123', 'type' => 'configuration_update'] + $settings;

            foreach ([
                'output of a response' => fn () => OutputObjects::parse([$item])[0],
                'input item and compacted output' => fn () => ItemObjects::parse([$item])[0],
                'conversation item' => fn () => \OpenAI\Actions\Conversations\ItemObjects::parse([$item])[0],
                'streamed response.output_item.added' => fn () => CreateStreamedResponse::from([
                    'type' => 'response.output_item.added',
                    'output_index' => 0,
                    'sequence_number' => 1,
                    'item' => $item,
                    '__meta' => MetaInformation::from([]),
                ])->response->item,
            ] as $where => $parse) {
                try {
                    $parsed = $parse();
                    $this->check("{$where}: is an OutputConfigurationUpdate", $parsed instanceof OutputConfigurationUpdate, true);
                    $this->check("{$where}: toArray() is the payload", $this->sorted($parsed->toArray()), $this->sorted($item), quiet: true);
                } catch (Throwable $e) {
                    $this->check("{$where}: parsed", $e::class.': '.$e->getMessage(), 'no exception');
                }
            }
        }

        $this->case('not live: a tool definition is the tool class of the client');
        $item = OutputConfigurationUpdate::from(['id' => 'cnfu_123', 'type' => 'configuration_update', 'tools' => ['add' => [['definition' => self::FUNCTION]]]]);
        $this->check('->tools->add[0]->definition is a FunctionTool', $item->tools->add[0]->definition instanceof FunctionTool, true);
        $this->check('->tools->add[0]->definition->name', $item->tools->add[0]->definition->name ?? null, 'list_open_orders');
        $this->check('->tools->add[0]->reference', $item->tools->add[0]->reference, null);

        // A definition goes through the tool class of the client, which writes every key it knows, sent or not.
        $this->case('not live: an mcp definition');
        $mcp = ['type' => 'mcp', 'server_label' => 'deepwiki', 'server_url' => 'https://mcp.deepwiki.com/mcp', 'require_approval' => 'never'];
        $item = OutputConfigurationUpdate::from(['id' => 'cnfu_123', 'type' => 'configuration_update', 'tools' => ['add' => [['definition' => $mcp]]]]);
        $this->check('->tools->add[0]->definition is a RemoteMcpTool', $item->tools->add[0]->definition instanceof RemoteMcpTool, true);
        $added = array_diff_key($item->toArray()['tools']['add'][0]['definition'], $mcp);
        $this->check('toArray() keeps what was sent', array_intersect_key($item->toArray()['tools']['add'][0]['definition'], $mcp), $mcp, quiet: true);

        if ($added !== []) {
            $this->warn('  note toArray() adds to the definition: '.json_encode($added));
        }

        // The pull request says this one still fails: the image generation tool class wants more than a type.
        $this->case('not live: an image_generation definition with only its type (known to fail)');

        try {
            OutputConfigurationUpdate::from(['id' => 'cnfu_123', 'type' => 'configuration_update', 'tools' => ['add' => [['definition' => ['type' => 'image_generation']]]]]);
            $this->info('  ok   parsed');
        } catch (Throwable $e) {
            $this->warn('  note it does not parse: '.$e::class.': '.$e->getMessage());
        }
    }

    /**
     * @param  array<int, object>  $output
     */
    private function noteOutput(array $output): void
    {
        foreach ($output as $item) {
            if ($item instanceof OutputConfigurationUpdate) {
                $this->seen['output'] = true;
                $this->line('  in the output: '.json_encode($item->toArray()));
            }
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, array<string, mixed>>
     */
    private function updates(array $items): array
    {
        return array_values(array_filter($items, fn (array $item) => $item['type'] === 'configuration_update'));
    }

    private function case(string $title): void
    {
        $this->newLine();
        $this->line("Case: {$title}");
    }

    /**
     * What the API really sends, without the client in between.
     *
     * @return array<string, mixed>
     */
    private function raw(string $path): array
    {
        return Http::withToken(config('openai.api_key'))
            ->get("https://api.openai.com/v1/{$path}", ['limit' => 100])
            ->throw()
            ->json();
    }

    private function sorted(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map($this->sorted(...), $value);
    }

    private function check(string $label, mixed $actual, mixed $expected, bool $quiet = false): void
    {
        if ($actual === $expected) {
            $this->info("  ok   {$label}".($quiet ? '' : ': '.json_encode($actual)));

            return;
        }

        $this->failed = true;
        $this->error("  FAIL {$label}: got ".json_encode($actual).', expected '.json_encode($expected));
    }
}
