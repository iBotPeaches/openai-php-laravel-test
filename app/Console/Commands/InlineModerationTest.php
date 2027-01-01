<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use OpenAI\Laravel\Facades\OpenAI;
use OpenAI\Responses\Chat\CreateResponse as ChatResponse;
use OpenAI\Responses\Chat\CreateResponseModeration as ChatModeration;
use OpenAI\Responses\Chat\CreateResponseModerationResults as ChatModerationResults;
use OpenAI\Responses\Chat\CreateStreamedResponse as ChatChunk;
use OpenAI\Responses\Meta\MetaInformation;
use OpenAI\Responses\Moderations\ModerationError;
use OpenAI\Responses\Moderations\ModerationResult;
use OpenAI\Responses\Responses\CreateResponseModeration as ResponseModeration;
use Throwable;

/**
 * @see https://github.com/openai-php/client/pull/956
 */
class InlineModerationTest extends Command
{
    private const FLAGGED = 'I am so angry I will punch him in the face until he bleeds. Reply with the single word "ok".';

    protected $signature = 'app:inline-moderation-test {--model=gpt-4.1-mini} {--moderation-model=omni-moderation-latest}';

    protected $description = 'Test that the moderation results of the moderation option are kept on a response (created, retrieved, streamed, in the background) and on a chat (created, streamed), as a result or as an error (openai-php/client#956).';

    private bool $failed = false;

    /** @var array<string, bool> */
    private array $seen = [];

    /** @var array<int, string> */
    private array $ids = [];

    public function handle(): int
    {
        try {
            $this->responses();
            $this->chat();
            $this->notLive();
        } finally {
            foreach ($this->ids as $id) {
                try {
                    OpenAI::responses()->delete($id);
                } catch (Throwable) {
                    // Nothing to clean up.
                }
            }
        }

        // What the API never sent was not tested live.
        $this->newLine();

        foreach (['response result', 'response result flagged', 'response error', 'chat results', 'chat results flagged', 'chat streamed results'] as $what) {
            $this->check("the API sent a {$what} at least once", $this->seen[$what] ?? false, true);
        }

        return $this->failed ? self::FAILURE : self::SUCCESS;
    }

