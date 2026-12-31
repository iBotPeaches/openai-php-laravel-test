<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use OpenAI\Contracts\ClientContract;
use OpenAI\Responses\Responses\CreateResponse;
use OpenAI\Responses\Responses\Input\InputMessageContentInputVideoReference;
use OpenAI\Responses\Responses\Output\OutputVideoMetadataCall;
use OpenAI\Responses\Responses\Output\OutputVideoReadCall;
use OpenAI\Responses\Responses\Output\OutputVideoReadCallOutput;
use OpenAI\Responses\Responses\Output\Video\VideoMedia;
use OpenAI\Responses\Responses\RetrieveResponse;
use OpenAI\Responses\Responses\Tool\VideoReadTool;
use Throwable;

/**
 * @see https://github.com/openai-php/client/pull/932
 * @see https://developers.openai.com/api/docs/guides/tools-video-understanding
 */
class ResponsesVideoReadTest extends Command
{
    protected $signature = 'app:responses-video-read-test
        {--model=gpt-6.3-astra : Model to use}
        {--video= : Path of the video to read (defaults to storage/samples/testsrc.mp4)}
        {--only=* : Only run these parts (server, stream, client)}
        {--max-turns=6 : Most requests the client flow may take}';

    protected $description = 'Test the video_read tool: hosted reads (create, retrieve, input items, stream) and client reads answered with ffmpeg.';

    private const PROMPT = 'Describe what this video shows and what its soundtrack sounds like, in two short sentences.';

    private const VIDEO_ID = 'sample-video';

    private int $failures = 0;

    /** @var list<string> */
    private array $responseIds = [];

    public function handle(ClientContract $client): int
    {
        $video = $this->option('video') ?: storage_path('samples/testsrc.mp4');
        $fileId = null;

        set_error_handler(function (int $severity, string $message, string $file, int $line): bool {
            $this->failures++;
            $this->error("✘ PHP warning: {$message} at {$file}:{$line}");

            return true;
        }, E_WARNING | E_NOTICE | E_DEPRECATED);

        try {
            if ($this->runs('server') || $this->runs('stream')) {
                $this->info('--- Upload video ---');
                $fileId = $client->files()->upload([
                    'purpose' => 'user_data',
                    'file' => fopen($video, 'r'),
                ])->id;
                $this->line('video file: '.$fileId);
            }

            $this->part('server', fn () => $this->server($client, $fileId));
            $this->part('stream', fn () => $this->stream($client, $fileId));
            $this->part('client', fn () => $this->client($client, $video));
        } catch (Throwable $e) {
            $this->fail_($e);
        } finally {
            restore_error_handler();
            $this->info('--- Cleanup ---');
            foreach ($this->responseIds as $id) {
                $this->quietly(fn () => $client->responses()->delete($id));
            }
            $this->quietly(fn () => $fileId && $client->files()->delete($fileId));
        }

        if ($this->failures > 0) {
            $this->error("{$this->failures} check(s) failed.");

            return self::FAILURE;
        }

        $this->info('All checks passed.');

        return self::SUCCESS;
    }

