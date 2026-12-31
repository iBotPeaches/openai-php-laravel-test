<?php

namespace App\Console\Commands;

use Closure;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use OpenAI\Contracts\ClientContract;
use OpenAI\Exceptions\ErrorException;
use OpenAI\Responses\Agents\Sessions\AgentSessionStreamedResponse;
use OpenAI\Responses\Agents\Sessions\Streaming\BudgetConsumedPercentage;
use OpenAI\Responses\Agents\Sessions\Streaming\Outcome;
use OpenAI\Responses\Agents\Sessions\Streaming\OutcomeEvaluation;
use OpenAI\Responses\Agents\Sessions\Streaming\OutputTextDelta;
use OpenAI\Responses\Agents\Sessions\Streaming\Session;
use OpenAI\Responses\Agents\Sessions\Streaming\Turn;
use OpenAI\Responses\StreamResponse;
use RuntimeException;

/**
 * @see https://github.com/openai-php/client/pull/933
 */
class AgentSessionOutcomeTest extends Command
{
    protected $signature = 'app:agent-session-outcome-test
        {--model=gpt-5.4 : Model of the agent}
        {--evaluator-model= : Model of the outcome evaluator, the agent model by default}
        {--max-iterations=2 : Evaluations the outcome allows (1-10)}
        {--budget-limit=5 : Spend limit in USD cents of the budget session}
        {--budget-turns=4 : Turns to spend on the budget session before giving up on a budget event}
        {--skip-outcome : Skip the outcome session}
        {--skip-budget : Skip the budget session}
        {--raw : Dump every event as JSON}';

    protected $description = 'Test the outcome and budget events of an Agent Session stream (beta): outcome set, evaluations and their verdict, outcome cleared, and budget consumed percentage.';

    private const EVALUATION_EVENTS = [
        'agent.session.outcome.evaluation.started',
        'agent.session.outcome.evaluation.heartbeat',
        'agent.session.outcome.evaluation.completed',
        'agent.session.outcome.evaluation.failed',
        'agent.session.outcome.evaluation.interrupted',
    ];

    public function handle(ClientContract $client): int
    {
        $failures = [
            ...($this->option('skip-outcome') ? [] : $this->testOutcome($client)),
            ...($this->option('skip-budget') ? [] : $this->testBudget($client)),
        ];

        $this->newLine();

        if ($failures !== []) {
            foreach ($failures as $failure) {
                $this->error($failure);
            }

            return self::FAILURE;
        }

        $this->info('Every outcome and budget event the streams held was read.');

        return self::SUCCESS;
    }