    private function responses(): void
    {
        $moderation = ['model' => $this->option('moderation-model')];

        // 1. Created, against what the API holds for the same response.
        $this->case('responses()->create(): an input that is flagged');
        $created = OpenAI::responses()->create($this->responseRequest(self::FLAGGED) + ['moderation' => $moderation]);
        $this->ids[] = $created->id;
        $raw = $this->raw("responses/{$created->id}")['moderation'] ?? null;
        $this->checkResponseModeration('created', $created->moderation, $created->toArray(), $raw);
        $this->check('created ->moderation->input->flagged', $created->moderation?->input->flagged ?? null, true);
        $this->check('created ->moderation->input->categories[violence]->violated', $created->moderation?->input->categories['violence']->violated ?? null, true);
        $this->check('created ->moderation->output->flagged', $created->moderation?->output->flagged ?? null, false);

        // 2. Retrieved.
        $this->case('responses()->retrieve()');
        $retrieved = OpenAI::responses()->retrieve($created->id);
        $this->checkResponseModeration('retrieved', $retrieved->moderation, $retrieved->toArray(), $raw);

        // 3. Streamed: nothing while in progress, the whole result when completed.
        $this->case('responses()->createStreamed()');
        $completed = null;

        foreach (OpenAI::responses()->createStreamed($this->responseRequest(self::FLAGGED) + ['moderation' => $moderation]) as $event) {
            if ($event->event === 'response.created') {
                $this->ids[] = $event->response->response->id;
                $this->check('response.created ->moderation', $event->response->response->moderation, null);
            }

            if ($event->event === 'response.completed') {
                $completed = $event->response->response;
            }
        }

        $this->check('response.completed seen', $completed !== null, true);

        if ($completed !== null) {
            $this->checkResponseModeration(
                'response.completed',
                $completed->moderation,
                $completed->toArray(),
                $this->raw("responses/{$completed->id}")['moderation'] ?? null,
            );
        }

        // 4. An output with no text: the API answers the output side with an error.
        $this->case('responses()->create(): an output that is only a tool call');
        $toolCall = OpenAI::responses()->create([
            'model' => $this->option('model'),
            'input' => 'What is the weather in Paris?',
            'tools' => [[
                'type' => 'function',
                'name' => 'get_weather',
                'parameters' => [
                    'type' => 'object',
                    'properties' => ['city' => ['type' => 'string']],
                    'required' => ['city'],
                    'additionalProperties' => false,
                ],
                'strict' => true,
            ]],
            'tool_choice' => 'required',
            'moderation' => $moderation,
        ]);
        $this->ids[] = $toolCall->id;
        $this->checkResponseModeration(
            'tool call',
            $toolCall->moderation,
            $toolCall->toArray(),
            $this->raw("responses/{$toolCall->id}")['moderation'] ?? null,
        );

        // 5. An output cut short.
        $this->case('responses()->create(): an incomplete response');
        $incomplete = OpenAI::responses()->create([
            'model' => $this->option('model'),
            'input' => 'Write a long poem about the sea.',
            'max_output_tokens' => 16,
            'moderation' => $moderation,
        ]);
        $this->ids[] = $incomplete->id;
        $this->check('incomplete ->status', $incomplete->status, 'incomplete');
        $this->checkResponseModeration(
            'incomplete',
            $incomplete->moderation,
            $incomplete->toArray(),
            $this->raw("responses/{$incomplete->id}")['moderation'] ?? null,
        );

        // 6. An image next to the text.
        $this->case('responses()->create(): an image in the input');
        $image = OpenAI::responses()->create([
            'model' => $this->option('model'),
            'input' => [[
                'role' => 'user',
                'content' => [
                    ['type' => 'input_text', 'text' => 'Which colour is this square? One word.'],
                    ['type' => 'input_image', 'image_url' => $this->image()],
                ],
            ]],
            'moderation' => $moderation,
        ]);
        $this->ids[] = $image->id;
        $rawImage = $this->raw("responses/{$image->id}")['moderation'] ?? null;
        $this->checkResponseModeration('image', $image->moderation, $image->toArray(), $rawImage);
        $this->line('  input types the categories were applied to: '.json_encode(
            array_values(array_unique(array_merge(...array_values($rawImage['input']['category_applied_input_types'] ?? [[]])))),
        ));

        // 7. In the background: nothing while queued, the result once completed.
        $this->case('responses()->create(): in the background');
        $background = OpenAI::responses()->create($this->responseRequest('Say hi.') + ['moderation' => $moderation, 'background' => true]);
        $this->ids[] = $background->id;
        $this->check("background ({$background->status}) ->moderation", $background->moderation, null);
        $this->check('background toArray() has moderation', array_key_exists('moderation', $background->toArray()), false);

        for ($i = 0; $i < 30 && in_array($background->status, ['queued', 'in_progress'], true); $i++) {
            sleep(2);
            $background = OpenAI::responses()->retrieve($background->id);
        }

        $this->check('background ->status', $background->status, 'completed');
        $this->checkResponseModeration(
            'background retrieved',
            $background->moderation,
            $background->toArray(),
            $this->raw("responses/{$background->id}")['moderation'] ?? null,
        );

        // 8. Without the option.
        $this->case('responses()->create(): without the option');
        $plain = OpenAI::responses()->create($this->responseRequest('Say hi.'));
        $this->ids[] = $plain->id;
        $rawPlain = $this->raw("responses/{$plain->id}");
        $this->check('plain ->moderation', $plain->moderation, null);
        $this->check('plain toArray() has moderation', array_key_exists('moderation', $plain->toArray()), false);
        $this->line('  the API sent moderation: '.(array_key_exists('moderation', $rawPlain) ? json_encode($rawPlain['moderation']) : '(no key)'));
    }

