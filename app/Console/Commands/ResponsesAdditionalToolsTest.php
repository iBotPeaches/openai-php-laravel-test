<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use OpenAI\Laravel\Facades\OpenAI;
use OpenAI\Responses\Responses\Output\OutputAdditionalTools;
use OpenAI\Responses\Responses\Output\OutputFunctionToolCall;
use OpenAI\Responses\Responses\Tool\FunctionTool;
use Throwable;

/**
 * @see https://github.com/openai-php/client/pull/950
 */
class ResponsesAdditionalToolsTest extends Command
{
    protected $signature = 'app:responses-additional-tools-test {--model=gpt-5.5}';

    protected $description = 'Test that an additional_tools item is parsed when a response is created, retrieved and streamed, and in its input items and conversation items.';

    private bool $failed = false;

    public function handle(): int
    {
        $conversation = OpenAI::conversations()->create();
        $this->info("Conversation: {$conversation->id}");

        $parameters = [
            'model' => $this->option('model'),
            'conversation' => $conversation->id,
            'input' => [
                [
                    'type' => 'additional_tools',
                    'role' => 'developer',
                    'tools' => [
                        [
                            'type' => 'function',
                            'name' => 'list_open_orders',
                            'description' => 'List open orders for a customer ID.',
                            'parameters' => [
                                'type' => 'object',
                                'properties' => [
                                    'customer_id' => ['type' => 'string'],
                                ],
                                'required' => ['customer_id'],
                                'additionalProperties' => false,
                            ],
                            'strict' => true,
                        ],
                    ],
                ],
                [
                    'role' => 'user',
                    'content' => 'List open orders for customer ID 12345',
                ],
            ],
        ];

        try {
            $response = $this->step('responses()->create()', fn () => OpenAI::responses()->create($parameters));

            if ($response !== null) {
                $this->line(json_encode($response->toArray()['output'], JSON_PRETTY_PRINT));

                $this->check(
                    'the model called the tool that the additional_tools item made available',
                    collect($response->output)->contains(
                        fn ($item) => $item instanceof OutputFunctionToolCall && $item->name === 'list_open_orders'
                    ),
                );

                $retrieved = $this->step('responses()->retrieve()', fn () => OpenAI::responses()->retrieve($response->id));

                if ($retrieved !== null) {
                    $this->reportItems('output of responses()->retrieve()', $retrieved->output, required: false);
                }

                $inputItems = $this->step('responses()->list()', fn () => OpenAI::responses()->list($response->id));

                if ($inputItems !== null) {
                    $this->line(json_encode($inputItems->toArray(), JSON_PRETTY_PRINT));
                    $this->reportItems('input items of responses()->list()', $inputItems->data);
                }
            }

            $conversationItems = $this->step(
                'conversations()->items()->list()',
                fn () => OpenAI::conversations()->items()->list($conversation->id),
            );

            if ($conversationItems !== null) {
                $this->line(json_encode($conversationItems->toArray(), JSON_PRETTY_PRINT));

                // Each entry is a ConversationItem that wraps the parsed item.
                $items = array_map(fn ($entry) => $entry->item, $conversationItems->data);
                $this->reportItems('items of conversations()->items()->list()', $items);

                $additionalTools = collect($items)->first(fn ($item) => $item instanceof OutputAdditionalTools);

                if ($additionalTools !== null) {
                    $retrievedItem = $this->step(
                        'conversations()->items()->retrieve()',
                        fn () => OpenAI::conversations()->items()->retrieve($conversation->id, $additionalTools->id),
                    );

                    if ($retrievedItem !== null) {
                        $this->reportItems('item of conversations()->items()->retrieve()', [$retrievedItem->item]);
                    }
                }
            }

            $this->step('responses()->createStreamed()', function () use ($parameters) {
                $streamConversation = OpenAI::conversations()->create();

                try {
                    $stream = OpenAI::responses()->createStreamed([...$parameters, 'conversation' => $streamConversation->id]);

                    foreach ($stream as $event) {
                        $item = $event->response->item ?? null;

                        if ($item instanceof OutputAdditionalTools) {
                            $this->line("  {$event->event}: additional_tools {$item->id}");
                        }
                    }
                } finally {
                    OpenAI::conversations()->delete($streamConversation->id);
                }

                return true;
            });
        } finally {
            OpenAI::conversations()->delete($conversation->id);
        }

        return $this->failed ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Run a call and report a parsing error (the "Uh oh! We do not recognize this type." of issue #949) instead of dying on it.
     *
     * @template TResult
     *
     * @param  callable(): TResult  $call
     * @return TResult|null
     */
    private function step(string $label, callable $call): mixed
    {
        try {
            $result = $call();
        } catch (Throwable $e) {
            $this->failed = true;
            $this->error("FAIL  {$label}: ".$e::class.': '.$e->getMessage());

            return null;
        }

        $this->info("PASS  {$label} parsed");

        return $result;
    }

    /**
     * @param  array<int, object>  $items
     */
    private function reportItems(string $label, array $items, bool $required = true): void
    {
        $additionalTools = array_values(array_filter($items, fn ($item) => $item instanceof OutputAdditionalTools));

        if ($additionalTools === []) {
            $required
                ? $this->check("{$label} contain an additional_tools item", false)
                : $this->line("      {$label}: no additional_tools item (not expected there)");

            return;
        }

        foreach ($additionalTools as $item) {
            $this->check(
                "{$label}: additional_tools {$item->id} (role {$item->role}) kept its function tool",
                collect($item->tools)->contains(
                    fn ($tool) => $tool instanceof FunctionTool && $tool->name === 'list_open_orders'
                ),
            );
        }
    }

    private function check(string $label, bool $passed): void
    {
        if ($passed) {
            $this->info("PASS  {$label}");

            return;
        }

        $this->failed = true;
        $this->error("FAIL  {$label}");
    }
}
