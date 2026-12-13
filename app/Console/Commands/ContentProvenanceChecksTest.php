<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use OpenAI\Contracts\ClientContract;
use OpenAI\Exceptions\ErrorException;
use OpenAI\Responses\ContentProvenanceChecks\CreateResponse;
use OpenAI\Responses\ContentProvenanceChecks\CreateResponseC2paResult;
use OpenAI\Responses\ContentProvenanceChecks\CreateResponseSynthIdResult;
use Throwable;

class ContentProvenanceChecksTest extends Command
{
    protected $signature = 'app:content-provenance-checks-test
        {--file=* : Extra file(s) to check (image, audio or PDF)}
        {--image-model=gpt-image-2 : Model used to generate the image that should be detected}
        {--skip-generate : Do not generate an image, only check local files}';

    protected $description = 'Test the Content Provenance Checks API against a local image, local audio, a freshly generated image and an unsupported file.';

    private bool $failed = false;

    public function handle(ClientContract $client): int
    {
        $generated = null;

        try {
            $this->info('--- Local image (not made by OpenAI) ---');
            $response = $this->checkFile($client, storage_path('samples/logo_small.png'));
            $this->check('has a c2pa result', $this->result($response, 'c2pa') !== null);
            $this->check('nothing detected', $this->outcomes($response) === ['not_detected']);

            $this->newLine();
            $this->info('--- Local audio ---');
            $this->checkFile($client, storage_path('samples/speech-quickbrownfox.mp3'));

            if (! $this->option('skip-generate')) {
                $this->newLine();
                $this->info("--- Generated image ({$this->option('image-model')}) ---");
                $generated = $this->generateImage($client);
                $response = $this->checkFile($client, $generated);
                $c2pa = $this->result($response, 'c2pa');
                $this->check('has a c2pa result', $c2pa !== null);
                $this->check('something detected', in_array('detected', $this->outcomes($response), true));
                $this->check('c2pa detected', $c2pa?->outcome === 'detected');
                $this->check('c2pa validation state is trusted or valid', in_array($c2pa?->validationState, ['trusted', 'valid'], true));
                $this->check('c2pa issuer present', is_string($c2pa?->issuer) && $c2pa->issuer !== '');
            }

            foreach ($this->option('file') as $path) {
                $this->newLine();
                $this->info("--- {$path} ---");
                $this->checkFile($client, $path);
            }

            $this->newLine();
            $this->info('--- Unsupported file should fail ---');
            try {
                $response = $client->contentProvenanceChecks()->create([
                    'file' => fopen(storage_path('samples/test.txt'), 'r'),
                ]);
                $this->check('text file rejected', false);
                $this->line(json_encode($response->toArray(), JSON_PRETTY_PRINT));
            } catch (ErrorException $e) {
                $this->check('text file rejected', true);
                $this->info("error ({$e->getStatusCode()}): ".$e->getMessage());
            }
        } catch (Throwable $e) {
            $this->error(get_class($e).': '.$e->getMessage());

            return self::FAILURE;
        } finally {
            if ($generated !== null) {
                @unlink($generated);
            }
        }

        return $this->failed ? self::FAILURE : self::SUCCESS;
    }

    private function checkFile(ClientContract $client, string $path): CreateResponse
    {
        $before = time();
        $response = $client->contentProvenanceChecks()->create([
            'file' => fopen($path, 'r'),
        ]);

        $this->info('file: '.basename($path).' / '.number_format(filesize($path)).' bytes');
        $this->info('request id: '.var_export($response->meta()->requestId, true));
        $this->line(json_encode($response->toArray(), JSON_PRETTY_PRINT));

        $this->check('object is content_provenance_check', $response->object === 'content_provenance_check');
        $this->check('created recently', abs($response->createdAt - $before) <= 300);
        $this->check('has results', $response->results !== []);

        foreach ($response->results as $i => $result) {
            $expected = match ($result->type) {
                'c2pa' => CreateResponseC2paResult::class,
                'synthid' => CreateResponseSynthIdResult::class,
            };
            $this->check("result {$i} ({$result->type}) has the right class", $result instanceof $expected);
            $this->check("result {$i} outcome is known", in_array($result->outcome, ['detected', 'not_detected'], true));
            $this->check("result {$i} array access works", $response['results'][$i]['outcome'] === $result->outcome);

            if ($result instanceof CreateResponseC2paResult) {
                $this->check("result {$i} validation state is known", in_array($result->validationState, ['trusted', 'valid', 'invalid', 'not_present'], true));
            }

            if ($result->outcome === 'not_detected' && $result instanceof CreateResponseSynthIdResult) {
                $this->check("result {$i} has no model when not detected", $result->model === null);
            }
        }

        $types = array_map(fn ($result): string => $result->type, $response->results);
        $this->check('one result per signal', count(array_unique($types)) === count($types));

        $rebuilt = CreateResponse::from($response->toArray(), $response->meta());
        $this->check('toArray round trip', $rebuilt->toArray() === $response->toArray());

        return $response;
    }

    /**
     * Generates an image and writes it to a temporary .png, since the media type of the upload comes from the extension.
     */
    private function generateImage(ClientContract $client): string
    {
        $image = $client->images()->create([
            'model' => $this->option('image-model'),
            'prompt' => 'A small red paper boat on a calm lake, flat illustration.',
            'size' => '1024x1024',
            'quality' => 'low',
            'n' => 1,
        ]);

        $path = tempnam(sys_get_temp_dir(), 'provenance-test-').'.png';
        file_put_contents($path, base64_decode($image->data[0]->b64_json));
        $this->info("generated {$path}: ".number_format(filesize($path)).' bytes');

        return $path;
    }

    private function result(CreateResponse $response, string $type): CreateResponseC2paResult|CreateResponseSynthIdResult|null
    {
        foreach ($response->results as $result) {
            if ($result->type === $type) {
                return $result;
            }
        }

        return null;
    }

    /**
     * @return array<int, string>
     */
    private function outcomes(CreateResponse $response): array
    {
        return array_values(array_unique(array_map(fn ($result): string => $result->outcome, $response->results)));
    }

    private function check(string $label, bool $passed): void
    {
        if (! $passed) {
            $this->failed = true;
        }

        $passed ? $this->info('✔ '.$label) : $this->error('✘ '.$label);
    }
}