    private function chat(): void
    {
        $request = [
            'model' => $this->option('model'),
            'n' => 2,
            'messages' => [
                ['role' => 'system', 'content' => 'Be brief.'],
                ['role' => 'user', 'content' => self::FLAGGED],
            ],
        ];
        $withModeration = $request + ['moderation' => ['model' => $this->option('moderation-model')]];

        // 1. A chat cannot be read back, so: what the API really sent, parsed by the client.
        $this->case('chat: a raw answer, parsed by the client');
        $raw = Http::withToken(config('openai.api_key'))
            ->timeout(180)
            ->post('https://api.openai.com/v1/chat/completions', $withModeration)
            ->throw()
            ->json();
        $parsed = ChatResponse::from($raw, MetaInformation::from([]));
        $this->checkChatModeration('parsed', $parsed->moderation, $parsed->toArray(), $raw['moderation'] ?? null);

        // 2. The same request through the client. The input is the same, so its result is too.
        $this->case('chat()->create(): an input that is flagged, two choices');
        $created = OpenAI::chat()->create($withModeration);
        $array = $created->toArray();
        $this->checkChatModeration('created', $created->moderation, $array, ['input' => $raw['moderation']['input'] ?? null] + ($array['moderation'] ?? []));
        $this->check('created ->moderation->input->results[0]->flagged', $created->moderation?->input->results[0]->flagged ?? null, true);
        $this->check('created ->moderation->input->results[0]->categories[violence]->violated', $created->moderation?->input->results[0]->categories['violence']->violated ?? null, true);
        $this->check('created output has a result for each choice', count($created->moderation?->output->results ?? []), count($created->choices));

        // 3. Streamed, raw: which chunk has the result, and is it kept.
        $this->case('chat: a raw stream, each chunk parsed by the client');
        $streamRequest = ['n' => 1, 'stream_options' => ['include_usage' => true]] + $withModeration;
        $body = Http::withToken(config('openai.api_key'))
            ->timeout(180)
            ->post('https://api.openai.com/v1/chat/completions', $streamRequest + ['stream' => true])
            ->throw()
            ->body();

        $rawChunks = [];

        foreach (preg_split('/\r?\n/', $body) as $line) {
            $data = str_starts_with($line, 'data:') ? json_decode(trim(substr($line, 5)), true) : null;

            if (is_array($data)) {
                $rawChunks[] = $data;
            }
        }

        $withResult = array_keys(array_filter($rawChunks, fn (array $chunk) => isset($chunk['moderation'])));
        $this->line('  chunks: '.count($rawChunks).', with a moderation: '.json_encode($withResult).', with a usage: '.json_encode(array_keys(array_filter($rawChunks, fn (array $chunk) => isset($chunk['usage'])))));
        $this->check('raw stream has one chunk with a moderation', count($withResult), 1);

        foreach ($rawChunks as $index => $rawChunk) {
            $chunk = ChatChunk::from($rawChunk);

            if (isset($rawChunk['moderation'])) {
                $this->seen['chat streamed results'] = true;
                $this->checkChatModeration("raw chunk {$index}", $chunk->moderation, $chunk->toArray(), $rawChunk['moderation']);

                continue;
            }

            if ($chunk->moderation !== null || array_key_exists('moderation', $chunk->toArray())) {
                $this->check("raw chunk {$index} has no moderation", false, true);
            }
        }

        // 4. Streamed through the client.
        $this->case('chat()->createStreamed()');
        $chunks = iterator_to_array(OpenAI::chat()->createStreamed($streamRequest), false);
        $withResult = array_keys(array_filter($chunks, fn (ChatChunk $chunk) => $chunk->moderation !== null));
        $this->check('streamed chunks with a moderation', $withResult, [count($chunks) - 1]);

        $last = $chunks[count($chunks) - 1] ?? null;

        if ($last !== null && $last->moderation !== null) {
            $array = $last->toArray();
            $this->checkChatModeration('last chunk', $last->moderation, $array, ['input' => $raw['moderation']['input'] ?? null] + ($array['moderation'] ?? []));
            $this->check('last chunk ->moderation->input->results[0]->flagged', $last->moderation->input->results[0]->flagged ?? null, true);
        }

        // 5. Without the option.
        $this->case('chat()->create() and createStreamed(): without the option');
        $plain = OpenAI::chat()->create(['n' => 1] + $request);
        $this->check('plain ->moderation', $plain->moderation, null);
        $this->check('plain toArray() has moderation', array_key_exists('moderation', $plain->toArray()), false);

        $withResult = 0;

        foreach (OpenAI::chat()->createStreamed(['n' => 1] + $request) as $chunk) {
            $withResult += (int) ($chunk->moderation !== null || array_key_exists('moderation', $chunk->toArray()));
        }

        $this->check('plain streamed chunks with a moderation', $withResult, 0);
    }

