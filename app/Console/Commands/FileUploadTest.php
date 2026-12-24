<?php

namespace App\Console\Commands;

use App\Http\Controllers\FileUploadController;
use Illuminate\Console\Command;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;

class FileUploadTest extends Command
{
    protected $signature = 'app:file-upload-test
        {--endpoint=* : Only run these endpoints (files, audio, image, upload-part, skill)}
        {--way=* : Only run these ways of passing the file}
        {--skip-image : Skip the image edit, the only call here that costs more than a fraction of a cent}';

    protected $description = 'Post browser-style uploads to the /upload form and hand them to the client in every way (the upload itself, path, string, stream, PSR-7, storage, File::from), checking the file name sent and whether the API takes it.';

    /** A name sent on the wire that is the nameless temporary file PHP stored the upload in. */
    private const TMP = '<tmp>';

    /** A name sent on the wire that Laravel generated when storing the upload. */
    private const HASH = '<hash>';

    private int $failures = 0;

    /** @var list<array<int, string>> */
    private array $rows = [];

    /** @var list<string> */
    private array $temporaryFiles = [];

    public function handle(Kernel $kernel): int
    {
        try {
            foreach ($this->cases() as $case) {
                if ($this->skipped($case)) {
                    continue;
                }

                $this->attempt($kernel, ...$case);
            }
        } finally {
            array_map(fn (string $path) => @unlink($path), $this->temporaryFiles);
        }

        $this->newLine();
        $this->table(['Endpoint', 'Way', 'File name sent', 'API'], $this->rows);

        if ($this->failures > 0) {
            $this->error("{$this->failures} check(s) failed.");

            return self::FAILURE;
        }

        $this->info('All checks passed.');

        return self::SUCCESS;
    }

    /**
     * Each case: endpoint, way, the files the "browser" sends, the file name expected on the wire
     * (null for none, false when the client refuses the value before sending) and whether the API should accept it.
     *
     * @return list<array{string, string, array<string, string>, string|false|null, bool}>
     */
    private function cases(): array
    {
        $jsonl = ['sample.jsonl' => storage_path('samples/sample.jsonl')];
        $audio = ['speech-quickbrownfox.mp3' => storage_path('samples/speech-quickbrownfox.mp3')];
        $image = ['logo_small.png' => storage_path('samples/logo_small.png')];
        $skill = $this->skillFiles();

        return [
            // Every way of passing one uploaded file, against the Files API.
            ['files', 'tmp-resource', $jsonl, self::TMP, true],
            ['files', 'tmp-resource-named', $jsonl, 'sample.jsonl', true],
            ['files', 'string', $jsonl, null, false],
            ['files', 'string-named', $jsonl, 'sample.jsonl', true],
            ['files', 'temp-stream', $jsonl, null, false],
            ['files', 'temp-stream-named', $jsonl, 'sample.jsonl', true],
            ['files', 'psr-stream', $jsonl, self::TMP, true],
            ['files', 'psr-stream-named', $jsonl, 'sample.jsonl', true],
            ['files', 'psr-stream-metadata', $jsonl, 'sample.jsonl', true],
            ['files', 'stored', $jsonl, self::HASH, true],
            ['files', 'stored-as', $jsonl, 'sample.jsonl', true],
            ['files', 'stored-named', $jsonl, 'sample.jsonl', true],
            ['files', 'unicode-name', $jsonl, 'résumé sample.jsonl', true],
            ['files', 'quoted-name', $jsonl, 'my "final" sample.jsonl', true],
            ['files', 'upload-object', $jsonl, 'sample.jsonl', true],
            ['files', 'upload-object-wrapped', $jsonl, 'sample.jsonl', true],
            ['files', 'upload-object-renamed', $jsonl, 'renamed-sample.jsonl', true],
            ['files', 'psr-upload-object', $jsonl, 'sample.jsonl', true],

            // The other upload parameters: the plain temporary path against File::from().
            ['audio', 'tmp-resource', $audio, self::TMP, false],
            ['audio', 'tmp-resource-named', $audio, 'speech-quickbrownfox.mp3', true],
            ['audio', 'upload-object', $audio, 'speech-quickbrownfox.mp3', true],
            ['audio', 'string-named', $audio, 'speech-quickbrownfox.mp3', true],
            ['image', 'tmp-resource', $image, self::TMP, false],
            ['image', 'tmp-resource-named', $image, 'logo_small.png', true],
            ['image', 'upload-object', $image, 'logo_small.png', true],
            ['upload-part', 'tmp-resource', $jsonl, self::TMP, true],
            ['upload-part', 'tmp-resource-named', $jsonl, 'sample.jsonl', true],
            ['upload-part', 'upload-object', $jsonl, 'sample.jsonl', true],
            ['upload-part', 'string-named', $jsonl, 'sample.jsonl', true],

            // A skill picked as loose files: the API wants them under one directory, given in each file name or by a zip.
            ['skill', 'tmp-resource', $skill, self::TMP, false],
            ['skill', 'tmp-resource-named', $skill, 'SKILL.md', false],
            ['skill', 'upload-object', $skill, 'SKILL.md', false],
            ['skill', 'directory-named', $skill, 'upload-ui/SKILL.md', true],
            ['skill', 'zipped', $skill, 'upload-ui.zip', true],
        ];
    }

