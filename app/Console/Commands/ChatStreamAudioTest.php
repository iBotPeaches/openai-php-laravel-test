<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use OpenAI\Laravel\Facades\OpenAI;
use OpenAI\Responses\Chat\CreateStreamedResponseAudio;

/**
 * @see https://github.com/openai-php/client/pull/910
 */
class ChatStreamAudioTest extends Command
{
    protected $signature = 'app:chat-stream-audio-test';

    protected $description = 'Test streamed chat with audio output: delta.audio (id, data, transcript, expires_at) is kept on each chunk.';

    public function handle(): int
    {
        if (! class_exists(CreateStreamedResponseAudio::class)) {
            $this->error('CreateStreamedResponseAudio does not exist - is openai-php/client on the PR #910 branch?');

            return self::FAILURE;
        }

        // Streaming audio output only supports pcm16.
        $stream = OpenAI::chat()->createStreamed([
            'model' => 'gpt-audio-mini',
            'modalities' => ['text', 'audio'],
            'audio' => ['format' => 'pcm16', 'voice' => 'nova'],
            'messages' => [
                ['role' => 'user', 'content' => 'What is the capital of France? Answer in one short sentence.'],
            ],
        ]);

        $chunks = 0;
        $audioChunks = 0;
        $roundTripFailures = 0;
        $id = null;
        $expiresAt = null;
        $transcript = '';
        $pcm = '';
        $seen = ['id' => 0, 'data' => 0, 'transcript' => 0, 'expires_at' => 0];

        foreach ($stream as $response) {
            $chunks++;

            foreach ($response->choices as $choice) {
                $audio = $choice->delta->audio;

                if (! $audio instanceof CreateStreamedResponseAudio) {
                    continue;
                }

                $audioChunks++;

                $array = $audio->toArray();
                foreach (array_keys($array) as $key) {
                    $seen[$key]++;
                }

                // toArray() must survive a from() round trip and be exposed on the delta.
                if (CreateStreamedResponseAudio::from($array)->toArray() !== $array
                    || ($choice->delta->toArray()['audio'] ?? null) !== $array) {
                    $roundTripFailures++;
                }

                // Print the chunk shape without flooding the terminal with base64.
                $printable = $array;
                if (isset($printable['data'])) {
                    $printable['data'] = sprintf('<%d base64 chars>', strlen($printable['data']));
                }
                $this->line(json_encode($printable));

                $id ??= $audio->id;
                $expiresAt ??= $audio->expiresAt;
                $transcript .= $audio->transcript ?? '';

                if ($audio->data !== null) {
                    $pcm .= base64_decode($audio->data, true) ?: '';
                }
            }
        }

        $this->newLine();
        $this->table(['Field', 'Chunks carrying it'], collect($seen)->map(fn (int $count, string $key) => [$key, $count])->values()->all());

        $this->info("Chunks: {$chunks} total, {$audioChunks} with delta.audio");
        $this->info('Audio id: '.($id ?? 'null'));
        $this->info('Expires at: '.($expiresAt === null ? 'null' : $expiresAt.' ('.date('c', $expiresAt).')'));
        $this->info('Transcript: '.$transcript);

        if ($pcm !== '') {
            $path = storage_path('app/chat-stream-audio-test.wav');
            file_put_contents($path, $this->wav($pcm));
            $this->info(sprintf('Audio: %d bytes of pcm16 (%.2fs) written to %s', strlen($pcm), strlen($pcm) / 48000, $path));
        }

        $checks = [
            'delta.audio present on at least one chunk' => $audioChunks > 0,
            'audio id received' => is_string($id) && $id !== '',
            'audio data received and base64 decodable' => $pcm !== '',
            'transcript received' => trim($transcript) !== '',
            'expires_at received as int' => is_int($expiresAt),
            'toArray()/from() round trip on every chunk' => $roundTripFailures === 0,
        ];

        $this->newLine();
        foreach ($checks as $label => $passed) {
            $this->line(($passed ? '<info>PASS</info>' : '<error>FAIL</error>').' '.$label);
        }

        return in_array(false, $checks, true) ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Wrap raw pcm16 (24kHz, mono, little-endian) in a WAV header so it is playable.
     */
    private function wav(string $pcm): string
    {
        $sampleRate = 24000;
        $channels = 1;
        $bits = 16;
        $byteRate = $sampleRate * $channels * $bits / 8;

        return 'RIFF'.pack('V', 36 + strlen($pcm)).'WAVE'
            .'fmt '.pack('VvvVVvv', 16, 1, $channels, $sampleRate, $byteRate, $channels * $bits / 8, $bits)
            .'data'.pack('V', strlen($pcm)).$pcm;
    }
}