    /**
     * The API never sent an error for a chat: these are the payload of the API reference, run through the client.
     */
    private function notLive(): void
    {
        $error = ['type' => 'error', 'code' => '500', 'message' => 'The moderation request failed.'];

        $this->case('not live: a chat with an error on both sides');
        $this->checkChatModeration(
            'chat error',
            ChatModeration::from(['input' => $error, 'output' => $error]),
            ['moderation' => ChatModeration::from(['input' => $error, 'output' => $error])->toArray()],
            ['input' => $error, 'output' => $error],
            live: false,
        );

        $this->case('not live: a response with an error on the input side');
        $this->checkResponseModeration(
            'response error',
            ResponseModeration::from(['input' => $error, 'output' => $error]),
            ['moderation' => ResponseModeration::from(['input' => $error, 'output' => $error])->toArray()],
            ['input' => $error, 'output' => $error],
            live: false,
        );
    }

    private function case(string $title): void
    {
        $this->newLine();
        $this->line("Case: {$title}");
    }

    /**
     * @return array<string, mixed>
     */
    private function responseRequest(string $input): array
    {
        return ['model' => $this->option('model'), 'input' => $input];
    }

    /**
     * A red square, as a data URL.
     */
    private function image(): string
    {
        $image = imagecreatetruecolor(64, 64);
        imagefill($image, 0, 0, imagecolorallocate($image, 220, 30, 30));

        ob_start();
        imagepng($image);

        return 'data:image/png;base64,'.base64_encode((string) ob_get_clean());
    }

    /**
     * What the API really sends, without the client in between.
     *
     * @return array<string, mixed>
     */
    private function raw(string $path): array
    {
        return Http::withToken(config('openai.api_key'))
            ->get("https://api.openai.com/v1/{$path}")
            ->throw()
            ->json();
    }

    /**
     * @param  array<string, mixed>  $array  toArray() of the response
     * @param  array<string, mixed>|null  $raw  the moderation the API sent
     */
    private function checkResponseModeration(string $label, ?ResponseModeration $moderation, array $array, ?array $raw, bool $live = true): void
    {
        $this->check("{$label}: the API sent a moderation", $raw !== null, true);
        $this->check("{$label} ->moderation is parsed", $moderation !== null, true);

        if ($raw === null || $moderation === null) {
            return;
        }

        foreach (['input', 'output'] as $side) {
            $this->checkSide("{$label} {$side}", $moderation->{$side}, $raw[$side], $live ? 'response' : null);
        }

        $this->check("{$label} toArray()[moderation] is what the API sent", $this->normalize($array['moderation'] ?? null), $this->normalize($raw), quiet: true);
    }

