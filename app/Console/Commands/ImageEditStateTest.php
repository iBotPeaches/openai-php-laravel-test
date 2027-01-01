<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use OpenAI\Laravel\Facades\OpenAI;
use OpenAI\Responses\Images\CreateResponse;
use OpenAI\Responses\Images\CreateStreamedResponse;
use OpenAI\Responses\Images\EditResponse;
use OpenAI\Responses\Images\EditStreamedResponse;
use OpenAI\Responses\Images\ImageResponseUsage;
use OpenAI\Responses\Meta\MetaInformation;

/**
 * @see https://github.com/openai-php/client/pull/957
 */
class ImageEditStateTest extends Command
{
    private const PROMPT = 'A plain red circle on a white background.';

    private const EDIT_PROMPT = 'Turn everything blue (that was black)';

    protected $signature = 'app:image-edit-state-test {--model=gpt-image-2}';

    protected $description = 'Test that encrypted_edit_state and generation_id of each image, and output_tokens_details of the usage, are kept when an image is created, edited and streamed (openai-php/client#957).';

    private bool $failed = false;

    /** @var array<string, bool> */
    private array $seen = [];

    public function handle(): int
    {
        $generation = ['model' => $this->option('model'), 'prompt' => self::PROMPT, 'size' => '1024x1024', 'quality' => 'low'];
        $edit = ['model' => $this->option('model'), 'prompt' => self::EDIT_PROMPT, 'size' => '1024x1024', 'quality' => 'low'];

        // An image cannot be read back, so each call is made twice:
        // what the API really sent, parsed by the client, and then the same request through the client.

        // 1. Created.
        $this->case('images/generations: a raw answer, parsed by the client');
        $raw = $this->http()->post('https://api.openai.com/v1/images/generations', $generation)->throw()->json();
        $this->line('  raw: '.$this->short($raw));
        $this->checkAgainstRaw('parsed', CreateResponse::from($raw, MetaInformation::from([])), $raw, 'images/generations');

        $this->case('images()->create()');
        $created = OpenAI::images()->create($generation);
        $this->checkLive('created', $created->data, $created->usage, $created->toArray(), $raw);

        // With two images the API sends a generation id for each, and no edit state.
        $this->case('images/generations, two images: a raw answer, parsed by the client');
        $rawTwo = $this->http()->post('https://api.openai.com/v1/images/generations', $generation + ['n' => 2])->throw()->json();
        $this->line('  raw: '.$this->short($rawTwo));
        $this->checkAgainstRaw('parsed', CreateResponse::from($rawTwo, MetaInformation::from([])), $rawTwo, 'images/generations');

        $this->case('images()->create(): two images');
        $createdTwo = OpenAI::images()->create($generation + ['n' => 2]);
        $this->checkLive('created', $createdTwo->data, $createdTwo->usage, $createdTwo->toArray(), $rawTwo);
        $this->check('created images', count($createdTwo->data), 2);
        $this->check('created images have each their own generation id', count(array_unique(array_map(fn ($image) => $image->generationId, $createdTwo->data))), 2);

        // 2. Edited.
        $this->case('images/edits: a raw answer, parsed by the client');
        $rawEdit = $this->http()
            ->attach('image', file_get_contents($this->sample()), 'logo_small.png')
            ->post('https://api.openai.com/v1/images/edits', $edit)
            ->throw()
            ->json();
        $this->line('  raw: '.$this->short($rawEdit));
        $this->checkAgainstRaw('parsed', EditResponse::from($rawEdit, MetaInformation::from([])), $rawEdit, 'images/edits');

        $this->case('images()->edit()');
        $edited = OpenAI::images()->edit($edit + ['image' => fopen($this->sample(), 'r')]);
        $this->checkLive('edited', $edited->data, $edited->usage, $edited->toArray(), $rawEdit);

        // 3. Streamed: the usage is in the last event. The image there has no edit state and no generation id.
        $this->case('images/generations streamed: raw events, parsed by the client');
        $body = $this->http()->post('https://api.openai.com/v1/images/generations', $generation + ['stream' => true, 'partial_images' => 1])->throw()->body();
        $rawCompleted = $this->checkRawStream($body, 'image_generation.completed', CreateStreamedResponse::from(...));

        $this->case('images()->createStreamed()');
        $this->checkStream(OpenAI::images()->createStreamed($generation + ['partial_images' => 1]), 'image_generation.completed', $rawCompleted);

        $this->case('images/edits streamed: raw events, parsed by the client');
        $body = $this->http()
            ->attach('image', file_get_contents($this->sample()), 'logo_small.png')
            ->post('https://api.openai.com/v1/images/edits', $edit + ['stream' => 'true', 'partial_images' => '1'])
            ->throw()
            ->body();
        $rawCompleted = $this->checkRawStream($body, 'image_edit.completed', EditStreamedResponse::from(...));

        $this->case('images()->editStreamed()');
        $this->checkStream(OpenAI::images()->editStreamed($edit + ['image' => fopen($this->sample(), 'r'), 'partial_images' => 1]), 'image_edit.completed', $rawCompleted);

        // 4. Not live: an answer without the three values still parses, and does not invent them.
        $plain = [
            'created' => 1713833628,
            'data' => [['b64_json' => 'aGVsbG8=']],
            'usage' => ['total_tokens' => 100, 'input_tokens' => 50, 'output_tokens' => 50, 'input_tokens_details' => ['text_tokens' => 10, 'image_tokens' => 40]],
        ];

        foreach ([CreateResponse::class, EditResponse::class] as $class) {
            $this->case('not live: '.class_basename($class).' without the three values');
            $response = $class::from($plain, MetaInformation::from([]));
            $this->check('->data[0]->encryptedEditState', $response->data[0]->encryptedEditState, null);
            $this->check('->data[0]->generationId', $response->data[0]->generationId, null);
            $this->check('->usage->outputTokensDetails', $response->usage->outputTokensDetails, null);
            $this->check('toArray()[data]', $response->toArray()['data'], $plain['data']);
            $this->check('toArray()[usage]', $response->toArray()['usage'], $plain['usage']);
        }

        // What the API never sent was not tested live.
        $this->newLine();

        foreach (['images/generations', 'images/edits'] as $endpoint) {
            foreach (['encrypted_edit_state', 'generation_id', 'output_tokens_details'] as $field) {
                $this->check("the API sent {$field} for {$endpoint}", $this->seen["{$endpoint} {$field}"] ?? false, true);
            }
        }

        foreach (['image_generation.completed', 'image_edit.completed'] as $event) {
            $this->check("the API sent output_tokens_details in {$event}", $this->seen["{$event} output_tokens_details"] ?? false, true);
        }

        return $this->failed ? self::FAILURE : self::SUCCESS;
    }

