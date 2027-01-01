<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use OpenAI\Laravel\Facades\OpenAI;
use OpenAI\Responses\Images\CreateResponse;
use OpenAI\Responses\Images\EditResponse;
use OpenAI\Responses\Images\ImageResponseSvgUsage;
use OpenAI\Responses\Meta\MetaInformation;
use OpenAI\Responses\Responses\Output\OutputImageGenerationToolCall;

class ImageSvgUsageTest extends Command
{
    private const FIELDS = [
        'model' => 'model',
        'input_tokens' => 'inputTokens',
        'output_tokens' => 'outputTokens',
        'total_tokens' => 'totalTokens',
        'reasoning_tokens' => 'reasoningTokens',
    ];

    private const SAMPLE = [
        'model' => 'svg-author',
        'input_tokens' => 20,
        'output_tokens' => 30,
        'total_tokens' => 50,
        'reasoning_tokens' => 10,
    ];

    protected $signature = 'app:image-svg-usage-test
        {--models=gpt-image-2.6-sunburst,gpt-image-2.6-flare,gpt-image-2.5-sunburst,gpt-image-2.5-flare,chatgpt-image-latest,gpt-image-2,gpt-image-1.5 : Image models to try for SVG output, in order}
        {--response-model=gpt-4.1-mini}
        {--svg-model= : Passed as svg.model when given}';

    protected $description = 'Test that svg_usage is kept on the image generation response, the image edit response and the image_generation_call item of a response (openai-php/client#952).';

    private bool $failed = false;

    /** @var array<string, bool> */
    private array $live = ['images/generations' => false, 'images/edits' => false, 'image_generation_call' => false];