    /**
     * A session with an outcome: the stream reports the outcome, then every evaluation of a turn.
     *
     * @return list<string>
     */
    private function test_outcome(ClientContract $client): array
    {
        $sessions = $client->agents()->sessions();
        $maxIterations = (int) $this->option('max-iterations');
        $failures = [];
        $sessionId = null;

        $outcome = fn (string $input): array => [
            'type' => 'agent.session.input.set_outcome',
            'outcome' => [
                'model' => $this->option('evaluator-model') ?: $this->option('model'),
                'input' => $input,
                'max_iterations' => $maxIterations,
            ],
        ];

        try {
            // The evaluator only sees the files of the workspace, so the session needs an environment.
            $this->info('--- Create session with an outcome, streamed ---');
            $stream = $sessions->createStreamed([
                'agent' => [
                    'model' => $this->option('model'),
                    'instructions' => 'Be brief. Do exactly what is asked and nothing more.',
                ],
                'environment' => ['type' => 'openai_hosted'],
                'input' => 'Write a file named order.md that lists three items with a price each.',
                'events' => [
                    $outcome('order.md lists three items with a price each, and ends with a line "Total: <sum>" where the sum of the prices is correct.'),
                ],
                'metadata' => ['source' => 'openai-php-laravel-test'],
            ]);

            // A turn that needs a revision is followed by another turn, so the turn doesn't mark the end: the evaluation does.
            $seen = $this->consume($stream, $sessionId, function (string $name, object $event) use ($maxIterations): bool {
                $this->throwOnFailedTurn($name, $event);

                return $name === 'agent.session.outcome.evaluation.failed'
                    || ($name === 'agent.session.outcome.evaluation.completed'
                        && ($event->evaluation->verdict === 'pass' || $event->evaluation->iteration >= $maxIterations));
            });
            unset($stream);

            $set = $seen['agent.session.outcome.set'][0] ?? null;

            if (! $set instanceof Outcome) {
                $failures[] = 'The stream never reported agent.session.outcome.set.';
            }

            $completed = $seen['agent.session.outcome.evaluation.completed'] ?? [];

            if ($completed === []) {
                $failures[] = 'The stream never reported agent.session.outcome.evaluation.completed.';
            }

            foreach (self::EVALUATION_EVENTS as $name) {
                foreach ($seen[$name] ?? [] as $event) {
                    $evaluation = $event->evaluation;

                    if ($set instanceof Outcome && $evaluation->outcomeId !== $set->outcomeId) {
                        $failures[] = "{$name}: outcome ID {$evaluation->outcomeId} is not the one that was set ({$set->outcomeId}).";
                    }

                    if ($evaluation->sessionId !== $sessionId || $evaluation->turnId !== $event->turnId) {
                        $failures[] = "{$name}: the evaluation does not carry the session and turn of its event.";
                    }
                }
            }

            foreach ($completed as $event) {
                $evaluation = $event->evaluation;

                if (! in_array($evaluation->verdict, ['pass', 'needs_revision'], true)) {
                    $failures[] = 'A completed evaluation has the verdict '.var_export($evaluation->verdict, true).'.';
                }

                if ($evaluation->usage === null) {
                    $this->warn("The completed evaluation {$evaluation->id} has no usage.");
                }
            }

            $this->newLine();
            $this->info('Verdicts: '.json_encode(array_map(fn (OutcomeEvaluation $event) => "#{$event->evaluation->iteration} {$event->evaluation->verdict}", $completed)));

            // Replacing the outcome gives it a new ID, clearing it reports that ID again.
            $this->newLine();
            $this->info('--- Replace, then clear the outcome ---');
            $stream = $sessions->events()->stream($sessionId);

            $sessions->events()->create($sessionId, ['events' => [$outcome('order.md has a heading.')]]);
            $this->info('Sent agent.session.input.set_outcome.');
            $sessions->events()->create($sessionId, ['events' => [['type' => 'agent.session.input.clear_outcome']]]);
            $this->info('Sent agent.session.input.clear_outcome.');

            $seen = $this->consume($stream, $sessionId, fn (string $name): bool => $name === 'agent.session.outcome.cleared');
            unset($stream);

            $replaced = $seen['agent.session.outcome.set'][0] ?? null;
            $cleared = $seen['agent.session.outcome.cleared'][0] ?? null;

            if (! $replaced instanceof Outcome) {
                $failures[] = 'Replacing the outcome never reported agent.session.outcome.set.';
            } elseif ($set instanceof Outcome && $replaced->outcomeId === $set->outcomeId) {
                $failures[] = "Replacing the outcome kept the outcome ID {$set->outcomeId}.";
            }

            if (! $cleared instanceof Outcome) {
                $failures[] = 'Clearing the outcome never reported agent.session.outcome.cleared.';
            } elseif ($replaced instanceof Outcome && $cleared->outcomeId !== $replaced->outcomeId) {
                $failures[] = "The cleared outcome {$cleared->outcomeId} is not the one that was set ({$replaced->outcomeId}).";
            }
        } finally {
            $this->delete($client, $sessionId);
        }

        return $failures;
    }

