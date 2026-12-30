<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use OpenAI\Laravel\Facades\OpenAI;
use OpenAI\Responses\Responses\CreateResponse;
use OpenAI\Responses\Responses\RetrieveResponse;

class ResponsesConversationTest extends Command
{
    protected $signature = 'app:responses-conversation-test {--model=gpt-6.3-astra}';

    protected $description = 'Test that the conversation and the completion time of a response are kept when created, retrieved and streamed.';

    private bool $failed = false;

    public function handle(): int
    {
        $conversation = OpenAI::conversations()->create([
            'metadata' => ['topic' => 'response conversation test'],
        ]);
        $this->line("Conversation: {$conversation->id}");

        try {
            foreach (['with a conversation' => $conversation->id, 'without a conversation' => null] as $label => $conversationId) {
                $request = [
                    'model' => $this->option('model'),
                    'input' => 'Say hello in one short sentence.',
                    ...($conversationId !== null ? ['conversation' => $conversationId] : []),
                ];

                $this->newLine();
                $this->line("Case: {$label}");

                // What the API really sends, without the client in between.
                $raw = Http::withToken(config('openai.api_key'))
                    ->post('https://api.openai.com/v1/responses', $request)
                    ->throw()
                    ->json();

                $this->line('Raw conversation: '.json_encode($raw['conversation'] ?? null));
                $this->line('Raw completed_at: '.json_encode($raw['completed_at'] ?? null));

                $expected = $conversationId !== null ? ['id' => $conversationId] : null;
                $this->check('raw conversation', $raw['conversation'] ?? null, $expected);
                $this->check('raw completed_at is an int', is_int($raw['completed_at'] ?? null), true);
                OpenAI::responses()->delete($raw['id']);

                $created = OpenAI::responses()->create($request);
                $this->checkResponse('created', $created, $expected, completed: true);

                $retrieved = OpenAI::responses()->retrieve($created->id);
                $this->checkResponse('retrieved', $retrieved, $expected, completed: true);
                $this->check('retrieved ->completedAt matches created', $retrieved->completedAt, $created->completedAt);

                OpenAI::responses()->delete($created->id);

                $events = 0;

                foreach (OpenAI::responses()->createStreamed($request) as $event) {
                    if (! in_array($event->event, ['response.created', 'response.in_progress', 'response.completed'], true)) {
                        continue;
                    }

                    $events++;
                    $this->checkResponse(
                        "streamed {$event->event}",
                        $event->response->response,
                        $expected,
                        completed: $event->event === 'response.completed',
                    );

                    if ($event->event === 'response.completed') {
                        OpenAI::responses()->delete($event->response->response->id);
                    }
                }

                $this->check('streamed lifecycle events', $events, 3);
            }
        } finally {
            OpenAI::conversations()->delete($conversation->id);
            $this->newLine();
            $this->line("Deleted conversation: {$conversation->id}");
        }

        return $this->failed ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @param  array{id: string}|null  $expected
     */
    private function checkResponse(string $label, CreateResponse|RetrieveResponse $response, ?array $expected, bool $completed): void
    {
        $this->check("{$label} ->conversation?->id", $response->conversation?->id, $expected['id'] ?? null);

        if ($completed) {
            $this->check(
                "{$label} ->completedAt is at or after ->createdAt ({$response->completedAt})",
                is_int($response->completedAt) && $response->completedAt >= $response->createdAt,
                true,
            );
        } else {
            $this->check("{$label} ->completedAt", $response->completedAt, null);
        }

        // toArray() always has the two keys, like the other keys of these classes.
        $array = $response->toArray();

        foreach (['conversation', 'completed_at'] as $key) {
            $this->check("{$label} toArray() has {$key}", array_key_exists($key, $array), true);
        }

        $this->check("{$label} toArray()[conversation]", $array['conversation'] ?? null, $expected);
        $this->check("{$label} toArray()[completed_at]", $array['completed_at'] ?? null, $response->completedAt);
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
