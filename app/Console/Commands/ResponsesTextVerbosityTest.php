<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use OpenAI\Laravel\Facades\OpenAI;
use OpenAI\Responses\Responses\CreateResponse;
use OpenAI\Responses\Responses\RetrieveResponse;

class ResponsesTextVerbosityTest extends Command
{
    protected $signature = 'app:responses-text-verbosity-test {--model=gpt-6.3-astra}';

    protected $description = 'Test that the text verbosity of a response is read from text.verbosity when created, retrieved and streamed.';

    private bool $failed = false;

    public function handle(): int
    {
        $parameters = [
            'model' => $this->option('model'),
            'input' => 'Say hello in one short sentence.',
        ];

        // What the API really sends, without the client in between.
        $raw = Http::withToken(config('openai.api_key'))
            ->post('https://api.openai.com/v1/responses', [...$parameters, 'text' => ['verbosity' => 'low']])
            ->throw()
            ->json();

        $this->line('Raw text: '.json_encode($raw['text'] ?? null));
        $this->line('Raw top level verbosity key: '.(array_key_exists('verbosity', $raw) ? json_encode($raw['verbosity']) : 'absent'));
        $this->check('raw text.verbosity', $raw['text']['verbosity'] ?? null, 'low');
        OpenAI::responses()->delete($raw['id']);

        foreach (['low', 'high', null] as $verbosity) {
            $expected = $verbosity ?? 'medium';
            $label = $verbosity ?? 'default';
            $request = $verbosity === null ? $parameters : [...$parameters, 'text' => ['verbosity' => $verbosity]];

            $this->newLine();
            $this->line("Verbosity: {$label}");

            $created = OpenAI::responses()->create($request);
            $this->checkResponse("created ({$label})", $created, $expected);

            $retrieved = OpenAI::responses()->retrieve($created->id);
            $this->checkResponse("retrieved ({$label})", $retrieved, $expected);

            OpenAI::responses()->delete($created->id);

            $events = 0;

            foreach (OpenAI::responses()->createStreamed($request) as $event) {
                if (! in_array($event->event, ['response.created', 'response.in_progress', 'response.completed'], true)) {
                    continue;
                }

                $events++;
                $this->checkResponse("streamed {$event->event} ({$label})", $event->response->response, $expected);

                if ($event->event === 'response.completed') {
                    OpenAI::responses()->delete($event->response->response->id);
                }
            }

            $this->check("streamed lifecycle events ({$label})", $events, 3);
        }

        return $this->failed ? self::FAILURE : self::SUCCESS;
    }

    private function checkResponse(string $label, CreateResponse|RetrieveResponse $response, string $expected): void
    {
        $array = $response->toArray();

        $this->check("{$label} ->verbosity", $response->verbosity, $expected);
        $this->check("{$label} ->text->verbosity", $response->text?->verbosity, $expected);
        $this->check("{$label} toArray()[text][verbosity]", $array['text']['verbosity'] ?? null, $expected);
        $this->check("{$label} toArray()[verbosity]", $array['verbosity'] ?? null, $expected);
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
