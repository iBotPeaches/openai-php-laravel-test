<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use OpenAI\Laravel\Facades\OpenAI;
use OpenAI\Responses\Responses\CreateResponse;
use OpenAI\Responses\Responses\RetrieveResponse;

class ResponsesReasoningSettingsTest extends Command
{
    protected $signature = 'app:responses-reasoning-settings-test {--model=gpt-6.3-astra}';

    protected $description = 'Test that every reasoning setting of a response (context, mode, experimental) is kept when created, retrieved and streamed.';

    private bool $failed = false;

    public function handle(): int
    {
        $cases = [
            'effort only' => [
                'reasoning' => ['effort' => 'low'],
            ],
            // Persistent reasoning is only accepted alongside the hosted clock.
            'persistent' => [
                'reasoning' => ['experimental' => ['persistent' => ['deadline' => '24h']]],
                'tools' => [['type' => 'clock']],
            ],
        ];

        foreach ($cases as $label => $case) {
            $reasoning = $case['reasoning'];
            $request = [
                'model' => $this->option('model'),
                'input' => 'Say hello in one short sentence.',
                ...$case,
            ];

            $this->newLine();
            $this->line("Case: {$label}");

            // What the API really sends, without the client in between.
            $raw = Http::withToken(config('openai.api_key'))
                ->post('https://api.openai.com/v1/responses', $request)
                ->throw()
                ->json();

            $expected = $raw['reasoning'] ?? null;
            $this->line('Raw reasoning: '.json_encode($expected));
            OpenAI::responses()->delete($raw['id']);

            if (! is_array($expected)) {
                $this->failed = true;
                $this->error('  FAIL the API sent no reasoning object.');

                continue;
            }

            if (isset($reasoning['experimental'])) {
                $this->check('raw reasoning.experimental', $expected['experimental'] ?? null, $reasoning['experimental']);
            }

            $created = OpenAI::responses()->create($request);
            $this->checkResponse('created', $created, $expected);

            $retrieved = OpenAI::responses()->retrieve($created->id);
            $this->checkResponse('retrieved', $retrieved, $expected);

            OpenAI::responses()->delete($created->id);

            $events = 0;

            foreach (OpenAI::responses()->createStreamed($request) as $event) {
                if (! in_array($event->event, ['response.created', 'response.in_progress', 'response.completed'], true)) {
                    continue;
                }

                $events++;
                $this->checkResponse("streamed {$event->event}", $event->response->response, $expected);

                if ($event->event === 'response.completed') {
                    OpenAI::responses()->delete($event->response->response->id);
                }
            }

            $this->check('streamed lifecycle events', $events, 3);
        }

        return $this->failed ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @param  array<string, mixed>  $expected
     */
    private function checkResponse(string $label, CreateResponse|RetrieveResponse $response, array $expected): void
    {
        $reasoning = $response->reasoning;

        $this->check("{$label} ->reasoning->effort", $reasoning?->effort, $expected['effort'] ?? null);
        $this->check("{$label} ->reasoning->summary", $reasoning?->summary, $expected['summary'] ?? null);
        $this->check("{$label} ->reasoning->context", $reasoning?->context, $expected['context'] ?? null);
        $this->check("{$label} ->reasoning->mode", $reasoning?->mode, $expected['mode'] ?? null);
        $this->check("{$label} ->reasoning->experimental", $reasoning?->experimental, $expected['experimental'] ?? null);

        // Nothing the API sent may be dropped, and nothing it did not send may be invented.
        $array = $response->toArray()['reasoning'] ?? [];

        foreach (['context', 'mode', 'experimental'] as $key) {
            $this->check(
                "{$label} toArray()[reasoning] has {$key}",
                array_key_exists($key, $array),
                array_key_exists($key, $expected) && $expected[$key] !== null,
            );
        }

        foreach ($expected as $key => $value) {
            if ($value !== null || in_array($key, ['effort', 'generate_summary', 'summary'], true)) {
                $this->check("{$label} toArray()[reasoning][{$key}]", $array[$key] ?? null, $value);
            }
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
