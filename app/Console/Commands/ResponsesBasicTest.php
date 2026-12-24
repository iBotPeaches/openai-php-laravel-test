<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use OpenAI\Laravel\Facades\OpenAI;
use OpenAI\Responses\Responses\Output\OutputClockCall;
use OpenAI\Responses\Responses\Output\OutputClockCallOutput;
use OpenAI\Responses\Responses\Tool\ClockTool;

class ResponsesBasicTest extends Command
{
    protected $signature = 'app:responses-basic-test {--model=gpt-6.3-astra}';

    protected $description = 'Test a basic response that uses the hosted clock tool, both plain and streamed.';

    public function handle(): int
    {
        $parameters = [
            'model' => $this->option('model'),
            'tools' => [
                ['type' => 'clock'],
            ],
            // The hosted clock is only accepted alongside persistent reasoning.
            'reasoning' => [
                'experimental' => [
                    'persistent' => ['deadline' => '24h'],
                ],
            ],
            'input' => 'Hello! What is the current date and time?',
        ];

        $response = OpenAI::responses()->create($parameters);

        $clockTools = array_filter($response->tools, fn ($tool) => $tool instanceof ClockTool);
        $this->line('Clock tools echoed back: '.count($clockTools));

        $sawCall = false;
        $sawOutput = false;

        foreach ($response->output as $item) {
            $this->line(sprintf('[%s] %s', $item->type, $item::class));

            if ($item instanceof OutputClockCall) {
                $sawCall = true;
                $this->line("  call_id: {$item->callId}");
            }

            if ($item instanceof OutputClockCallOutput) {
                $sawOutput = true;
                $this->line("  call_id: {$item->callId}");
                $this->line("  output: {$item->output}");
            }
        }

        $this->line($response->outputText ?? '');

        $this->newLine();
        $this->line('Streamed:');

        $stream = OpenAI::responses()->createStreamed($parameters);

        foreach ($stream as $event) {
            if (! in_array($event->event, ['response.output_item.added', 'response.output_item.done'], true)) {
                continue;
            }

            $item = $event->response->item;
            $this->line(sprintf('%s [%s] %s', $event->event, $item->type, $item::class));

            if ($item instanceof OutputClockCallOutput) {
                $this->line("  output: {$item->output}");
            }
        }

        if (! $clockTools || ! $sawCall || ! $sawOutput) {
            $this->error('The model did not use the clock tool.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
