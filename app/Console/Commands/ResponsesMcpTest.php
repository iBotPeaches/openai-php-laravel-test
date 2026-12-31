<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use OpenAI\Laravel\Facades\OpenAI;
use OpenAI\Responses\Responses\GenericResponseError;
use OpenAI\Responses\Responses\McpGenericResponseError;
use OpenAI\Responses\Responses\Output\OutputMcpCall;

class ResponsesMcpTest extends Command
{
    private const STATUSES = ['in_progress', 'completed', 'incomplete', 'calling', 'failed'];

    protected $signature = 'app:responses-mcp-test {--model=gpt-4.1}';

    protected $description = 'Test that the status of an MCP call and the type of its error are kept when created, retrieved, streamed and listed as input or conversation items.';

    private bool $failed = false;

    /** @var array<string, bool> */
    private array $seen = [];

    /** @var array<int, string> */
    private array $ids = [];

    public function handle(): int
    {
        // 1. One call that works and one the server refuses: the statuses completed and failed.
        $this->case('raw create, client retrieve');
        $raw = $this->rawCreate($this->request());
        $this->checkCalls('retrieved', OpenAI::responses()->retrieve($raw['id'])->output, $raw['output']);

        $this->case('client create');
        $created = OpenAI::responses()->create($this->request());
        $this->ids[] = $created->id;
        $this->checkCalls('created', $created->output, $this->raw("responses/{$created->id}")['output']);

        // 2. The calls come back as input items of the response that follows.
        $this->case('input items of a follow-up response');
        $followUp = OpenAI::responses()->create([
            'model' => $this->option('model'),
            'previous_response_id' => $created->id,
            'input' => 'Thanks. Reply with the single word "done" and call no tool.',
        ]);
        $this->ids[] = $followUp->id;
        $this->checkCalls(
            'input item',
            OpenAI::responses()->list($followUp->id, ['limit' => 100])->data,
            $this->raw("responses/{$followUp->id}/input_items", ['limit' => 100])['data'],
        );

        // 3. And as items of a conversation.
        $this->case('conversation items');
        $conversation = OpenAI::conversations()->create([]);
        $inConversation = OpenAI::responses()->create($this->request() + ['conversation' => $conversation->id]);
        $this->ids[] = $inConversation->id;
        $this->checkCalls(
            'conversation item',
            array_map(
                fn ($item) => $item->item,
                OpenAI::conversations()->items()->list($conversation->id, ['limit' => 100])->data,
            ),
            $this->raw("conversations/{$conversation->id}/items", ['limit' => 100])['data'],
        );
        OpenAI::conversations()->delete($conversation->id);

        // 4. Streamed: a call is in progress when added, and completed or failed when done.
        $this->case('client stream');
        $streamed = [];
        $completed = null;

        foreach (OpenAI::responses()->createStreamed($this->request()) as $event) {
            if (in_array($event->event, ['response.output_item.added', 'response.output_item.done'], true)
                && $event->response->item instanceof OutputMcpCall) {
                $streamed[$event->event][] = $event->response->item;
            }

            if ($event->event === 'response.completed') {
                $completed = $event->response->response;
                $this->ids[] = $completed->id;
            }
        }

        $this->check('streamed response.completed seen', $completed !== null, true);

        foreach ($streamed['response.output_item.added'] ?? [] as $call) {
            $this->seen["status {$call->status}"] = true;
            $this->check("added {$call->name} ->status is a known status", in_array($call->status, self::STATUSES, true), true);
            $this->check("added {$call->name} toArray()[status]", $call->toArray()['status'] ?? null, $call->status);
        }

        if ($completed !== null) {
            $rawOutput = $this->raw("responses/{$completed->id}")['output'];
            $this->checkCalls('done event', $streamed['response.output_item.done'] ?? [], $rawOutput);
            $this->checkCalls('completed event', $completed->output, $rawOutput);
        }

        // 5. An http_error and an mcp_protocol_error need a server that breaks on demand, which no public one does.
        // So these two are not live: they are the payloads of the API reference, run through the client.
        foreach ([
            ['type' => 'http_error', 'code' => 401, 'message' => 'Unauthorized'],
            ['type' => 'mcp_protocol_error', 'code' => -32602, 'message' => 'Invalid params'],
        ] as $error) {
            $this->case("not live: {$error['type']}");
            $this->checkCalls('parsed', [OutputMcpCall::from($item = [
                'id' => 'mcp_123',
                'type' => 'mcp_call',
                'status' => 'failed',
                'approval_request_id' => null,
                'arguments' => '{}',
                'error' => $error,
                'name' => 'ask_question',
                'output' => null,
                'server_label' => 'deepwiki',
            ])], [$item]);
        }

        // What the API never sent was not tested at all.
        $this->newLine();

        foreach (['status completed', 'status failed', 'status in_progress', 'error mcp_tool_execution_error'] as $what) {
            $this->check("the API sent {$what} at least once", $this->seen[$what] ?? false, true);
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
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    private function raw(string $path, array $query = []): array
    {
        return Http::withToken(config('openai.api_key'))
            ->get("https://api.openai.com/v1/{$path}", $query)
            ->throw()
            ->json();
    }

    /**
     * Every MCP call the API sent, against the one the client parsed with the same id.
     *
     * @param  array<int, object>  $items
     * @param  array<int, array<string, mixed>>  $rawItems
     */
    private function checkCalls(string $label, array $items, array $rawItems): void
    {
        $calls = [];

        foreach ($items as $item) {
            if ($item instanceof OutputMcpCall) {
                $calls[$item->id] = $item;
            }
        }

        $rawCalls = array_values(array_filter($rawItems, fn (array $item) => $item['type'] === 'mcp_call'));

        $this->check("{$label}: the API sent MCP calls", $rawCalls !== [], true);
        $this->check("{$label}: MCP calls parsed", count($calls), count($rawCalls));

        foreach ($rawCalls as $raw) {
            $call = $calls[$raw['id']] ?? null;

            if ($call === null) {
                $this->check("{$label}: call {$raw['id']} parsed", false, true);

                continue;
            }

            $name = "{$label} {$raw['name']}(".$raw['arguments'].')';
            $array = $call->toArray();
            $status = $raw['status'] ?? null;

            if ($status !== null) {
                $this->seen["status {$status}"] = true;
            }

            // Nothing the API sent may be dropped, and nothing it did not send may be invented.
            $this->check("{$name} ->status", $call->status, $status);
            $this->check("{$name} toArray()[status]", $array['status'] ?? null, $status);
            $this->check("{$name} toArray() has status", array_key_exists('status', $array), $status !== null);

            $error = $raw['error'] ?? null;

            if (! is_array($error)) {
                $this->check("{$name} ->error", $call->error?->toArray(), is_string($error) ? ['code' => 'unknown_error', 'message' => $error] : null);

                continue;
            }

            $this->seen["error {$error['type']}"] = true;
            $this->check("{$name} ->error->type", $call->error?->type, $error['type']);
            $this->check("{$name} toArray()[error][type]", $array['error']['type'] ?? null, $error['type']);

            if (isset($error['content'])) {
                $this->check("{$name} ->error is a McpGenericResponseError", $call->error instanceof McpGenericResponseError, true);
                $this->check("{$name} ->error->content[0][text]", $call->error->content[0]['text'] ?? null, $error['content'][0]['text']);

                continue;
            }

            // The client keeps a code as a string, whatever the API sent.
            $this->check("{$name} ->error is a GenericResponseError", $call->error instanceof GenericResponseError, true);
            $this->check("{$name} ->error->code", $call->error->code ?? null, (string) $error['code']);
            $this->check("{$name} ->error->message", $call->error->message ?? null, $error['message']);
            $this->check("{$name} toArray()[error]", $array['error'], ['code' => (string) $error['code'], 'message' => $error['message'], 'type' => $error['type']]);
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
