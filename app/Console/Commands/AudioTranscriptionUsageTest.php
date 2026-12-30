<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use OpenAI\Laravel\Facades\OpenAI;
use OpenAI\Responses\Audio\Streaming\Logprobs;
use OpenAI\Responses\Audio\Streaming\TranscriptTextDelta;
use OpenAI\Responses\Audio\Streaming\TranscriptTextDone;
use OpenAI\Responses\Audio\TranscriptionResponse;
use OpenAI\Responses\Audio\TranscriptionResponseUsage;
use OpenAI\Responses\Audio\TranscriptionResponseUsageInputTokenDetails;
use OpenAI\Responses\Audio\TranscriptionStreamResponse;
use OpenAI\Responses\Meta\MetaInformation;
use Throwable;

/**
 * @see https://github.com/openai-php/client/pull/920
 */
class AudioTranscriptionUsageTest extends Command
{
    protected $signature = 'app:audio-transcription-usage-test';

    protected $description = 'Test that transcriptions and transcription streams keep usage (tokens and duration), logprobs, languages and segment_id.';

    /** @var array<string, bool> */
    private array $checks = [];

    public function handle(): int
    {
        if (! class_exists(TranscriptionResponseUsage::class)) {
            $this->error('TranscriptionResponseUsage does not exist - is openai-php/client on the PR #920 branch?');

            return self::FAILURE;
        }

        $scenarios = [
            'transcribe: token usage + logprobs' => $this->tokenUsage(...),
            'transcribe: duration usage' => $this->durationUsage(...),
            'transcribe: diarized' => $this->diarized(...),
            'transcribeStreamed: usage + logprobs on done' => $this->streamed(...),
            'transcribeStreamed: diarized' => $this->streamedDiarized(...),
            'recorded payloads: segment_id, languages, logprob without bytes, usage without type' => $this->recordedPayloads(...),
        ];

        foreach ($scenarios as $title => $scenario) {
            $this->newLine();
            $this->info("== {$title} ==");

            try {
                $scenario();
            } catch (Throwable $e) {
                $this->error(get_class($e).': '.$e->getMessage());
                $this->checks["{$title}: ran without an exception"] = false;
            }
        }

        $this->newLine();
        foreach ($this->checks as $label => $passed) {
            $this->line(($passed ? '<info>PASS</info>' : '<error>FAIL</error>').' '.$label);
        }

        return in_array(false, $this->checks, true) ? self::FAILURE : self::SUCCESS;
    }

    /**
     * gpt-4o-mini-transcribe is billed by tokens: usage.type = tokens, plus logprobs when included.
     */
    private function tokenUsage(): void
    {
        $response = OpenAI::audio()->transcribe([
            'model' => 'gpt-4o-mini-transcribe',
            'file' => $this->audio(),
            'response_format' => 'json',
            'include' => ['logprobs'],
        ]);

        $array = $response->toArray();
        $this->printTranscription($array);

        $usage = $response->usage;
        $prefix = 'tokens';

        $this->checks["{$prefix}: usage is kept"] = $usage instanceof TranscriptionResponseUsage;
        $this->checks["{$prefix}: usage.type is tokens"] = $usage?->type === 'tokens';
        $this->checks["{$prefix}: input/output/total tokens are ints"] = is_int($usage?->inputTokens) && is_int($usage?->outputTokens) && is_int($usage?->totalTokens);
        $this->checks["{$prefix}: total = input + output"] = $usage !== null && $usage->totalTokens === $usage->inputTokens + $usage->outputTokens;
        $this->checks["{$prefix}: input_token_details with audio_tokens"] = $usage?->inputTokenDetails instanceof TranscriptionResponseUsageInputTokenDetails && is_int($usage->inputTokenDetails->audioTokens);
        $this->checks["{$prefix}: no seconds on token usage"] = $usage?->seconds === null && ! array_key_exists('seconds', $array['usage'] ?? []);
        $this->checks["{$prefix}: logprobs are kept"] = $this->validLogprobs($response->logprobs);
        $this->checks["{$prefix}: logprobs join back to the text"] = $this->joinLogprobs($response->logprobs) === $response->text;
        $this->checks["{$prefix}: usage and logprobs in toArray()"] = isset($array['usage'], $array['logprobs']) && $array['usage'] === $usage?->toArray();
        $this->checks["{$prefix}: toArray()/from() round trip"] = TranscriptionResponse::from($array, $response->meta())->toArray() === $array;
    }

