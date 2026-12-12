<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use OpenAI\Contracts\ClientContract;
use OpenAI\Responses\Realtime\ClientSecretResponse;

class RealtimeClientSecretTest extends Command
{
    protected $signature = 'app:realtime-client-secret-test
        {--model=gpt-realtime : Realtime model for the voice session}
        {--transcribe-model=gpt-4o-transcribe : Input transcription model for the transcription session}
        {--voice=alloy}
        {--seconds=60 : Lifetime of the voice session secret}';

    protected $description = 'Test GA realtime client secrets: create with defaults, a realtime voice session with expiry, and a transcription session.';

    public function handle(ClientContract $client): int
    {
        $this->info('--- Create with defaults ---');
        $before = time();
        $default = $client->realtime()->createClientSecret();
        $this->printSecret($default);
        $this->check('secret looks ephemeral', str_starts_with($default->value, 'ek_'));
        $this->check('expires in the future', $default->expiresAt > $before);
        $this->check('session type is realtime', ($default->session['type'] ?? null) === 'realtime');

        $this->newLine();
        $this->info('--- Create realtime voice session with expires_after ---');
        $seconds = (int) $this->option('seconds');
        $before = time();
        $voice = $client->realtime()->createClientSecret([
            'expires_after' => ['anchor' => 'created_at', 'seconds' => $seconds],
            'session' => [
                'type' => 'realtime',
                'model' => $this->option('model'),
                'instructions' => 'You are a terse assistant.',
                'audio' => ['output' => ['voice' => $this->option('voice')]],
            ],
        ]);
        $this->printSecret($voice);
        $this->check('secret looks ephemeral', str_starts_with($voice->value, 'ek_'));
        $this->check('expires after ~'.$seconds.'s', abs(($voice->expiresAt - $before) - $seconds) <= 10);
        $this->check('session type is realtime', ($voice->session['type'] ?? null) === 'realtime');
        $this->check('model echoed', str_starts_with($voice->session['model'] ?? '', $this->option('model')));
        $this->check('voice echoed', ($voice->session['audio']['output']['voice'] ?? null) === $this->option('voice'));
        $this->check('instructions echoed', ($voice->session['instructions'] ?? null) === 'You are a terse assistant.');
        $this->check('distinct secret from defaults call', $voice->value !== $default->value);

        $this->newLine();
        $this->info('--- Create transcription session ---');
        $transcription = $client->realtime()->createClientSecret([
            'session' => [
                'type' => 'transcription',
                'audio' => [
                    'input' => [
                        'transcription' => ['model' => $this->option('transcribe-model'), 'language' => 'en'],
                        'turn_detection' => null,
                    ],
                ],
            ],
        ]);
        $this->printSecret($transcription);
        $this->check('secret looks ephemeral', str_starts_with($transcription->value, 'ek_'));
        $this->check('session type is transcription', ($transcription->session['type'] ?? null) === 'transcription');
        $this->check(
            'transcription model echoed',
            ($transcription->session['audio']['input']['transcription']['model'] ?? null) === $this->option('transcribe-model'),
        );
        $this->check(
            'turn detection disabled',
            array_key_exists('turn_detection', $transcription->session['audio']['input'] ?? [])
                && $transcription->session['audio']['input']['turn_detection'] === null,
        );

        return self::SUCCESS;
    }

    private function printSecret(ClientSecretResponse $secret): void
    {
        $this->info('value: '.substr($secret->value, 0, 10).'… / expires_at: '.$secret->expiresAt.' ('.date('c', $secret->expiresAt).')');
        $this->info('session: '.json_encode($secret->session, JSON_UNESCAPED_SLASHES));
        $this->info('request id: '.var_export($secret->meta()->requestId, true));

        // Array access mirrors the properties, and toArray() should rebuild losslessly.
        $this->info('value via array access matches: '.var_export($secret['value'] === $secret->value, true));
        $rebuilt = ClientSecretResponse::from($secret->toArray(), $secret->meta());
        $this->info('toArray round trip: '.($rebuilt->toArray() === $secret->toArray() ? 'ok' : 'MISMATCH'));
    }

    private function check(string $label, bool $passed): void
    {
        $passed ? $this->info('✔ '.$label) : $this->error('✘ '.$label);
    }
}