    /**
     * A hosted read: the API reads the uploaded file and answers in one response.
     */
    private function server(ClientContract $client, string $fileId): void
    {
        $this->info('--- Create response (execution: server) ---');
        $response = $client->responses()->create($this->serverParameters($fileId));
        $this->responseIds[] = $response->id;
        $this->line($response->id.': '.$response->outputText);

        $raw = $this->raw("responses/{$response->id}");
        $this->assertResponse($response, $raw, 'server');

        $calls = $this->itemsOf($response->output, OutputVideoReadCall::class);
        $outputs = $this->itemsOf($response->output, OutputVideoReadCallOutput::class);
        $this->check('has a video_read_call', $calls !== []);
        $this->check('has a video_read_call_output', $outputs !== []);
        $this->check('every call has an output with the same call_id', array_map(fn ($c) => $c->callId, $calls) === array_map(fn ($o) => $o->callId, $outputs));

        foreach ($calls as $call) {
            $this->check("{$call->id}: reads the uploaded file", $call->fileId === $fileId);
            $this->check("{$call->id}: status completed", $call->status === 'completed');
            $this->line('  '.json_encode($call->toArray(), JSON_UNESCAPED_SLASHES));
        }

        foreach ($outputs as $output) {
            $this->line('  '.$this->shorten(json_encode($output->toArray(), JSON_UNESCAPED_SLASHES)));
        }

        $this->line('usage: '.json_encode($response->usage?->toArray()));

        $this->info('--- Retrieve response ---');
        $retrieved = $client->responses()->retrieve($response->id);
        $this->check('retrieve returns a RetrieveResponse', $retrieved instanceof RetrieveResponse);
        $this->assertResponse($retrieved, $raw, 'server');

        $this->info('--- List response input items ---');
        $rawItems = $this->raw("responses/{$response->id}/input_items");
        $items = $client->responses()->list($response->id);
        $reference = $items->data[0]->content[0] ?? null;
        $this->check('the first content part is an input video reference', $reference instanceof InputMessageContentInputVideoReference);
        $this->check('reference: execution server', ($reference->execution ?? null) === 'server');
        $this->check('reference: fileId set', ($reference->fileId ?? null) === $fileId);
        $this->check('reference: videoId null', ($reference->videoId ?? null) === null);
        $this->same('input items', $rawItems['data'] ?? null, $items->toArray()['data']);
    }

    /**
     * The same hosted read over a stream.
     */
    private function stream(ClientContract $client, string $fileId): void
    {
        $this->info('--- Create streamed response (execution: server) ---');
        $stream = $client->responses()->createStreamed($this->serverParameters($fileId));

        $events = [];
        $added = [];
        $done = [];
        $completed = null;

        foreach ($stream as $event) {
            $events[$event->event] = ($events[$event->event] ?? 0) + 1;

            match ($event->event) {
                'response.output_item.added' => $added[] = $event->response->item,
                'response.output_item.done' => $done[] = $event->response->item,
                'response.completed' => $completed = $event->response->response,
                default => null,
            };
        }

        foreach ($events as $name => $count) {
            $this->line("  {$count} × {$name}");
        }

        if ($completed !== null) {
            $this->responseIds[] = $completed->id;
        }

        $this->check('the stream completed', $completed instanceof CreateResponse);
        $this->check('a video_read_call was added', $this->itemsOf($added, OutputVideoReadCall::class) !== []);
        $this->check('a video_read_call was done', $this->itemsOf($done, OutputVideoReadCall::class) !== []);
        $this->check('a video_read_call_output was added', $this->itemsOf($added, OutputVideoReadCallOutput::class) !== []);
        $this->check('a video_read_call_output was done', $this->itemsOf($done, OutputVideoReadCallOutput::class) !== []);

        if ($completed instanceof CreateResponse) {
            $this->line($completed->id.': '.$completed->outputText);
            $this->check('completed response echoes the video_read tool', ($completed->tools[0] ?? null) instanceof VideoReadTool);
            $this->same('items done against the completed response', $completed->toArray()['output'], array_map(fn ($item) => $item->toArray(), $done));
        }
    }