    public function handle(): int
    {
        $svg = ['output_format' => 'svg'];

        if ($this->option('svg-model')) {
            $svg['svg'] = ['model' => $this->option('svg-model')];
        }

        // 1. Image generation.
        $model = null;

        foreach (explode(',', $this->option('models')) as $candidate) {
            $this->case("images/generations, svg, {$candidate}: raw");
            $raw = $this->rawPost('images/generations', ['model' => $candidate, 'prompt' => 'A plain red circle on a white background.', 'size' => '1024x1024', 'quality' => 'low', 'n' => 1] + $svg);

            if ($raw === null) {
                continue;
            }

            $model = $candidate;
            $this->line('  raw: '.$this->short($raw));
            $this->checkImages('raw through CreateResponse::from', CreateResponse::from($raw, MetaInformation::from([])), $raw, 'images/generations');

            $this->case("images/generations, svg, {$candidate}: client");
            $created = OpenAI::images()->create(['model' => $candidate, 'prompt' => 'A plain red circle on a white background.', 'size' => '1024x1024', 'quality' => 'low', 'n' => 1] + $svg);
            $this->checkLive('created', $created->svgUsage, array_key_exists('svg_usage', $raw), $created->toArray());

            break;
        }

        // 2. Image edit.
        if ($model !== null) {
            $this->case("images/edits, svg, {$model}: raw");
            $response = Http::withToken(config('openai.api_key'))->timeout(300)
                ->attach('image', file_get_contents(storage_path('samples/logo_small.png')), 'logo_small.png')
                ->post('https://api.openai.com/v1/images/edits', ['model' => $model, 'prompt' => 'Turn everything blue (that was black)', 'quality' => 'low', 'output_format' => 'svg'] + (isset($svg['svg']) ? ['svg[model]' => $svg['svg']['model']] : []));

            if ($response->failed()) {
                $this->warn("  note the API refused this request ({$response->status()}): ".$response->json('error.message'));
            } else {
                $raw = $response->json();
                $this->line('  raw: '.$this->short($raw));
                $this->checkImages('raw through EditResponse::from', EditResponse::from($raw, MetaInformation::from([])), $raw, 'images/edits');

                $this->case("images/edits, svg, {$model}: client");
                $edited = OpenAI::images()->edit(['model' => $model, 'image' => fopen(storage_path('samples/logo_small.png'), 'r'), 'prompt' => 'Turn everything blue (that was black)', 'quality' => 'low'] + $svg);
                $this->checkLive('edited', $edited->svgUsage, array_key_exists('svg_usage', $raw), $edited->toArray());
            }
        }

        // 3. The image_generation_call item of a response: created, retrieved and streamed.
        $tool = ['type' => 'image_generation', 'quality' => 'low', 'size' => '1024x1024'] + $svg + ($model !== null ? ['model' => $model] : []);
        $request = [
            'model' => $this->option('response-model'),
            'input' => 'Generate an image of a plain red circle on a white background.',
            'tools' => [$tool],
            'tool_choice' => ['type' => 'image_generation'],
        ];

        $this->case('responses, image_generation tool with svg: raw create, client retrieve');
        $raw = $this->rawPost('responses', $request);

        if ($raw !== null) {
            $rawItem = collect($raw['output'])->firstWhere('type', 'image_generation_call');
            $this->line('  raw item: '.$this->short($rawItem));
            $retrieved = collect(OpenAI::responses()->retrieve($raw['id'])->output)->first(fn ($item) => $item instanceof OutputImageGenerationToolCall);
            $this->checkItem('retrieved', $retrieved, $rawItem);
            OpenAI::responses()->delete($raw['id']);

            $this->case('responses, image_generation tool with svg: client create');
            $created = OpenAI::responses()->create($request);
            $rawItem = collect($this->rawGet("responses/{$created->id}")['output'])->firstWhere('type', 'image_generation_call');
            $this->checkItem('created', collect($created->output)->first(fn ($item) => $item instanceof OutputImageGenerationToolCall), $rawItem);
            OpenAI::responses()->delete($created->id);

            $this->case('responses, image_generation tool with svg: client stream');
            $done = null;
            $completed = null;

            foreach (OpenAI::responses()->createStreamed($request) as $event) {
                if ($event->event === 'response.output_item.done' && $event->response->item instanceof OutputImageGenerationToolCall) {
                    $done = $event->response->item;
                }

                if ($event->event === 'response.completed') {
                    $completed = $event->response->response;
                }
            }

            if ($completed === null) {
                $this->check('streamed response.completed seen', false, true);
            } else {
                $rawItem = collect($this->rawGet("responses/{$completed->id}")['output'])->firstWhere('type', 'image_generation_call');
                $this->line('  raw item: '.$this->short($rawItem));
                $this->checkItem('streamed output_item.done', $done, $rawItem);
                $this->checkItem('streamed response.completed', collect($completed->output)->first(fn ($item) => $item instanceof OutputImageGenerationToolCall), $rawItem);
                OpenAI::responses()->delete($completed->id);
            }
        }

        // 4. Without SVG nothing changes: no property, no key.
        $this->case('images/generations, png, gpt-image-2: client');
        $png = OpenAI::images()->create(['model' => 'gpt-image-2', 'prompt' => 'A plain red circle on a white background.', 'size' => '1024x1024', 'quality' => 'low']);
        $this->check('png ->svgUsage and toArray() has svg_usage', [$png->svgUsage, array_key_exists('svg_usage', $png->toArray())], [null, false]);

        // 5. What the API never sent goes through the client as the sample of the PR would.
        $this->case('not live: sample payloads');
        $images = ['created' => 1664136088, 'data' => [['b64_json' => 'PHN2Zy8+']], 'output_format' => 'svg'];
        $item = ['id' => 'ig_123', 'result' => 'PHN2Zy8+', 'status' => 'completed', 'type' => 'image_generation_call', 'output_format' => 'svg'];

        foreach ([null, self::SAMPLE] as $usage) {
            $with = $usage === null ? [] : ['svg_usage' => $usage];
            $label = $usage === null ? 'sample without svg_usage' : 'sample with svg_usage';

            $this->checkImages("{$label}, CreateResponse", CreateResponse::from($images + $with, MetaInformation::from([])), $images + $with);
            $this->checkImages("{$label}, EditResponse", EditResponse::from($images + $with, MetaInformation::from([])), $images + $with);
            $this->checkItem("{$label}, OutputImageGenerationToolCall", OutputImageGenerationToolCall::from($item + $with), $item + $with, false);
        }

        $nulled = CreateResponse::from($images + ['svg_usage' => null], MetaInformation::from([]));
        $this->check('sample with svg_usage null: ->svgUsage and toArray() has svg_usage', [$nulled->svgUsage, array_key_exists('svg_usage', $nulled->toArray())], [null, false]);

        $this->check('array access: $response[\'svg_usage\']', CreateResponse::from($images + ['svg_usage' => self::SAMPLE], MetaInformation::from([]))['svg_usage'], self::SAMPLE);

        $fake = OpenAI::fake([CreateResponse::fake(['svg_usage' => self::SAMPLE])]);
        $this->check('CreateResponse::fake() with svg_usage', $fake->images()->create([])->svgUsage?->toArray(), self::SAMPLE);

        $this->newLine();

        foreach ($this->live as $place => $seen) {
            $seen
                ? $this->info("  ok   the API sent svg_usage on {$place}")
                : $this->warn("  note the API never sent svg_usage on {$place}: checked with a sample payload only");
        }

        return $this->failed ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @param  array<string, mixed>  $raw
     */
    private function checkImages(string $label, CreateResponse|EditResponse $response, array $raw, ?string $place = null): void
    {
        $this->checkUsage($label, $response->svgUsage, $raw, $response->toArray(), $place);

        $array = $response->toArray();
        // A key the API sent as null is left out by the client, as before this change.
        $lost = array_keys(array_diff_key(array_filter($raw, fn ($value) => $value !== null), $array));
        $this->check("{$label}: keys of the API missing in toArray()", $lost, []);
    }

    /**
     * @param  array<string, mixed>|null  $raw
     */
    private function checkItem(string $label, mixed $item, ?array $raw, bool $live = true): void
    {
        if (! $item instanceof OutputImageGenerationToolCall || $raw === null) {
            $this->check("{$label}: an image_generation_call item, raw and parsed", [$raw !== null, $item instanceof OutputImageGenerationToolCall], [true, true]);

            return;
        }

        $this->check("{$label}: status", $item->status, $raw['status']);
        $this->checkUsage($label, $item->svgUsage, $raw, $item->toArray(), $live ? 'image_generation_call' : null);
    }

    /**
     * @param  array<string, mixed>  $raw
     * @param  array<string, mixed>  $array
     */
    private function checkUsage(string $label, ?ImageResponseSvgUsage $usage, array $raw, array $array, ?string $place): void
    {
        if (! isset($raw['svg_usage'])) {
            $this->check("{$label}: no svg_usage sent, ->svgUsage and toArray() has svg_usage", [$usage, array_key_exists('svg_usage', $array)], [null, false]);

            return;
        }

        if ($place !== null) {
            $this->live[$place] = true;
        }

        $unknown = array_keys(array_diff_key($raw['svg_usage'], self::FIELDS));

        if ($unknown !== []) {
            $this->warn("  note svg_usage has fields the client does not know: ".implode(', ', $unknown));
        }

        if ($usage === null) {
            $this->check("{$label}: ->svgUsage", null, $raw['svg_usage']);

            return;
        }

        foreach (self::FIELDS as $key => $property) {
            $this->check("{$label}: ->svgUsage->{$property}", $usage->{$property}, $raw['svg_usage'][$key] ?? '(missing)');
        }

        // The API sorts the keys by name, the client does not: the order is not compared.
        $sent = array_intersect_key($raw['svg_usage'], self::FIELDS);
        $kept = $array['svg_usage'] ?? [];
        ksort($sent);
        ksort($kept);
        $this->check("{$label}: toArray()['svg_usage']", $kept, $sent);
    }

    /**
     * A live call of the client, which has no raw payload to compare with.
     *
     * @param  array<string, mixed>  $array
     */
    private function checkLive(string $label, ?ImageResponseSvgUsage $usage, bool $expected, array $array): void
    {
        $this->line("  {$label}: ".$this->short($array));
        $this->check("{$label}: ->svgUsage set and toArray() has svg_usage", [$usage !== null, array_key_exists('svg_usage', $array)], [$expected, $expected]);

        if ($usage !== null) {
            $this->check("{$label}: toArray()['svg_usage'] is the object", $array['svg_usage'], $usage->toArray());
            $this->check("{$label}: total is input plus output", $usage->totalTokens, $usage->inputTokens + $usage->outputTokens);
        }
    }

    /**
     * @param  array<string, mixed>  $request
     * @return array<string, mixed>|null
     */
    private function rawPost(string $path, array $request): ?array
    {
        $response = Http::withToken(config('openai.api_key'))->timeout(300)->post("https://api.openai.com/v1/{$path}", $request);

        if ($response->failed()) {
            $this->warn("  note the API refused this request ({$response->status()}): ".$response->json('error.message'));

            return null;
        }

        return $response->json();
    }

    /**
     * @return array<string, mixed>
     */
    private function rawGet(string $path): array
    {
        return Http::withToken(config('openai.api_key'))->timeout(120)->get("https://api.openai.com/v1/{$path}")->throw()->json();
    }

    private function short(mixed $value): string
    {
        array_walk_recursive($value, function (&$leaf, $key) {
            if (in_array($key, ['b64_json', 'result'], true) && is_string($leaf)) {
                $leaf = substr($leaf, 0, 24).'…('.strlen($leaf).' bytes)';
            }
        });

        return json_encode($value);
    }

    private function case(string $title): void
    {
        $this->newLine();
        $this->line("Case: {$title}");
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