    private function case(string $title): void
    {
        $this->newLine();
        $this->line("Case: {$title}");
    }

    private function http(): PendingRequest
    {
        return Http::withToken(config('openai.api_key'))->timeout(300);
    }

    private function sample(): string
    {
        return storage_path('samples/logo_small.png');
    }

    /**
     * Everything the API sent for the images and the usage, against what the client parsed from it.
     *
     * @param  array<string, mixed>  $raw
     */
    private function checkAgainstRaw(string $label, CreateResponse|EditResponse $response, array $raw, string $endpoint): void
    {
        $array = $response->toArray();

        foreach ($raw['data'] as $index => $rawImage) {
            $image = $response->data[$index];

            foreach (['encrypted_edit_state' => 'encryptedEditState', 'generation_id' => 'generationId'] as $key => $property) {
                if (isset($rawImage[$key])) {
                    $this->seen["{$endpoint} {$key}"] = true;
                }

                $this->check("{$label} ->data[{$index}]->{$property}", $image->{$property}, $rawImage[$key] ?? null, quiet: true);
            }

            // Nothing the API sent may be dropped, and nothing it did not send may be invented.
            $this->check("{$label} toArray()[data][{$index}] is what the API sent", $this->sorted($array['data'][$index]), $this->sorted($rawImage), quiet: true);
        }

        $rawDetails = $raw['usage']['output_tokens_details'] ?? null;

        if ($rawDetails !== null) {
            $this->seen["{$endpoint} output_tokens_details"] = true;
        }

        $this->check("{$label} ->usage->outputTokensDetails->textTokens", $response->usage?->outputTokensDetails?->textTokens, $rawDetails['text_tokens'] ?? null);
        $this->check("{$label} ->usage->outputTokensDetails->imageTokens", $response->usage?->outputTokensDetails?->imageTokens, $rawDetails['image_tokens'] ?? null);
        $this->check("{$label} toArray()[usage] is what the API sent", $this->sorted($array['usage'] ?? null), $this->sorted($raw['usage'] ?? null));
    }

    /**
     * A call through the client: the values are there when the API sends them for the same request.
     *
     * @param  array<int, object>  $images
     * @param  array<string, mixed>  $array  toArray() of the response
     * @param  array<string, mixed>  $raw  the raw answer to the same request
     */
    private function checkLive(string $label, array $images, ?ImageResponseUsage $usage, array $array, array $raw): void
    {
        $sent = fn (string $key): bool => isset($raw['data'][0][$key]);

        foreach ($images as $index => $image) {
            $this->check("{$label} ->data[{$index}]->encryptedEditState is a string", is_string($image->encryptedEditState) && $image->encryptedEditState !== '', $sent('encrypted_edit_state'));
            $this->check("{$label} ->data[{$index}]->generationId is a string", is_string($image->generationId) && $image->generationId !== '', $sent('generation_id'));
            $this->check("{$label} toArray()[data][{$index}][encrypted_edit_state]", $array['data'][$index]['encrypted_edit_state'] ?? null, $image->encryptedEditState, quiet: true);
            $this->check("{$label} toArray()[data][{$index}][generation_id]", $array['data'][$index]['generation_id'] ?? null, $image->generationId);
            $this->check("{$label} toArray()[data][{$index}] has the keys the API sent", $this->keys($array['data'][$index]), $this->keys($raw['data'][0]));
        }

        $this->checkUsage($label, $usage, $array['usage'] ?? null, $raw['usage'] ?? null);
    }

