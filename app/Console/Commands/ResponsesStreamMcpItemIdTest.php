<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use OpenAI\Laravel\Facades\OpenAI;
use OpenAI\Responses\Meta\MetaInformation;
use OpenAI\Responses\Responses\CreateStreamedResponse;
use OpenAI\Responses\Responses\Streaming\McpCall;
use OpenAI\Responses\Responses\Streaming\McpListTools;
use Throwable;

/**
 * @see https://github.com/openai-php/client/pull/955
 */
class ResponsesStreamMcpItemIdTest extends Command
{
    /** The five events the pull request changes. */
    private const EVENTS = [
        'response.mcp_list_tools.completed',
        'response.mcp_list_tools.failed',
        'response.mcp_call.in_progress',
        'response.mcp_call.completed',
        'response.mcp_call.failed',
    ];

    protected $signature = 'app:responses-stream-mcp-item-id-test {--model=gpt-4.1}';

    protected $description = 'Test that the streamed MCP call and MCP list tools events keep their item_id and output_index, so the events of two MCP calls can be told apart (openai-php/client#955).';

    private bool $failed = false;

    /** @var array<string, bool> */
    private array $seenRaw = [];

    /** @var array<string, bool> */
    private array $seenClient = [];

    /** @var array<int, string> */
    private array $ids = [];

    public function handle(): int
    {
        // 1. What the API really sends for these events, without the client in between.
        $this->case('raw stream: two MCP calls, one refused by the server');
        $rawKeys = $this->checkRaw($this->rawStream($this->request()));

        // 2. The same request through the client.
        $this->case('client stream: two MCP calls, one refused by the server');
        $this->checkClient($this->request(), $rawKeys, expectTwoCalls: true);

        // 3. A server that is no MCP server: the list of tools fails.
        $this->case('raw stream: a server that is not an MCP server');
        $brokenKeys = $this->checkRaw($this->rawStream($this->brokenRequest()));

        $this->case('client stream: a server that is not an MCP server');
        $this->checkClient($this->brokenRequest(), $brokenKeys, expectTwoCalls: false);

        // 4. Not live: an event without the two fields still parses, and does not invent them.
        foreach (self::EVENTS as $type) {
            $this->case("not live: {$type} without item_id and output_index");
            $attributes = ['type' => $type, 'sequence_number' => 12];
            $event = CreateStreamedResponse::from($attributes + ['__meta' => MetaInformation::from([])]);

            $this->check('->itemId', $event->response->itemId, null);
            $this->check('->outputIndex', $event->response->outputIndex, null);
            $this->check('toArray()', $event->toArray(), ['event' => $type, 'data' => $attributes]);
        }

        // What the API never sent was not tested live.
        $this->newLine();

        foreach (self::EVENTS as $type) {
            $sent = ($this->seenRaw[$type] ?? false) && ($this->seenClient[$type] ?? false);

            $this->check("the API sent {$type} in the raw and the client stream", $sent, true);
        }

        foreach ($this->ids as $id) {
            try {
                OpenAI::responses()->delete($id);
            } catch (Throwable) {
                // A response that failed may not be stored.
            }
        }

        return $this->failed ? self::FAILURE : self::SUCCESS;
    }

    private function case(string $title): void
    {
        $this->newLine();
        $this->line("Case: {$title}");
    }

