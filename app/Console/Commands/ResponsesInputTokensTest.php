<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use OpenAI\Contracts\ClientContract;
use OpenAI\Responses\Responses\InputTokenCountResponse;

class ResponsesInputTokensTest extends Command
{
    protected $signature = 'app:responses-input-tokens-test {--model=gpt-5.4-nano}';

    protected $description = 'Test the Responses API input token count endpoint against string, message and tool input, and compare it with a real response.';

    public function handle(ClientContract $client): int
    {
        $this->info('--- String input ---');
        $simple = $client->responses()->inputTokens()->count([
            'model' => $this->option('model'),
            'input' => 'Tell me a joke.',
        ]);
        $this->printCount($simple);

        $this->newLine();
        $this->info('--- Instructions + message input + tools ---');
        $parameters = [
            'model' => $this->option('model'),
            'instructions' => 'Extremely precise brief answers intended for someone with OSHA training.',
            'input' => [
                ['role' => 'user', 'content' => 'What is the purpose of a culvert?'],
                ['role' => 'assistant', 'content' => 'A culvert lets water flow under a road, railway or trail.'],
                ['role' => 'user', 'content' => 'What is the weather in Paris right now?'],
            ],
            'tools' => [
                [
                    'type' => 'function',
                    'name' => 'get_weather',
                    'description' => 'Get the current weather for a city.',
                    'parameters' => [
                        'type' => 'object',
                        'properties' => [
                            'city' => ['type' => 'string'],
                        ],
                        'required' => ['city'],
                        'additionalProperties' => false,
                    ],
                    'strict' => true,
                ],
            ],
        ];
        $complex = $client->responses()->inputTokens()->count($parameters);
        $this->printCount($complex);

        if ($complex->inputTokens <= $simple->inputTokens) {
            $this->error('Expected the larger request to count more input tokens.');
        }

        // The count should match the usage of a real response with the same parameters.
        $this->newLine();
        $this->info('--- Compare with responses()->create() ---');
        $response = $client->responses()->create([...$parameters, 'store' => false]);
        $actual = $response->usage?->inputTokens;
        $this->info('counted: '.$complex->inputTokens.' / actual: '.var_export($actual, true));

        if ($actual !== $complex->inputTokens) {
            $this->warn('Counted input tokens differ from the usage of the real response.');
        }

        return self::SUCCESS;
    }

    private function printCount(InputTokenCountResponse $response): void
    {
        $this->info('object: '.$response->object);
        $this->info('input_tokens: '.$response->inputTokens);

        // Array access mirrors the properties.
        $this->info('input_tokens via array access: '.var_export($response['input_tokens'], true));

        // Rebuilding from toArray() should be lossless.
        $rebuilt = InputTokenCountResponse::from($response->toArray(), $response->meta());
        $this->info('toArray round trip: '.($rebuilt->toArray() === $response->toArray() ? 'ok' : 'MISMATCH'));

        $this->info('request id: '.var_export($response->meta()->requestId, true));
    }
}