    /**
     * @param  array<string, mixed>|null  $array  toArray() of the usage
     * @param  array<string, mixed>|null  $raw  the usage of the raw answer to the same request
     */
    private function checkUsage(string $label, ?ImageResponseUsage $usage, ?array $array, ?array $raw): void
    {
        $details = $usage?->outputTokensDetails;

        $this->check("{$label} ->usage->outputTokensDetails is parsed", $details !== null, isset($raw['output_tokens_details']));

        if ($details === null) {
            return;
        }

        $this->check("{$label} output text tokens + image tokens", $details->textTokens + $details->imageTokens, $usage->outputTokens);
        $this->check("{$label} toArray()[usage][output_tokens_details]", $array['output_tokens_details'] ?? null, ['text_tokens' => $details->textTokens, 'image_tokens' => $details->imageTokens]);
        $this->check("{$label} toArray()[usage] has the keys the API sent", $this->keys($array ?? []), $this->keys($raw ?? []));
    }

    /**
     * The events of a raw stream, each parsed by the client.
     *
     * @param  callable(array<string, mixed>): (CreateStreamedResponse|EditStreamedResponse)  $from
     * @return array<string, mixed>|null the completed event the API sent
     */
    private function checkRawStream(string $body, string $completedEvent, callable $from): ?array
    {
        $completed = null;

        foreach (preg_split('/\r?\n/', $body) as $line) {
            $data = str_starts_with($line, 'data:') ? json_decode(trim(substr($line, 5)), true) : null;

            if (! is_array($data)) {
                continue;
            }

            $this->line('  raw: '.$this->short($data));
            $event = $from($data + ['__meta' => MetaInformation::from([])]);

            if ($data['type'] !== $completedEvent) {
                continue;
            }

            $completed = $data;
            $array = $event->toArray()['data'];
            $rawDetails = $data['usage']['output_tokens_details'] ?? null;

            if ($rawDetails !== null) {
                $this->seen["{$completedEvent} output_tokens_details"] = true;
            }

            $this->check("{$completedEvent} ->usage->outputTokensDetails->textTokens", $event->response->usage?->outputTokensDetails?->textTokens, $rawDetails['text_tokens'] ?? null);
            $this->check("{$completedEvent} ->usage->outputTokensDetails->imageTokens", $event->response->usage?->outputTokensDetails?->imageTokens, $rawDetails['image_tokens'] ?? null);
            $this->check("{$completedEvent} toArray()[data][usage] is what the API sent", $this->sorted($array['usage'] ?? null), $this->sorted($data['usage'] ?? null));

            $dropped = array_values(array_diff(array_keys($data), array_keys($array)));

            if ($dropped !== []) {
                $this->warn("  note {$completedEvent} toArray() has no ".implode(', ', $dropped).' (not part of this pull request)');
            }
        }

        $this->check("raw {$completedEvent} seen", $completed !== null, true);

        return $completed;
    }

    /**
     * @param  iterable<CreateStreamedResponse|EditStreamedResponse>  $stream
     * @param  array<string, mixed>|null  $rawCompleted  the completed event of the raw stream of the same request
     */
    private function checkStream(iterable $stream, string $completedEvent, ?array $rawCompleted): void
    {
        $events = [];
        $completed = null;

        foreach ($stream as $event) {
            $events[] = $event->event;

            if ($event->event === $completedEvent) {
                $completed = $event;
            }
        }

        $this->line('  events: '.implode(', ', $events));
        $this->check("{$completedEvent} is the last event", end($events), $completedEvent);

        if ($completed !== null) {
            $this->checkUsage($completedEvent, $completed->response->usage, $completed->toArray()['data']['usage'] ?? null, $rawCompleted['usage'] ?? null);
        }
    }

    /**
     * @param  array<string, mixed>  $value
     * @return array<int, string>
     */
    private function keys(array $value): array
    {
        $keys = array_keys($value);
        sort($keys);

        return $keys;
    }

    private function sorted(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map($this->sorted(...), $value);
    }

    /**
     * Long strings (images and edit states) cut down to their start and their length.
     */
    private function short(mixed $value): string
    {
        $cut = function (mixed $value) use (&$cut): mixed {
            if (is_string($value) && strlen($value) > 60) {
                return substr($value, 0, 16).'...('.strlen($value).' chars)';
            }

            return is_array($value) ? array_map($cut, $value) : $value;
        };

        return json_encode($cut($value));
    }

    private function check(string $label, mixed $actual, mixed $expected, bool $quiet = false): void
    {
        if ($actual === $expected) {
            $this->info("  ok   {$label}".($quiet ? '' : ': '.$this->short($actual)));

            return;
        }

        $this->failed = true;
        $this->error("  FAIL {$label}: got ".$this->short($actual).', expected '.$this->short($expected));
    }
}
