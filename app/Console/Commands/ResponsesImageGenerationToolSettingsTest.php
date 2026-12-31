<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use OpenAI\Laravel\Facades\OpenAI;
use OpenAI\Responses\Responses\Tool\ImageGenerationTool;

class ResponsesImageGenerationToolSettingsTest extends Command
{
    /** The settings the tool gained, as the API names them and as the client does. */
    private const SETTINGS = [
        'n' => 'n',
        'action' => 'action',
        'input_fidelity' => 'inputFidelity',
        'complexity' => 'complexity',
        'frame_count' => 'frameCount',
        'frame_duration_ms' => 'frameDurationMs',
        'svg' => 'svg',
    ];

    protected $signature = 'app:responses-image-generation-tool-settings-test {--model=gpt-4.1-mini} {--svg-model=gpt-5.1}';

    protected $description = 'Test that the image generation tool of a response keeps n, action, input_fidelity, complexity, frame_count, frame_duration_ms and svg when created, retrieved and streamed.';

    private bool $failed = false;

    /** @var array<string, bool> */
    private array $seen = [];

    /** @var array<int, string> */
    private array $ids = [];

    public function handle(): int
    {
        // No image is generated: the tool is only attached, and the API echoes its settings on the response.
        $cases = [
            'defaults' => [],
            'complexity' => ['complexity' => 'low'],
            'animated gif: frame_count and frame_duration_ms' => ['output_format' => 'gif', 'frame_count' => 9, 'frame_duration_ms' => 200],
            'svg, model left to the API' => ['output_format' => 'svg'],
            'svg with a model and reasoning' => ['output_format' => 'svg', 'svg' => ['model' => $this->option('svg-model'), 'reasoning' => ['effort' => 'low']]],
            'action edit' => ['action' => 'edit'],
            'input_fidelity high (gpt-image-1)' => ['model' => 'gpt-image-1', 'input_fidelity' => 'high'],
            'the older settings' => ['model' => 'gpt-image-2', 'quality' => 'xhigh', 'size' => '1536x1024', 'background' => 'opaque', 'moderation' => 'low', 'output_format' => 'webp', 'output_compression' => 80],
        ];

        foreach ($cases as $title => $settings) {
            $this->case("{$title}: raw create, client retrieve");
            $raw = $this->rawCreate($this->request($settings));

            if ($raw === null) {
                continue;
            }

            $this->sent($settings, $raw['tools']);
            $this->checkTools('retrieved', OpenAI::responses()->retrieve($raw['id'])->tools, $raw['tools']);

            $this->case("{$title}: client create");
            $created = OpenAI::responses()->create($this->request($settings));
            $this->ids[] = $created->id;
            $this->checkTools('created', $created->tools, $this->raw("responses/{$created->id}")['tools']);
        }

        // Streamed: the tool is on the response of the created and completed events. Partial images need a stream.
        $this->case('client stream, with partial_images');
        $streamed = [];

        foreach (OpenAI::responses()->createStreamed($this->request(['partial_images' => 2, 'complexity' => 'medium'])) as $event) {
            if (in_array($event->event, ['response.created', 'response.completed'], true)) {
                $streamed[$event->event] = $event->response->response;
            }
        }

        $this->check('streamed response.created and response.completed seen', array_keys($streamed), ['response.created', 'response.completed']);

        if (isset($streamed['response.completed'])) {
            $this->ids[] = $streamed['response.completed']->id;
            $rawTools = $this->raw("responses/{$streamed['response.completed']->id}")['tools'];

            foreach ($streamed as $name => $response) {
                $this->checkTools($name, $response->tools, $rawTools);
            }
        }

        // What the API never sent was not tested live.
        $this->newLine();

        foreach (array_keys(self::SETTINGS) as $key) {
            if ($this->seen[$key] ?? false) {
                $this->info("  ok   the API sent {$key} at least once");
            } else {
                $this->warn("  note the API never sent {$key}: checked with a sample payload only");
            }
        }

        // So those go through the client as the payload of the API reference would.
        $this->case('not live: every setting in one payload');
        $sample = [
            'type' => 'image_generation',
            'background' => 'auto',
            'model' => 'gpt-image-1',
            'moderation' => 'auto',
            'n' => 1,
            'output_compression' => 100,
            'output_format' => 'png',
            'quality' => 'auto',
            'size' => 'auto',
            'action' => 'edit',
            'input_fidelity' => 'high',
            'complexity' => 'low',
            'frame_count' => 9,
            'frame_duration_ms' => 200,
            'svg' => ['model' => 'gpt-5.1', 'reasoning' => ['effort' => 'low']],
        ];
        $this->checkTool('sample', ImageGenerationTool::from($sample), $sample);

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
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    private function request(array $settings): array
    {
        return [
            'model' => $this->option('model'),
            'input' => 'Reply with the single word "hi". Call no tool.',
            'tools' => [['type' => 'image_generation'] + $settings],
        ];
    }

    /**
     * Which of the settings asked for the API echoes, and which it takes but keeps to itself.
     *
     * @param  array<string, mixed>  $settings
     * @param  array<int, array<string, mixed>>  $rawTools
     */
    private function sent(array $settings, array $rawTools): void
    {
        $this->line('  raw tool: '.json_encode($rawTools[0] ?? null));

        foreach (array_keys($settings) as $key) {
            if (! array_key_exists($key, $rawTools[0] ?? [])) {
                $this->warn("  note the API took {$key} but does not echo it");
            }
        }
    }

    /**
     * @param  array<string, mixed>  $request
     * @return array<string, mixed>|null
     */
    private function rawCreate(array $request): ?array
    {
        $response = Http::withToken(config('openai.api_key'))
            ->timeout(180)
            ->post('https://api.openai.com/v1/responses', $request);

        if ($response->failed()) {
            $this->warn("  note the API refused this request ({$response->status()}): ".$response->json('error.message'));

            return null;
        }

        $this->ids[] = $response->json('id');

        return $response->json();
    }

    /**
     * What the API really sends, without the client in between.
     *
     * @return array<string, mixed>
     */
    private function raw(string $path): array
    {
        return Http::withToken(config('openai.api_key'))
            ->timeout(120)
            ->get("https://api.openai.com/v1/{$path}")
            ->throw()
            ->json();
    }

    /**
     * @param  array<int, object>  $tools
     * @param  array<int, array<string, mixed>>  $rawTools
     */
    private function checkTools(string $label, array $tools, array $rawTools): void
    {
        $this->check("{$label}: one tool sent, one parsed", [count($rawTools), count($tools)], [1, 1]);

        if (! (($tools[0] ?? null) instanceof ImageGenerationTool)) {
            $this->check("{$label}: tool is an ImageGenerationTool", false, true);

            return;
        }

        $this->checkTool($label, $tools[0], $rawTools[0]);
    }

    /**
     * @param  array<string, mixed>  $raw
     */
    private function checkTool(string $label, ImageGenerationTool $tool, array $raw): void
    {
        $array = $tool->toArray();

        // Nothing the API sent may be dropped or changed.
        $kept = [];

        foreach ($raw as $key => $value) {
            if (! array_key_exists($key, $array) || $array[$key] !== $value) {
                $this->check("{$label} toArray()[{$key}]", $array[$key] ?? '(missing)', $value);

                continue;
            }

            $kept[] = $key;
        }

        $this->info("  ok   {$label} toArray() keeps: ".implode(', ', $kept));

        // The new settings: a property with the value sent, and no key when the API sent none.
        foreach (self::SETTINGS as $key => $property) {
            if (! array_key_exists($key, $raw)) {
                $this->check("{$label} ->{$property} and toArray() has {$key}", [$tool->{$property}, array_key_exists($key, $array)], [null, false]);

                continue;
            }

            $this->seen[$key] = true;
            $this->check("{$label} ->{$property}", $tool->{$property}, $raw[$key]);
        }

        // What the client adds on its own (it did before this change too).
        $added = array_diff(array_keys($array), array_keys($raw));

        if ($added !== []) {
            $this->line("  info {$label} toArray() adds keys the API did not send: ".implode(', ', $added));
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
