<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use OpenAI\Contracts\ClientContract;
use OpenAI\Exceptions\InvalidArgumentException;
use OpenAI\Responses\Agents\Sessions\AgentSessionStreamedResponse;
use OpenAI\Responses\Agents\Sessions\Streaming\CommandExecutionOutputDelta;
use OpenAI\Responses\Agents\Sessions\Streaming\ContentPart;
use OpenAI\Responses\Agents\Sessions\Streaming\Environment;
use OpenAI\Responses\Agents\Sessions\Streaming\EnvironmentReset;
use OpenAI\Responses\Agents\Sessions\Streaming\OutputTextDelta;
use OpenAI\Responses\Agents\Sessions\Streaming\OutputTextDone;
use OpenAI\Responses\Agents\Sessions\Streaming\ReasoningSummaryPart;
use OpenAI\Responses\Agents\Sessions\Streaming\ReasoningSummaryTextDelta;
use OpenAI\Responses\Agents\Sessions\Streaming\ReasoningSummaryTextDone;
use OpenAI\Responses\Agents\Sessions\Streaming\Session;
use OpenAI\Responses\Agents\Sessions\Streaming\Subagent;
use OpenAI\Responses\Agents\Sessions\Streaming\Turn;
use OpenAI\Responses\Agents\Sessions\Streaming\TurnItem;
use OpenAI\Responses\StreamResponse;
use RuntimeException;

class AgentSessionStreamTest extends Command
{
    protected $signature = 'app:agent-session-stream-test {--model=gpt-5.4} {--raw : Dump every event as JSON}';

    protected $description = 'Test Agent Session streaming (beta): create a session streamed, then stream the events of a follow-up turn.';

    public function handle(ClientContract $client): int
    {
        $sessions = $client->agents()->sessions();

        $parameters = [
            'agent' => [
                'model' => $this->option('model'),
                'instructions' => 'Be brief.',
            ],
            'environment' => ['type' => 'none'],
            'input' => 'Name one primary colour.',
            'metadata' => ['source' => 'openai-php-laravel-test'],
        ];

        // create() must reject stream: true and point to createStreamed(). No request is sent.
        $this->info('--- Create rejects stream ---');
        try {
            $sessions->create([...$parameters, 'stream' => true]);
            $this->error('create() accepted stream: true.');

            return self::FAILURE;
        } catch (InvalidArgumentException $e) {
            $this->info('Rejected: '.$e->getMessage());
        }

        $sessionId = null;

        try {
            // Create a session and stream its first turn.
            $this->newLine();
            $this->info('--- Create session streamed ---');
            $stream = $sessions->createStreamed($parameters);
            $sessionId = $this->consume($stream);
            unset($stream);

            if ($sessionId === null) {
                throw new RuntimeException('The stream never reported a session ID.');
            }

            // Open the event stream before sending input, so the turn's first events aren't missed.
            // The boolean checks that it reaches the query string as "false" rather than "0".
            $this->newLine();
            $this->info('--- Stream session events ---');
            $stream = $sessions->events()->stream($sessionId, ['include_obfuscation' => false]);

            $sessions->events()->create($sessionId, [
                'events' => [
                    [
                        'type' => 'agent.session.input.message',
                        'input' => [
                            [
                                'role' => 'user',
                                'content' => [
                                    ['type' => 'input_text', 'text' => 'And another one?'],
                                ],
                            ],
                        ],
                    ],
                ],
            ]);
            $this->info('Event sent.');

            $this->consume($stream);
            unset($stream);
        } finally {
            if ($sessionId !== null) {
                $this->newLine();
                $this->info('--- Delete session ---');
                $deleted = $sessions->delete($sessionId);
                $this->info("Deleted session ID: {$deleted->id}, Object: {$deleted->object}, Deleted: ".var_export($deleted->deleted, true));
            }
        }

        return self::SUCCESS;
    }