    /**
     * A session with a spend limit so small that a single turn crosses its thresholds.
     *
     * @return list<string>
     */
    private function test_budget(ClientContract $client): array
    {
        $sessions = $client->agents()->sessions();
        $limit = (int) $this->option('budget-limit');
        $failures = [];
        $sessionId = null;

        try {
            $this->newLine();
            $this->info("--- Create session with a spend limit of {$limit} cent(s), streamed ---");
            $stream = $sessions->createStreamed([
                'agent' => [
                    'model' => $this->option('model'),
                ],
                'environment' => ['type' => 'none'],
                'input' => 'Write a 1500 word essay on the history of the bicycle.',
                'spend_control' => ['limit' => $limit],
                'metadata' => ['source' => 'openai-php-laravel-test'],
            ]);

            // Running out of budget fails the turn, which is fine here. The session event after the turn marks the end.
            $turnEnded = false;
            $done = function (string $name, object $event) use (&$turnEnded): bool {
                if ($event instanceof Turn && $event->turn->subagentId === null && $name !== 'agent.session.turn.created' && $name !== 'agent.session.turn.in_progress') {
                    $turnEnded = true;
                }

                return $name === 'agent.session.budget_reached'
                    || $name === 'agent.session.failed'
                    || ($turnEnded && $name === 'agent.session.idle');
            };
            $seen = $this->consume($stream, $sessionId, $done);
            unset($stream);

            // Spend is read with a lag, so the first turn can end before a threshold is reported. Keep spending until one is.
            for ($turn = 2; $turn <= (int) $this->option('budget-turns') && $seen === []; $turn++) {
                $this->newLine();
                $this->info("--- Turn {$turn} ---");
                $this->info('Spend control: '.json_encode($sessions->retrieve($sessionId)->spendControl));
                $stream = $sessions->events()->stream($sessionId);

                try {
                    $sessions->events()->create($sessionId, [
                        'events' => [
                            [
                                'type' => 'agent.session.input.message',
                                'input' => [
                                    ['role' => 'user', 'content' => [['type' => 'input_text', 'text' => 'Now write another one, on the history of the train.']]],
                                ],
                            ],
                        ],
                    ]);
                } catch (ErrorException $e) {
                    // Once the limit is reached, the API takes no more input.
                    $this->warn('Input rejected: '.$e->getMessage());

                    break;
                }

                $turnEnded = false;
                $seen = $this->consume($stream, $sessionId, $done);
                unset($stream);
            }

            $budget = $seen['agent.session.budget_consumed_percentage'] ?? [];

            foreach ($budget as $event) {
                if ($event->sessionId !== $sessionId) {
                    $failures[] = "A budget event carries the session {$event->sessionId}.";
                }

                if ($event->thresholdPercentage < 1 || $event->thresholdPercentage > 100) {
                    $failures[] = "A budget event has the threshold {$event->thresholdPercentage}.";
                }

                if (($event->spendControl['limit'] ?? null) !== $limit || ($event->spendControl['currency'] ?? null) !== 'usd') {
                    $failures[] = 'A budget event has the spend control '.json_encode($event->spendControl).", not {$limit} usd.";
                }
            }

            $this->newLine();
            $this->info('Thresholds: '.json_encode(array_map(fn (BudgetConsumedPercentage $event) => $event->thresholdPercentage, $budget)));

            // The API is not seen to send this event on a stream, even when the spend climbs to the limit over
            // several turns and the session ends as budget_reached. So its absence is a warning, not a failure.
            if ($budget === []) {
                $this->warn('The stream never reported agent.session.budget_consumed_percentage.');
            }

            $session = $sessions->retrieve($sessionId);
            $this->info("Session status: {$session->status}, Spend control: ".json_encode($session->spendControl));
        } finally {
            $this->delete($client, $sessionId);
        }

        return $failures;
    }

