<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use OpenAI\Actions\Responses\OutputObjects;
use OpenAI\Actions\Responses\ToolObjects;
use OpenAI\Laravel\Facades\OpenAI;
use OpenAI\Responses\Responses\Output\OutputCustomToolCall;
use OpenAI\Responses\Responses\Output\OutputFunctionToolCall;
use OpenAI\Responses\Responses\Tool\NamespaceTool;

/**
 * @see https://github.com/openai-php/client/pull/963
 */
class ResponsesToolAsyncTest extends Command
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
    ];

    private const CUSTOM = ['type' => 'custom', 'name' => 'run_note', 'description' => 'Save a free text note.'];

    private const PROMPT = 'List open orders for customer ID 12345, and save the note "hello" with run_note. Call both tools now.';

    // Async tools are refused by older models ("Async tools are not supported with gpt-5.5").
    protected $signature = 'app:responses-tool-async-test {--model=gpt-6.3-astra}';

    protected $description = 'Test that the async field of function and custom tools (also inside a namespace) and of their calls is kept when a response is created, retrieved and streamed, and on input items and conversation items (openai-php/client#963).';

    private bool $failed = false;

    /** @var array<string, bool> */
    private array $seen = [];

    /** @var array<int, string> */
    private array $ids = [];

    public function handle(): int
    {
        $async = ['async' => true];

        $this->run_('a function and a custom tool, both async', [
            'tools' => [self::FUNCTION + ['strict' => true] + $async, self::CUSTOM + $async],
            'input' => self::PROMPT,
        ]);

        $this->run_('a custom tool, async, that the model has to call', [
            'tools' => [self::CUSTOM + $async],
            'tool_choice' => ['type' => 'custom', 'name' => 'run_note'],
            'input' => 'Save the note "hello".',
        ]);

        $this->run_('a namespace with a function and a custom tool, both async', [
            'tools' => [[
                'type' => 'namespace',
                'name' => 'orders',
                'description' => 'Order tools.',
                'tools' => [self::FUNCTION + $async, self::CUSTOM + $async],
            ]],
            'input' => self::PROMPT,
        ]);

        $this->run_('one tool async, one not', [
            'tools' => [self::FUNCTION + ['strict' => true] + $async, self::CUSTOM],
            'input' => self::PROMPT,
        ]);

        // The API does not send async back when it is false or not given: nothing may be invented.
        $this->run_('async false, and no async at all', [
            'tools' => [self::FUNCTION + ['strict' => true, 'async' => false], self::CUSTOM],
            'input' => self::PROMPT,
        ]);

        // Not live: the API never sent async false, so that one is a payload run through the client.
        $this->case('not live: async false is kept');

        foreach (ToolObjects::parse([
            self::FUNCTION + ['strict' => true, 'async' => false],
            self::CUSTOM + ['async' => false],
            ['type' => 'namespace', 'name' => 'orders', 'description' => 'Order tools.', 'tools' => [self::FUNCTION + ['async' => false], self::CUSTOM + ['async' => false]]],
        ]) as $tool) {
            foreach ($tool instanceof NamespaceTool ? $tool->tools : [$tool] as $inner) {
                $label = ($tool instanceof NamespaceTool ? 'namespace ' : '').$inner->type.' tool';
                $this->check("{$label} ->async", $inner->async, false);
            }

            foreach ($tool instanceof NamespaceTool ? $tool->toArray()['tools'] : [$tool->toArray()] as $array) {
                $this->check(($tool instanceof NamespaceTool ? 'namespace ' : '').$array['type'].' tool toArray()[async]', $array['async'] ?? null, false);
            }
        }

        foreach (OutputObjects::parse([
            ['type' => 'function_call', 'id' => 'fc_123', 'call_id' => 'call_123', 'name' => 'list_open_orders', 'arguments' => '{}', 'status' => 'completed', 'async' => false],
            ['type' => 'custom_tool_call', 'id' => 'ctc_123', 'call_id' => 'call_456', 'name' => 'run_note', 'input' => 'hello', 'async' => false],
        ]) as $call) {
            $this->check("{$call->type} ->async", $call->async, false);
            $this->check("{$call->type} toArray()[async]", $call->toArray()['async'] ?? null, false);
        }

        foreach ($this->ids as $id) {
            OpenAI::responses()->delete($id);
        }

        // What the API never sent was not tested live.
        $this->newLine();

        foreach (['function tool', 'custom tool', 'namespace function tool', 'namespace custom tool'] as $what) {
            $this->check("the API sent async on a {$what}", $this->seen[$what] ?? false, true);
        }

        foreach (['function_call', 'custom_tool_call'] as $type) {
            foreach (['created', 'retrieved', 'input item', 'conversation item', 'stream event', 'streamed response.completed'] as $where) {
                $this->check("the API sent async on a {$type}: {$where}", $this->seen["{$type} {$where}"] ?? false, true);
            }
        }

        return $this->failed ? self::FAILURE : self::SUCCESS;
    }

    /**
     * One request: created, retrieved, its calls as input items of the response that follows, then streamed in a conversation.
     *
     * @param  array<string, mixed>  $request
     */
    private function run_(string $title, array $request): void
    {
        $this->case($title);
        $request = ['model' => $this->option('model')] + $request;

        // Created and retrieved, against what the API holds for the same response.
        $created = OpenAI::responses()->create($request);
        $this->ids[] = $created->id;
        $raw = $this->raw("responses/{$created->id}");
        $this->line('  output: '.json_encode(array_map(fn (array $item) => $item['type'].(isset($item['async']) ? ' async='.json_encode($item['async']) : ''), $raw['output'])));

        $this->checkTools('created', $created->tools, $raw['tools']);
        $this->checkCalls('created', $created->output, $raw['output']);

        $retrieved = OpenAI::responses()->retrieve($created->id);
        $this->checkTools('retrieved', $retrieved->tools, $raw['tools']);
        $this->checkCalls('retrieved', $retrieved->output, $raw['output']);

        // The calls come back as input items of the response that answers them.
        $outputs = $this->outputs($raw['output']);

        if ($outputs !== []) {
            $followUp = OpenAI::responses()->create(['model' => $this->option('model'), 'previous_response_id' => $created->id, 'tools' => $request['tools'], 'input' => $outputs]);
            $this->ids[] = $followUp->id;
            $this->checkTools('follow-up', $followUp->tools, $this->raw("responses/{$followUp->id}")['tools']);
            $this->checkCalls('input item', OpenAI::responses()->list($followUp->id, ['limit' => 100])->data, $this->raw("responses/{$followUp->id}/input_items")['data']);
        }

        // Streamed, in a conversation.
        $conversation = OpenAI::conversations()->create([]);

        try {
            $streamed = [];
            $completed = null;

            foreach (OpenAI::responses()->createStreamed($request + ['conversation' => $conversation->id]) as $event) {
                $item = $event->response->item ?? null;

                if ($item instanceof OutputFunctionToolCall || $item instanceof OutputCustomToolCall) {
                    $streamed[$event->event][] = $item;
                }

                if ($event->event === 'response.completed') {
                    $completed = $event->response->response;
                }
            }

            $this->check('streamed response.completed seen', $completed !== null, true);

            if ($completed !== null) {
                $rawStreamed = $this->raw("responses/{$completed->id}");
                $this->checkTools('streamed response.completed', $completed->tools, $rawStreamed['tools']);
                $this->checkCalls('streamed response.completed', $completed->output, $rawStreamed['output']);
                $this->checkCalls('stream event', $streamed['response.output_item.done'] ?? [], $rawStreamed['output'], 'response.output_item.done');

                // When a call is added, it already says whether it is async.
                $expected = array_column($this->calls($rawStreamed['output']), 'async', 'id');

                foreach ($streamed['response.output_item.added'] ?? [] as $call) {
                    $this->check("response.output_item.added {$call->type} {$call->name} ->async", $call->async, $expected[$call->id] ?? null);
                }

                $items = array_map(fn ($entry) => $entry->item, OpenAI::conversations()->items()->list($conversation->id, ['limit' => 100])->data);
                $this->checkCalls('conversation item', $items, $this->raw("conversations/{$conversation->id}/items")['data']);
                OpenAI::responses()->delete($completed->id);
            }
        } finally {
            OpenAI::conversations()->delete($conversation->id);
        }
    }

    /**
     * Every function and custom tool the API sent back, against the one the client parsed.
     *
     * @param  array<int, object>  $tools
     * @param  array<int, array<string, mixed>>  $rawTools
     */
    private function checkTools(string $label, array $tools, array $rawTools, string $prefix = ''): void
    {
        $this->check("{$label}: {$prefix}tools parsed", count($tools), count($rawTools));

        foreach ($rawTools as $index => $raw) {
            $tool = $tools[$index] ?? null;

            if ($tool === null) {
                continue;
            }

            if ($raw['type'] === 'namespace') {
                $this->check("{$label}: {$raw['name']} is a NamespaceTool", $tool instanceof NamespaceTool, true);
                $this->checkTools($label, $tool->tools ?? [], $raw['tools'], 'namespace ');
                $this->checkAsyncKey("{$label} namespace {$raw['name']} toArray()[tools]", array_column($tool->toArray()['tools'], null, 'name'), array_column($raw['tools'], null, 'name'));

                continue;
            }

            if (! in_array($raw['type'], ['function', 'custom'], true)) {
                continue;
            }

            if (($raw['async'] ?? null) === true) {
                $this->seen["{$prefix}{$raw['type']} tool"] = true;
            }

            $this->check("{$label} {$prefix}{$raw['type']} tool {$raw['name']} ->async", $tool->async, $raw['async'] ?? null);

            if ($prefix === '') {
                $this->checkAsyncKey("{$label} {$raw['type']} tool {$raw['name']} toArray()", [$raw['name'] => $tool->toArray()], [$raw['name'] => $raw]);
            }
        }
    }

    /**
     * Every function and custom tool call the API sent, against the one the client parsed with the same id.
     *
     * @param  array<int, object>  $items
     * @param  array<int, array<string, mixed>>  $rawItems
     */
    private function checkCalls(string $where, array $items, array $rawItems, ?string $label = null): void
    {
        $label ??= $where;
        $calls = [];

        foreach ($items as $item) {
            if ($item instanceof OutputFunctionToolCall || $item instanceof OutputCustomToolCall) {
                $calls[$item->id] = $item;
            }
        }

        $rawCalls = $this->calls($rawItems);
        $this->check("{$label}: tool calls parsed", count($calls), count($rawCalls));

        foreach ($rawCalls as $raw) {
            $call = $calls[$raw['id']] ?? null;

            if ($call === null) {
                continue;
            }

            if (($raw['async'] ?? null) === true) {
                $this->seen["{$raw['type']} {$where}"] = true;
            }

            $name = "{$label} {$raw['type']} ".(isset($raw['namespace']) ? "{$raw['namespace']}." : '').$raw['name'];
            $this->check("{$name} ->async", $call->async, $raw['async'] ?? null);
            $this->checkAsyncKey("{$name} toArray()", [$raw['id'] => $call->toArray()], [$raw['id'] => $raw]);
        }
    }

    /**
     * Nothing the API sent may be dropped, and nothing it did not send may be invented.
     *
     * @param  array<string, array<string, mixed>>  $arrays
     * @param  array<string, array<string, mixed>>  $raws
     */
    private function checkAsyncKey(string $label, array $arrays, array $raws): void
    {
        foreach ($raws as $key => $raw) {
            $array = $arrays[$key] ?? [];
            $this->check(
                "{$label}".(count($raws) > 1 ? "[{$key}]" : '').' async',
                array_key_exists('async', $array) ? $array['async'] : '(no key)',
                array_key_exists('async', $raw) ? $raw['async'] : '(no key)',
            );
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @return array<int, array<string, mixed>>
     */
    private function calls(array $items): array
    {
        return array_values(array_filter($items, fn (array $item) => in_array($item['type'], ['function_call', 'custom_tool_call'], true)));
    }

    /**
     * An output for every call of a response.
     *
     * @param  array<int, array<string, mixed>>  $output
     * @return array<int, array<string, mixed>>
     */
    private function outputs(array $output): array
    {
        return array_map(fn (array $call) => $call['type'] === 'function_call'
            ? ['type' => 'function_call_output', 'call_id' => $call['call_id'], 'output' => '[]']
            : ['type' => 'custom_tool_call_output', 'call_id' => $call['call_id'], 'output' => 'saved'], $this->calls($output));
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