    /**
     * whisper-1 is billed by duration: usage.type = duration with only seconds.
     */
    private function durationUsage(): void
    {
        $response = OpenAI::audio()->transcribe([
            'model' => 'whisper-1',
            'file' => $this->audio(),
            'response_format' => 'json',
        ]);

        $array = $response->toArray();
        $this->printTranscription($array);

        $usage = $response->usage;
        $prefix = 'duration';

        $this->checks["{$prefix}: usage is kept"] = $usage instanceof TranscriptionResponseUsage;
        $this->checks["{$prefix}: usage.type is duration"] = $usage?->type === 'duration';
        $this->checks["{$prefix}: seconds is a positive float"] = is_float($usage?->seconds) && $usage->seconds > 0;
        $this->checks["{$prefix}: no token fields"] = $usage !== null && $usage->inputTokens === null && $usage->outputTokens === null && $usage->totalTokens === null && $usage->inputTokenDetails === null;
        $this->checks["{$prefix}: usage toArray() is only type + seconds"] = array_keys($array['usage'] ?? []) === ['type', 'seconds'];
        $this->checks["{$prefix}: logprobs absent when not requested"] = $response->logprobs === null && ! array_key_exists('logprobs', $array);
        $this->checks["{$prefix}: toArray()/from() round trip"] = TranscriptionResponse::from($array, $response->meta())->toArray() === $array;
    }

    /**
     * Diarized transcription: usage must sit next to the speaker segments.
     */
    private function diarized(): void
    {
        $response = OpenAI::audio()->transcribe([
            'model' => 'gpt-4o-transcribe-diarize',
            'file' => $this->audio(),
            'response_format' => 'diarized_json',
            'chunking_strategy' => 'auto',
        ]);

        $array = $response->toArray();
        $this->printTranscription($array);

        $prefix = 'diarized';

        $this->checks["{$prefix}: segments are kept"] = $response->segments !== [];
        $this->checks["{$prefix}: usage is kept"] = $response->usage instanceof TranscriptionResponseUsage && $response->usage->type !== null;
        $this->checks["{$prefix}: toArray()/from() round trip"] = TranscriptionResponse::from($array, $response->meta())->toArray() === $array;
    }

    /**
     * Streamed transcription: the last event carries usage (and logprobs when included).
     */
    private function streamed(): void
    {
        $stream = OpenAI::audio()->transcribeStreamed([
            'model' => 'gpt-4o-mini-transcribe',
            'file' => $this->audio(),
            'response_format' => 'json',
            'include' => ['logprobs'],
        ]);

        [$deltas, $done, $text] = $this->consume($stream);

        $usage = $done?->usage;
        $array = $done?->toArray() ?? [];
        $prefix = 'stream';

        $deltaLogprobs = array_filter($deltas, fn (TranscriptTextDelta $delta): bool => $this->validLogprobs($delta->logprobs));

        $this->checks["{$prefix}: deltas received"] = $deltas !== [];
        $this->checks["{$prefix}: done event received"] = $done instanceof TranscriptTextDone;
        $this->checks["{$prefix}: deltas join to the done text"] = $done !== null && $text === $done->text;
        $this->checks["{$prefix}: logprobs on deltas"] = $deltaLogprobs !== [];
        $this->checks["{$prefix}: logprobs on done"] = $this->validLogprobs($done?->logprobs);
        $this->checks["{$prefix}: usage is kept on done"] = $usage instanceof TranscriptionResponseUsage;
        $this->checks["{$prefix}: usage.type is tokens"] = $usage?->type === 'tokens';
        $this->checks["{$prefix}: total = input + output"] = is_int($usage?->totalTokens) && $usage->totalTokens === $usage->inputTokens + $usage->outputTokens;
        $this->checks["{$prefix}: usage in done toArray()"] = isset($array['usage']) && $array['usage'] === $usage?->toArray();
        $this->checks["{$prefix}: done toArray()/from() round trip"] = $done !== null && TranscriptTextDone::from($array, $done->meta())->toArray() === $array;
    }

    /**
     * Streamed diarized transcription: usage on the done event, and segment_id on any delta sent.
     */
    private function streamedDiarized(): void
    {
        $stream = OpenAI::audio()->transcribeStreamed([
            'model' => 'gpt-4o-transcribe-diarize',
            'file' => $this->audio(),
            'response_format' => 'diarized_json',
            'chunking_strategy' => 'auto',
        ]);

        [$deltas, $done, , $segments] = $this->consume($stream);

        $withSegmentId = array_filter($deltas, fn (TranscriptTextDelta $delta): bool => is_string($delta->segmentId) && $delta->segmentId !== '');
        $prefix = 'stream diarized';

        $this->line(sprintf('%d deltas, %d with segment_id, %d segment events', count($deltas), count($withSegmentId), $segments));

        // The API currently answers a diarized stream with segment events only, so a missing
        // delta is not a failure here. The delta shape is covered by recordedPayloads().
        if ($deltas === []) {
            $this->warn('No transcript.text.delta events were sent - segment_id cannot be checked live.');
        } else {
            $this->checks["{$prefix}: segment_id on every delta"] = count($withSegmentId) === count($deltas);
        }

        $this->checks["{$prefix}: segment events received"] = $segments > 0;
        $this->checks["{$prefix}: usage is kept on done"] = $done?->usage instanceof TranscriptionResponseUsage;
    }