    /**
     * @param  array<string, string>  $files  client file name => path of the contents
     */
    private function attempt(Kernel $kernel, string $endpoint, string $way, array $files, string|false|null $expectedName, bool $expectAccepted): void
    {
        $this->newLine();
        $this->info("--- {$endpoint}: {$way} ---");
        $this->line(FileUploadController::WAYS[$way]);

        $uploads = [];
        foreach ($files as $name => $path) {
            $uploads[] = $this->browserUpload($path, $name);
        }

        $response = $kernel->handle(Request::create('/upload', 'POST', ['way' => $way, 'endpoint' => $endpoint], [], ['file' => $uploads], ['HTTP_ACCEPT' => 'application/json']));
        $report = json_decode((string) $response->getContent(), true);

        if ($response->getStatusCode() !== 200 || ! is_array($report)) {
            $this->check('the form answered', false);
            $this->line(substr((string) $response->getContent(), 0, 500));
            $this->rows[] = [$endpoint, $way, '?', 'HTTP '.$response->getStatusCode()];

            return;
        }

        foreach ($report['sent'] as $part) {
            $this->line('sent: '.$part['disposition'].' ('.($part['content_type'] ?? 'no content type').')');
        }

        $report['accepted']
            ? $this->line('api: '.json_encode($report['result'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES))
            : $this->line('api: '.$report['error']);

        $sent = $report['sent'][0]['disposition'] ?? null;
        $sentName = $sent === null ? false : (preg_match('/; filename="(.*)"$/', $sent, $match) ? stripslashes($match[1]) : null);

        $tmpName = basename($uploads[0]->getRealPath());
        $firstName = array_key_first($files);

        match (true) {
            $expectedName === false => $this->check('the client refuses the value before sending', $sentName === false),
            $expectedName === null => $this->check('sent without a file name', $sentName === null),
            $expectedName === self::TMP => $this->check("sent under the temporary name {$tmpName}", $sentName === $tmpName),
            $expectedName === self::HASH => $this->check('sent under the generated storage name', is_string($sentName) && preg_match('/^[A-Za-z0-9]{40}(\.\w+)?$/', $sentName) === 1),
            default => $this->check("sent as {$expectedName}", $sentName === $expectedName),
        };

        if (count($report['sent']) > 1 && $expectedName === $firstName) {
            $names = array_map(fn (array $part): string => preg_match('/; filename="(.*)"$/', $part['disposition'], $m) ? $m[1] : '', $report['sent']);
            $this->check('every file keeps its own name', $names === array_keys($files));
        }

        $this->check($expectAccepted ? 'the API accepts it' : 'it is rejected', $report['accepted'] === $expectAccepted);

        if ($endpoint === 'files' && $report['accepted'] && is_string($sentName)) {
            $this->check('the API stores it under the name sent', $report['result']['filename'] === $sentName);
        }

        $this->rows[] = [
            $endpoint,
            $way,
            match (true) {
                $sentName === false => '(not sent)',
                $sentName === null => '(none)',
                $sentName === $tmpName => $sentName.' (tmp)',
                default => $sentName,
            },
            $report['accepted'] ? 'accepted' : 'rejected',
        ];
    }

    /**
     * An upload as PHP hands it to the app: the contents sit in a temporary file with no extension
     * (/tmp/phpXXXXXX) and the name the user picked only lives on the UploadedFile.
     */
    private function browserUpload(string $path, string $clientName): UploadedFile
    {
        $tmp = tempnam(sys_get_temp_dir(), 'php');
        copy($path, $tmp);
        $this->temporaryFiles[] = $tmp;

        return new UploadedFile($tmp, $clientName, mime_content_type($path) ?: null, null, true);
    }

    /**
     * The loose files of a skill, as a multiple file input would send them.
     *
     * @return array<string, string>
     */
    private function skillFiles(): array
    {
        $name = 'upload-ui-'.uniqid();

        $files = [
            'SKILL.md' => <<<MARKDOWN
                ---
                name: {$name}
                description: Add two numbers.
                ---

                # Basic math

                Use `math.py` to add two numbers: `python math.py 2 3`.
                MARKDOWN,
            'math.py' => <<<'PYTHON'
                import sys

                print(float(sys.argv[1]) + float(sys.argv[2]))
                PYTHON,
        ];

        foreach ($files as $file => $contents) {
            $path = tempnam(sys_get_temp_dir(), 'skill');
            file_put_contents($path, $contents);
            $this->temporaryFiles[] = $path;
            $files[$file] = $path;
        }

        return $files;
    }

    /**
     * @param  array{string, string, array<string, string>, string|false|null, bool}  $case
     */
    private function skipped(array $case): bool
    {
        [$endpoint, $way] = $case;

        return ($this->option('endpoint') !== [] && ! in_array($endpoint, $this->option('endpoint'), true))
            || ($this->option('way') !== [] && ! in_array($way, $this->option('way'), true))
            || ($endpoint === 'image' && $this->option('skip-image'));
    }

    private function check(string $label, bool $passed): void
    {
        if (! $passed) {
            $this->failures++;
        }

        $passed ? $this->info('✔ '.$label) : $this->error('✘ '.$label);
    }
}