    /**
     * Read a stream until the root turn ends, and return the session ID it reported.
     *
     * The connection stays open between turns and a session goes idle whether or not the turn
     * succeeded, so the root turn (the one without a subagent ID) is what marks the end.
     *
     * @param  StreamResponse<AgentSessionStreamedResponse>  $stream
     */
    private function consume(StreamResponse $stream): ?string
    {
        $sessionId = null;
        $counts = [];
        $text = '';

        foreach ($stream as $response) {
            $event = $response->response;
            $counts[$response->event] = ($counts[$response->event] ?? 0) + 1;
            $sessionId ??= $event instanceof Session ? $event->session->id : ($event->sessionId ?? null);

            if ($response->event !== $event->type) {
                $this->warn("Event name {$response->event} does not match the payload type {$event->type}.");
            }

            if ($this->option('raw')) {
                $this->line(json_encode($response->toArray(), JSON_PRETTY_PRINT));
            } else {
                $this->line("[{$response->event}] ".$this->describe($event));
            }

            if ($event instanceof OutputTextDelta) {
                $text .= $event->delta;
            }

            if (! $event instanceof Turn || $event->turn->subagentId !== null) {
                continue;
            }

            if ($response->event === 'agent.session.turn.completed') {
                break;
            }

            if (in_array($response->event, ['agent.session.turn.failed', 'agent.session.turn.cancelled'], true)) {
                throw new RuntimeException($event->turn->error['message'] ?? 'The turn did not complete.');
            }
        }

        ksort($counts);
        $this->info('Output text: '.$text);
        $this->info('Events: '.array_sum($counts).' in total, '.json_encode($counts));

        return $sessionId;
    }

    private function describe(object $event): string
    {
        return match (true) {
            $event instanceof Session => "Session ID: {$event->session->id}, Status: {$event->session->status}, Model: {$event->session->agent->model}",
            $event instanceof Environment => 'Environment: '.json_encode($event->environment),
            $event instanceof EnvironmentReset => "Environment ID: {$event->environmentId}, Reset count: {$event->resetCount}",
            $event instanceof Turn => "Turn ID: {$event->turnId}, Status: {$event->turn->status}, Subagent ID: ".var_export($event->turn->subagentId, true)
                .', Error: '.json_encode($event->turn->error)
                .', Usage: '.($event->usage !== null ? "{$event->usage->inputTokens} input, {$event->usage->outputTokens} output, {$event->usage->totalTokens} total tokens" : 'null'),
            $event instanceof TurnItem => 'Output index: '.var_export($event->outputIndex, true).', Item: '.($event->item['type'] ?? '?').' '.($event->item['id'] ?? '').' ('.($event->item['status'] ?? 'no status').')',
            $event instanceof ContentPart => "Item ID: {$event->itemId}, Content index: {$event->contentIndex}, Part: ".json_encode($event->part),
            $event instanceof OutputTextDelta => "Item ID: {$event->itemId}, Delta: ".json_encode($event->delta).', Obfuscation: '.var_export($event->obfuscation, true),
            $event instanceof OutputTextDone => "Item ID: {$event->itemId}, Text: ".json_encode($event->text),
            $event instanceof ReasoningSummaryPart => "Item ID: {$event->itemId}, Summary index: {$event->summaryIndex}, Status: ".var_export($event->status, true).', Part: '.json_encode($event->part),
            $event instanceof ReasoningSummaryTextDelta => "Item ID: {$event->itemId}, Summary index: {$event->summaryIndex}, Delta: ".json_encode($event->delta),
            $event instanceof ReasoningSummaryTextDone => "Item ID: {$event->itemId}, Summary index: {$event->summaryIndex}, Text: ".json_encode($event->text),
            $event instanceof CommandExecutionOutputDelta => "Item ID: {$event->itemId}, Output index: {$event->outputIndex}, Delta: ".json_encode($event->delta),
            $event instanceof Subagent => "Subagent ID: {$event->subagent->id}, Name: ".var_export($event->subagent->name, true).", Status: {$event->subagent->status}",
            default => json_encode($event->toArray()),
        };
    }
}