    /**
     * Shapes the live API does not send (or not for this sample), fed through the same classes.
     */
    private function recordedPayloads(): void
    {
        $meta = MetaInformation::from([]);
        $prefix = 'recorded';

        // Diarized delta, as recorded in the client's AudioTranscriptionTranscribeDiarized fixture.
        $delta = TranscriptionStreamResponse::from([
            'type' => 'transcript.text.delta',
            'delta' => 'Hi, I need help',
            'segment_id' => 'seg_002',
            '__meta' => $meta,
        ]);

        $this->checks["{$prefix}: delta keeps segment_id"] = $delta->response instanceof TranscriptTextDelta && $delta->response->segmentId === 'seg_002';
        $this->checks["{$prefix}: segment_id in delta toArray()"] = ($delta->toArray()['data']['segment_id'] ?? null) === 'seg_002';

        $plain = TranscriptTextDelta::from(['delta' => 'Hi'], $meta);
        $this->checks["{$prefix}: no segment_id key when the API sends none"] = $plain->segmentId === null && ! array_key_exists('segment_id', $plain->toArray());

        // A logprob without `bytes` used to throw a TypeError in a stream.
        $done = TranscriptTextDone::from([
            'text' => 'Hi',
            'logprobs' => [['token' => 'Hi', 'logprob' => -0.01]],
            'languages' => [['code' => 'en']],
            'usage' => ['type' => 'duration', 'seconds' => 3.0],
        ], $meta);

        $this->checks["{$prefix}: logprob without bytes gives an empty array"] = ($done->logprobs[0]->bytes ?? null) === [];
        $this->checks["{$prefix}: done keeps languages"] = $done->languages === [['code' => 'en']] && $done->toArray()['languages'] === [['code' => 'en']];
        $this->checks["{$prefix}: done keeps duration usage"] = $done->usage?->seconds === 3.0;

        // OpenRouter and Mistral send usage without a `type`.
        $response = TranscriptionResponse::from([
            'text' => 'Hi',
            'languages' => [['code' => 'en']],
            'usage' => ['input_tokens' => 10, 'output_tokens' => 2, 'total_tokens' => 12],
        ], $meta);

        $this->checks["{$prefix}: usage without type"] = $response->usage?->type === null && $response->usage->totalTokens === 12
            && $response->toArray()['usage'] === ['input_tokens' => 10, 'output_tokens' => 2, 'total_tokens' => 12];
        $this->checks["{$prefix}: transcription keeps languages"] = $response->languages === [['code' => 'en']] && $response->toArray()['languages'] === [['code' => 'en']];

        $this->line('Recorded payloads parsed.');
    }

    /**
     * Print every event and collect the deltas, the done event, the joined delta text and the segment event count.
     *
     * @param  iterable<TranscriptionStreamResponse>  $stream
     * @return array{0: array<int, TranscriptTextDelta>, 1: ?TranscriptTextDone, 2: string, 3: int}
     */
    private function consume(iterable $stream): array
    {
        $deltas = [];
        $done = null;
        $text = '';
        $segments = 0;

        foreach ($stream as $event) {
            $this->line(json_encode($this->compact($event->toArray())));

            if ($event->response instanceof TranscriptTextDelta) {
                $deltas[] = $event->response;
                $text .= $event->response->delta;
            } elseif ($event->response instanceof TranscriptTextDone) {
                $done = $event->response;
            } else {
                $segments++;
            }
        }

        if ($done?->languages !== null) {
            $this->line('languages: '.json_encode($done->languages));
        }

        return [$deltas, $done, $text, $segments];
    }

    /**
     * @param  array<string, mixed>  $array
     */
    private function printTranscription(array $array): void
    {
        $this->line(json_encode($this->compact($array), JSON_PRETTY_PRINT));

        // `languages` is only sent by some models, so it is reported rather than asserted.
        $this->line('languages: '.(isset($array['languages']) ? json_encode($array['languages']) : 'not sent by the API'));
    }

    /**
     * Replace logprobs lists with a count so the output stays readable.
     *
     * @param  array<string, mixed>  $array
     * @return array<string, mixed>
     */
    private function compact(array $array): array
    {
        foreach ($array as $key => $value) {
            if ($key === 'logprobs' && is_array($value)) {
                $array[$key] = sprintf('<%d logprobs>', count($value));
            } elseif (is_array($value)) {
                $array[$key] = $this->compact($value);
            }
        }

        return $array;
    }

    /**
     * @param  array<int, Logprobs>|null  $logprobs
     */
    private function validLogprobs(?array $logprobs): bool
    {
        if ($logprobs === null || $logprobs === []) {
            return false;
        }

        foreach ($logprobs as $logprob) {
            if (! $logprob instanceof Logprobs || ! is_float($logprob->logprob) || ! is_array($logprob->bytes)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<int, Logprobs>|null  $logprobs
     */
    private function joinLogprobs(?array $logprobs): string
    {
        return implode('', array_map(fn (Logprobs $logprob): string => $logprob->token, $logprobs ?? []));
    }

    /**
     * @return resource
     */
    private function audio()
    {
        return fopen(storage_path('samples/speech-quickbrownfox.mp3'), 'r');
    }
}