    /**
     * Two calls: the server refuses the first repository name and answers for the second.
     *
     * @return array<string, mixed>
     */
    private function request(): array
    {
        return [
            'model' => $this->option('model'),
            'tools' => [
                [
                    'type' => 'mcp',
                    'server_label' => 'deepwiki',
                    'server_url' => 'https://mcp.deepwiki.com/mcp',
                    'require_approval' => 'never',
                ],
            ],
            'input' => 'Make two tool calls: 1) deepwiki read_wiki_structure with repoName "not a repo!!" exactly as given, do not correct it. 2) deepwiki read_wiki_structure with repoName "openai-php/client". Then answer in one short sentence.',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function brokenRequest(): array
    {
        return [
            'model' => $this->option('model'),
            'tools' => [
                [
                    'type' => 'mcp',
                    'server_label' => 'broken',
                    'server_url' => 'https://example.com/mcp',
                    'require_approval' => 'never',
                ],
            ],
            'input' => 'Say hello in one short sentence.',
        ];
    }

    /**
     * The events of a stream as the API sent them.
     *
     * @param  array<string, mixed>  $request
     * @return array<int, array<string, mixed>>
     */
    private function rawStream(array $request): array
    {
        $response = Http::withToken(config('openai.api_key'))
            ->timeout(180)
            ->post('https://api.openai.com/v1/responses', $request + ['stream' => true]);

        if ($response->failed()) {
            $this->warn("  note the API answered {$response->status()} instead of a stream: ".$response->body());

            return [];
        }

        $events = [];

        foreach (preg_split('/\r?\n/', $response->body()) as $line) {
            if (! str_starts_with($line, 'data:')) {
                continue;
            }

            $data = json_decode(trim(substr($line, 5)), true);

            if (is_array($data) && isset($data['type'])) {
                $events[] = $data;
            }
        }

        $id = $events[0]['response']['id'] ?? null;

        if (is_string($id)) {
            $this->ids[] = $id;
        }

        return $events;
    }

    /**
     * Every one of the five events of a raw stream has an item_id and an output_index that point at an item of the stream.
     *
     * @param  array<int, array<string, mixed>>  $events
     * @return array<string, array<int, string>> the keys the API sent, by event type
     */
    private function checkRaw(array $events): array
    {
        $this->line('  events: '.json_encode(array_count_values(array_column($events, 'type'))));

        $items = [];
        $keys = [];

        foreach ($events as $event) {
            if ($event['type'] === 'response.output_item.added') {
                $items[$event['output_index']] = $event['item'];
            }

            if ($event['type'] === 'error' || $event['type'] === 'response.failed') {
                $this->line('  '.$event['type'].': '.json_encode($event['error'] ?? $event['response']['error'] ?? null));
            }

            if (! in_array($event['type'], self::EVENTS, true)) {
                continue;
            }

            $this->seenRaw[$event['type']] = true;
            $this->line('  '.json_encode($event));

            $eventKeys = array_keys($event);
            sort($eventKeys);
            $keys[$event['type']] = $eventKeys;

            $this->check("raw {$event['type']} has an item_id", is_string($event['item_id'] ?? null), true);
            $this->check("raw {$event['type']} has an output_index", is_int($event['output_index'] ?? null), true);
            $this->check(
                "raw {$event['type']} item_id is the item at its output_index",
                $items[$event['output_index'] ?? -1]['id'] ?? null,
                $event['item_id'] ?? null,
            );
        }

        return $keys;
    }

    /**
     * Every one of the five events of a client stream kept its item_id and output_index.
     *
     * @param  array<string, mixed>  $request
     * @param  array<string, array<int, string>>  $rawKeys
     */
    private function checkClient(array $request, array $rawKeys, bool $expectTwoCalls): void
    {
        $items = [];
        $types = [];

        /** @var array<string, array<int, string>> $callEvents the events of each MCP call, by item id */
        $callEvents = [];

        try {
            foreach (OpenAI::responses()->createStreamed($request) as $event) {
                $types[] = $event->event;

                if ($event->event === 'response.created') {
                    $this->ids[] = $event->response->response->id;
                }

                if ($event->event === 'response.output_item.added') {
                    $items[$event->response->outputIndex] = $event->response->item;
                }

                $response = $event->response;

                if (! $response instanceof McpCall && ! $response instanceof McpListTools) {
                    continue;
                }

                $this->seenClient[$event->event] = true;
                $array = $event->toArray();
                $this->line('  '.json_encode($array));

                $item = $items[$response->outputIndex ?? -1] ?? null;
                $expectedType = $response instanceof McpCall ? 'mcp_call' : 'mcp_list_tools';

                $this->check("{$event->event} ->itemId is a string", is_string($response->itemId), true);
                $this->check("{$event->event} ->outputIndex is an int", is_int($response->outputIndex), true);
                $this->check("{$event->event} ->itemId is the item at ->outputIndex", $item->id ?? null, $response->itemId);
                $this->check("{$event->event} item at ->outputIndex is a {$expectedType}", $item->type ?? null, $expectedType);
                $this->check("{$event->event} toArray()[data][item_id]", $array['data']['item_id'] ?? null, $response->itemId);
                $this->check("{$event->event} toArray()[data][output_index]", $array['data']['output_index'] ?? null, $response->outputIndex);

                // Nothing the API sent may be dropped, and nothing it did not send may be invented.
                if (isset($rawKeys[$event->event])) {
                    $keys = array_keys($array['data']);
                    sort($keys);
                    $this->check("{$event->event} toArray()[data] has the keys the API sent", $keys, $rawKeys[$event->event]);
                }

                if ($response instanceof McpCall && is_string($response->itemId)) {
                    $callEvents[$response->itemId][] = $event->event;
                }
            }
        } catch (Throwable $e) {
            $this->warn('  note the stream ended with '.$e::class.': '.$e->getMessage());
        }

        $this->line('  events: '.json_encode(array_count_values($types)));

        if (! $expectTwoCalls) {
            return;
        }

        // The point of the pull request: with two calls, each event says which call it is about.
        $this->check('the events belong to two different MCP calls', count($callEvents), 2);

        foreach ($callEvents as $itemId => $events) {
            $this->line("  {$itemId}: ".implode(', ', $events));
            $this->check("call {$itemId} has an in_progress event", in_array('response.mcp_call.in_progress', $events, true), true);
            $this->check(
                "call {$itemId} has exactly one completed or failed event",
                count(array_intersect($events, ['response.mcp_call.completed', 'response.mcp_call.failed'])),
                1,
            );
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