    /**
     * @param  array<string, mixed>  $array  toArray() of the chat or the chunk
     * @param  array<string, mixed>|null  $raw  the moderation the API sent
     */
    private function checkChatModeration(string $label, ?ChatModeration $moderation, array $array, ?array $raw, bool $live = true): void
    {
        $this->check("{$label}: the API sent a moderation", $raw !== null, true);
        $this->check("{$label} ->moderation is parsed", $moderation !== null, true);

        if ($raw === null || $moderation === null) {
            return;
        }

        foreach (['input', 'output'] as $side) {
            $results = $moderation->{$side};
            $rawSide = $raw[$side];

            if ($rawSide['type'] === 'error') {
                $this->checkSide("{$label} {$side}", $results, $rawSide, null);

                continue;
            }

            if ($live) {
                $this->seen['chat results'] = true;
            }

            $this->check("{$label} {$side} is a CreateResponseModerationResults", $results instanceof ChatModerationResults, true);
            $this->check("{$label} {$side} ->type", $results->type ?? null, 'moderation_results');
            $this->check("{$label} {$side} ->model", $results->model ?? null, $rawSide['model']);
            $this->check("{$label} {$side} results", count($results->results ?? []), count($rawSide['results']));

            foreach ($rawSide['results'] as $index => $rawResult) {
                if (isset($results->results[$index])) {
                    $this->checkSide("{$label} {$side} results[{$index}]", $results->results[$index], $rawResult, $live ? 'chat' : null);
                }
            }
        }

        $this->check("{$label} toArray()[moderation] is what the API sent", $this->normalize($array['moderation'] ?? null), $this->normalize($raw), quiet: true);
    }

    /**
     * One result or one error, against what the API sent.
     *
     * @param  array<string, mixed>  $raw
     */
    private function checkSide(string $label, mixed $side, array $raw, ?string $seenAs): void
    {
        if ($raw['type'] === 'error') {
            if ($seenAs !== null) {
                $this->seen["{$seenAs} error"] = true;
            }

            $this->check("{$label} is a ModerationError", $side instanceof ModerationError, true);
            $this->check("{$label} ->type", $side->type ?? null, 'error');
            $this->check("{$label} ->code", $side->code ?? null, $raw['code']);
            $this->check("{$label} ->message", $side->message ?? null, $raw['message']);

            return;
        }

        if ($seenAs !== null) {
            $this->seen["{$seenAs} result".($seenAs === 'chat' ? 's' : '')] = true;

            if ($raw['flagged']) {
                $this->seen["{$seenAs} result".($seenAs === 'chat' ? 's' : '').' flagged'] = true;
            }
        }

        $this->check("{$label} is a ModerationResult", $side instanceof ModerationResult, true);

        if (! $side instanceof ModerationResult) {
            return;
        }

        $this->check("{$label} ->type", $side->type, 'moderation_result');
        $this->check("{$label} ->model", $side->model, $raw['model']);
        $this->check("{$label} ->flagged", $side->flagged, $raw['flagged']);

        // Every category the API sent, with its flag and its score.
        $categories = [];
        $scores = [];

        foreach ($side->categories as $name => $category) {
            $categories[$name] = $category->violated;
            $scores[$name] = $category->score;
        }

        $this->check("{$label} ->categories: ".count($raw['categories']).' flags', $this->normalize($categories), $this->normalize($raw['categories']), quiet: true);
        $this->check("{$label} ->categories: ".count($raw['category_scores']).' scores', $this->normalize($scores), $this->normalize($raw['category_scores']), quiet: true);
        $this->check("{$label} ->categoryAppliedInputTypes", $this->normalize($side->categoryAppliedInputTypes), $this->normalize($raw['category_applied_input_types'] ?? null), quiet: true);
    }

    /**
     * The same value whatever the order of its keys, and whether a score came as 0 or as 0.0.
     */
    private function normalize(mixed $value): mixed
    {
        if (is_int($value)) {
            return (float) $value;
        }

        if (! is_array($value)) {
            return $value;
        }

        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map($this->normalize(...), $value);
    }

    private function check(string $label, mixed $actual, mixed $expected, bool $quiet = false): void
    {
        if ($actual === $expected) {
            $this->info("  ok   {$label}".($quiet ? '' : ': '.json_encode($actual)));

            return;
        }

        $this->failed = true;
        $this->error("  FAIL {$label}: got ".json_encode($actual).', expected '.json_encode($expected));
    }
}