    /**
     * Read a stream until $done says so, and return the outcome and budget events it held, by event name.
     *
     * @param  StreamResponse<AgentSessionStreamedResponse>  $stream
     * @param  Closure(string, object): bool  $done
     * @return array<string, list<Outcome|OutcomeEvaluation|BudgetConsumedPercentage>>
     */
    private function consume(StreamResponse $stream, ?string &$sessionId, Closure $done): array
    {
        $seen = [];
        $counts = [];
        $text = '';

        foreach ($stream as $response) {
            $event = $response->response;
            $counts[$response->event] = ($counts[$response->event] ?? 0) + 1;
            $sessionId ??= $event instanceof Session ? $event->session->id : ($event->sessionId ?? null);

            if ($response->event !== $event->type) {
                $this->warn("Event name {$response->event} does not match the payload type {$event->type}.");
            }

            if ($event instanceof OutputTextDelta) {
                $text .= $event->delta;
            } elseif ($this->option('raw')) {
                $this->line(json_encode($response->toArray(), JSON_PRETTY_PRINT));
            } elseif ($event instanceof Outcome || $event instanceof OutcomeEvaluation || $event instanceof BudgetConsumedPercentage) {
                $this->line("[{$response->event}] ".$this->describe($event));
            } elseif ($event instanceof Session || $event instanceof Turn) {
                $this->line("[{$response->event}]".($event instanceof Turn ? " Turn ID: {$event->turnId}, Error: ".json_encode($event->turn->error) : " Status: {$event->session->status}"));
            }

            if ($event instanceof Outcome || $event instanceof OutcomeEvaluation || $event instanceof BudgetConsumedPercentage) {
                $seen[$response->event][] = $event;
            }

            if ($done($response->event, $event)) {
                break;
            }
        }

        ksort($counts);
        $this->info('Output text: '.Str::limit($text, 300));
        $this->info('Events: '.array_sum($counts).' in total, '.json_encode($counts));

        return $seen;
    }

    private function describe(Outcome|OutcomeEvaluation|BudgetConsumedPercentage $event): string
    {
        if ($event instanceof Outcome) {
            return "Event ID: {$event->eventId}, Session ID: {$event->sessionId}, Outcome ID: {$event->outcomeId}";
        }

        if ($event instanceof BudgetConsumedPercentage) {
            return "Event ID: {$event->eventId}, Session ID: {$event->sessionId}, Threshold: {$event->thresholdPercentage}%, Spend control: ".json_encode($event->spendControl);
        }

        $evaluation = $event->evaluation;

        return "Event ID: {$event->eventId}, Turn ID: {$event->turnId}, Evaluation ID: {$evaluation->id}, Outcome ID: {$evaluation->outcomeId}"
            .", Iteration: {$evaluation->iteration}, Status: {$evaluation->status}"
            .', Verdict: '.var_export($evaluation->verdict, true)
            .', Feedback: '.json_encode($evaluation->feedback)
            .', Error: '.json_encode($evaluation->error)
            .', Usage: '.($evaluation->usage !== null ? "{$evaluation->usage->inputTokens} input, {$evaluation->usage->outputTokens} output, {$evaluation->usage->totalTokens} total tokens" : 'null');
    }

    private function throwOnFailedTurn(string $name, object $event): void
    {
        if ($name === 'agent.session.failed') {
            throw new RuntimeException('The session failed.');
        }

        if ($event instanceof Turn && $event->turn->subagentId === null && in_array($name, ['agent.session.turn.failed', 'agent.session.turn.cancelled'], true)) {
            throw new RuntimeException($event->turn->error['message'] ?? 'The turn did not complete.');
        }
    }

    private function delete(ClientContract $client, ?string $sessionId): void
    {
        if ($sessionId === null) {
            return;
        }

        $this->newLine();
        $this->info('--- Delete session ---');
        $deleted = $client->agents()->sessions()->delete($sessionId);
        $this->info("Deleted session ID: {$deleted->id}, Object: {$deleted->object}, Deleted: ".var_export($deleted->deleted, true));
    }
}