    /**
     * A client read: the model asks for metadata, frames and audio by video_id and this command cuts them with ffmpeg.
     */
    private function client(ClientContract $client, string $video): void
    {
        $this->info('--- Create response (execution: client) ---');

        if (Process::run('ffmpeg -version')->failed() || Process::run('ffprobe -version')->failed()) {
            $this->warn('skipped: ffmpeg and ffprobe are needed to answer client reads.');

            return;
        }

        $parameters = [
            'model' => $this->option('model'),
            'tools' => [['type' => 'video_read', 'execution' => 'client']],
        ];

        $input = [['role' => 'user', 'content' => [
            ['type' => 'input_video_reference', 'execution' => 'client', 'video_id' => self::VIDEO_ID],
            ['type' => 'input_text', 'text' => self::PROMPT],
        ]]];

        $previous = null;
        $seen = ['metadata' => 0, 'read' => 0];

        for ($turn = 1; $turn <= (int) $this->option('max-turns'); $turn++) {
            $response = $client->responses()->create($parameters + array_filter([
                'input' => $input,
                'previous_response_id' => $previous,
            ]));
            $this->responseIds[] = $previous = $response->id;
            $this->line("turn {$turn}: {$response->id} [".implode(', ', array_map(fn ($item) => $item->type, $response->output)).']');

            $this->assertResponse($response, $this->raw("responses/{$response->id}"), 'client');

            if ($turn === 1) {
                $this->info('--- List response input items ---');
                $reference = $client->responses()->list($response->id)->data[0]->content[0] ?? null;
                $this->check('the first content part is an input video reference', $reference instanceof InputMessageContentInputVideoReference);
                $this->check('reference: execution client', ($reference->execution ?? null) === 'client');
                $this->check('reference: videoId set', ($reference->videoId ?? null) === self::VIDEO_ID);
                $this->check('reference: fileId null', ($reference->fileId ?? null) === null);
            }

            // Results go back in call order; the stored response already holds the calls themselves.
            $input = [];

            foreach ($response->output as $item) {
                if ($item instanceof OutputVideoMetadataCall) {
                    $seen['metadata']++;
                    $this->check("{$item->id}: execution client", $item->execution === 'client');
                    $this->check("{$item->id}: asks for the video by its video_id", $item->videoId === self::VIDEO_ID && $item->fileId === null);
                    $input[] = [
                        'type' => 'video_metadata_call_output',
                        'call_id' => $item->callId,
                        'execution' => 'client',
                        'output' => $metadata = $this->metadata($video),
                    ];
                    $this->line('  metadata → '.json_encode($metadata));
                }

                if ($item instanceof OutputVideoReadCall) {
                    $seen['read']++;
                    $this->check("{$item->id}: execution client", $item->execution === 'client');
                    $this->check("{$item->id}: asks for the video by its video_id", $item->videoId === self::VIDEO_ID && $item->fileId === null);
                    $this->check("{$item->id}: names its modalities", $item->modalities !== null && $item->modalities !== []);
                    $this->line('  '.json_encode($item->toArray(), JSON_UNESCAPED_SLASHES));
                    $input[] = [
                        'type' => 'video_read_call_output',
                        'call_id' => $item->callId,
                        'execution' => 'client',
                        'status' => 'completed',
                        'output' => $media = $this->media($video, $item),
                    ];
                    $this->line('  read → '.count($media['frames'] ?? []).' frame(s)'.(isset($media['audio']) ? ' and audio' : ''));
                }
            }

            if ($input === []) {
                $this->line('answer: '.$response->outputText);

                break;
            }
        }

        $this->line("calls answered: {$seen['metadata']} metadata, {$seen['read']} read");
        $this->check('the model asked for at least one client read', $seen['read'] > 0);
        $this->check('the model answered once the reads were returned', $input === [] && $response->outputText !== '');

        if ($seen['read'] > 0) {
            $this->info('--- List the input items of the last response ---');
            $rawItems = $this->raw("responses/{$previous}/input_items");
            $items = $client->responses()->list($previous);
            $outputs = $this->itemsOf($items->data, OutputVideoReadCallOutput::class);
            $this->check('the read results sent are listed as video_read_call_output', $outputs !== []);
            $this->check('their output is parsed as media', $outputs !== [] && $outputs[0]->output instanceof VideoMedia);
            $this->same('input items', $rawItems['data'] ?? null, $items->toArray()['data']);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function serverParameters(string $fileId): array
    {
        return [
            'model' => $this->option('model'),
            'tools' => [['type' => 'video_read', 'execution' => 'server']],
            'input' => [['role' => 'user', 'content' => [
                ['type' => 'input_video_reference', 'execution' => 'server', 'file_id' => $fileId],
                ['type' => 'input_text', 'text' => self::PROMPT],
            ]]],
        ];
    }

    /**
     * @param  array<string, mixed>  $raw  the same response as the API sends it
     */
    private function assertResponse(CreateResponse|RetrieveResponse $response, array $raw, string $execution): void
    {
        $tool = $response->tools[0] ?? null;
        $this->check('the video_read tool is echoed', $tool instanceof VideoReadTool);
        $this->check("tool: execution {$execution}", ($tool->execution ?? null) === $execution);
        $this->same('tools', $raw['tools'] ?? null, $response->toArray()['tools']);
        $this->same('output', $raw['output'] ?? null, $response->toArray()['output']);
    }

    /**
     * What the model is told about the video.
     *
     * @return array{duration_seconds: float, width: int, height: int, source_fps: float, has_audio: bool}
     */
    private function metadata(string $video): array
    {
        $probe = json_decode(Process::run(['ffprobe', '-v', 'error', '-show_streams', '-show_format', '-of', 'json', $video])->throw()->output(), true);
        $streams = collect($probe['streams']);
        $picture = $streams->firstWhere('codec_type', 'video');
        [$frames, $per] = array_map('floatval', explode('/', $picture['avg_frame_rate'].'/1'));

        return [
            'duration_seconds' => round((float) $probe['format']['duration'], 3),
            'width' => (int) $picture['width'],
            'height' => (int) $picture['height'],
            'source_fps' => round($frames / ($per ?: 1), 3),
            'has_audio' => $streams->contains('codec_type', 'audio'),
        ];
    }

    /**
     * Cut the frames and the audio clip a video_read_call asks for.
     *
     * @return array{frames?: list<array{timestamp_seconds: float, image_url: string}>, audio?: array{start_seconds: float, audio_url: string}}
     */
    private function media(string $video, OutputVideoReadCall $call): array
    {
        $metadata = $this->metadata($video);
        $start = $call->startSeconds ?? 0.0;
        $end = min($call->endSeconds ?? $metadata['duration_seconds'], $metadata['duration_seconds']);
        $modalities = $call->modalities ?? ['frames'];
        $directory = storage_path('app/video-read-test-'.uniqid());
        File::ensureDirectoryExists($directory);
        $media = [];

        try {
            if (in_array('frames', $modalities, true)) {
                $fps = $call->frames?->fps ?? 1.0;
                // The crop is in source pixels and comes before the resize.
                $filters = array_filter([
                    $call->frames?->crop ? sprintf('crop=%d:%d:%d:%d', $call->frames->crop->width, $call->frames->crop->height, $call->frames->crop->x, $call->frames->crop->y) : null,
                    "fps={$fps}:start_time={$start}:round=up",
                    $call->frames?->size ? sprintf('scale=%d:%d', $call->frames->size->width, $call->frames->size->height) : null,
                ]);

                Process::run(['ffmpeg', '-v', 'error', '-i', $video, '-ss', (string) $start, '-to', (string) $end, '-vf', implode(',', $filters), '-q:v', '5', "{$directory}/%05d.jpg"])->throw();

                foreach (array_values(File::glob("{$directory}/*.jpg")) as $index => $frame) {
                    $media['frames'][] = [
                        'timestamp_seconds' => round($start + $index / $fps, 3),
                        'image_url' => 'data:image/jpeg;base64,'.base64_encode(File::get($frame)),
                    ];
                }
            }

            if (in_array('audio', $modalities, true) && $metadata['has_audio']) {
                Process::run(['ffmpeg', '-v', 'error', '-i', $video, '-ss', (string) $start, '-to', (string) $end, '-vn', '-ac', '1', '-ar', '16000', "{$directory}/audio.wav"])->throw();

                $media['audio'] = [
                    'start_seconds' => $start,
                    'audio_url' => 'data:audio/wav;base64,'.base64_encode(File::get("{$directory}/audio.wav")),
                ];
            }
        } finally {
            File::deleteDirectory($directory);
        }

        return $media;
    }

    /**
     * Check that what the client gives back is what the API sent, naming every field that differs.
     */
    private function same(string $label, mixed $raw, mixed $parsed): void
    {
        $differences = $raw === null ? ['(no raw value to compare)'] : $this->differences($raw, $parsed);

        $this->check("{$label}: toArray() matches the raw JSON", $differences === []);

        foreach (array_slice($differences, 0, 20) as $difference) {
            $this->line('  '.$difference);
        }
    }

    /**
     * @return list<string>
     */
    private function differences(mixed $raw, mixed $parsed, string $path = ''): array
    {
        if (! is_array($raw) || ! is_array($parsed)) {
            // Loose on purpose: the API sends 1 where the client holds 1.0.
            return $raw == $parsed ? [] : ["{$path}: raw ".$this->shorten(json_encode($raw)).' ≠ parsed '.$this->shorten(json_encode($parsed))];
        }

        $differences = [];

        foreach (array_unique([...array_keys($raw), ...array_keys($parsed)]) as $key) {
            $at = $path === '' ? (string) $key : "{$path}.{$key}";

            $differences = [...$differences, ...match (true) {
                ! array_key_exists($key, $parsed) => ["{$at}: dropped (raw ".$this->shorten(json_encode($raw[$key])).')'],
                ! array_key_exists($key, $raw) => ["{$at}: added (parsed ".$this->shorten(json_encode($parsed[$key])).')'],
                default => $this->differences($raw[$key], $parsed[$key], $at),
            }];
        }

        return $differences;
    }

    /**
     * @template T of object
     *
     * @param  array<int, object>  $items
     * @param  class-string<T>  $class
     * @return list<T>
     */
    private function itemsOf(array $items, string $class): array
    {
        return array_values(array_filter($items, fn (object $item): bool => $item instanceof $class));
    }

    /**
     * @return array<string, mixed>
     */
    private function raw(string $path): array
    {
        $json = Http::withToken((string) config('openai.api_key'))
            ->get('https://api.openai.com/v1/'.$path)
            ->json();

        $this->line('raw: '.$this->shorten(json_encode($json['output'] ?? $json['data'] ?? $json, JSON_UNESCAPED_SLASHES), 1500));

        return is_array($json) ? $json : [];
    }

    private function shorten(string|false $value, int $length = 300): string
    {
        // Data urls of frames and audio would flood the terminal.
        $value = preg_replace('/(data:[a-z0-9\/]+;base64,)[A-Za-z0-9+\/=\\\\]{16,}/', '$1…', (string) $value);

        return mb_strlen($value) > $length ? mb_substr($value, 0, $length).'…' : $value;
    }

    private function runs(string $part): bool
    {
        return $this->option('only') === [] || in_array($part, $this->option('only'), true);
    }

    /**
     * Run one part, so a failure in it does not hide the parts after it.
     */
    private function part(string $part, callable $callback): void
    {
        if (! $this->runs($part)) {
            return;
        }

        try {
            $callback();
        } catch (Throwable $e) {
            $this->fail_($e);
        }
    }

    private function fail_(Throwable $e): void
    {
        $this->failures++;
        $this->error('✘ '.$e::class.': '.$e->getMessage());
        $this->line($e->getFile().':'.$e->getLine());
    }

    private function quietly(callable $callback): void
    {
        try {
            $callback();
        } catch (Throwable $e) {
            $this->warn('cleanup: '.$e->getMessage());
        }
    }

    private function check(string $label, bool $passed): void
    {
        if (! $passed) {
            $this->failures++;
        }

        $passed ? $this->info('✔ '.$label) : $this->error('✘ '.$label);
    }
}
