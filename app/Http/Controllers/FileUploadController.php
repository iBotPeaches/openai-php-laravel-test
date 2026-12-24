<?php

namespace App\Http\Controllers;

use GuzzleHttp\Psr7\Utils;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Storage;
use OpenAI;
use OpenAI\Contracts\ClientContract;
use OpenAI\ValueObjects\File;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;
use Swis\Laravel\Bridge\PsrHttpClient\Client;
use Throwable;
use ZipArchive;

/**
 * What an app with an upload form does: take the browser's upload and hand it to the OpenAI client.
 *
 * Every "way" is a different value for the file parameter, built from the same uploaded file.
 */
class FileUploadController extends Controller
{
    /** @var array<string, string> */
    public const WAYS = [
        'tmp-resource' => "fopen(\$upload->getRealPath(), 'r')",
        'tmp-resource-named' => "File::from(fopen(\$upload->getRealPath(), 'r'), \$upload->getClientOriginalName())",
        'string' => '$upload->getContent()',
        'string-named' => 'File::from($upload->getContent(), $name)',
        'temp-stream' => 'a php://temp resource holding the contents',
        'temp-stream-named' => 'File::from($phpTempResource, $name)',
        'psr-stream' => '$psrUpload->getStream()',
        'psr-stream-named' => 'File::from($psrUpload->getStream(), $psrUpload->getClientFilename())',
        'psr-stream-metadata' => "Utils::streamFor(\$contents, ['metadata' => ['uri' => \$name]])",
        'stored' => "Storage::readStream(\$upload->store('uploads'))",
        'stored-as' => "Storage::readStream(\$upload->storeAs('uploads', \$name))",
        'stored-named' => "File::from(Storage::readStream(\$upload->store('uploads')), \$name)",
        'unicode-name' => "File::from(fopen(\$path, 'r'), 'résumé '.\$name)",
        'quoted-name' => "File::from(fopen(\$path, 'r'), 'my \"final\" '.\$name)",
        'directory-named' => "File::from(fopen(\$path, 'r'), 'upload-ui/'.\$name)",
        'zipped' => "File::from(\$zipOfEveryUpload, 'upload-ui.zip')",
        'upload-object' => '$upload (the UploadedFile itself)',
        'upload-object-wrapped' => 'File::from($upload)',
        'upload-object-renamed' => "File::from(\$upload, 'renamed-'.\$name)",
        'psr-upload-object' => '$psrUpload (the PSR-7 UploadedFileInterface itself)',
    ];

    /** @var array<string, string> */
    public const ENDPOINTS = [
        'files' => "files()->upload(['file' => …])",
        'audio' => "audio()->transcribe(['file' => …])",
        'image' => "images()->edit(['image' => […]])",
        'upload-part' => "uploads()->parts()->create(\$id, ['data' => …])",
        'skill' => "skills()->create(['files' => […]])",
    ];

    /** @var list<string> */
    private array $bodies = [];

    public function form(): View
    {
        return view('upload', ['ways' => self::WAYS, 'endpoints' => self::ENDPOINTS]);
    }

    public function store(Request $request, ServerRequestInterface $psrRequest): JsonResponse
    {
        $request->validate([
            'file' => ['required'],
            'way' => ['required', 'in:'.implode(',', array_keys(self::WAYS))],
            'endpoint' => ['required', 'in:'.implode(',', array_keys(self::ENDPOINTS))],
        ]);

        /** @var list<UploadedFile> $uploads */
        $uploads = array_values(Arr::wrap($request->file('file')));
        /** @var list<UploadedFileInterface> $psrUploads */
        $psrUploads = array_values(Arr::wrap($psrRequest->getUploadedFiles()['file']));

        $way = $request->string('way')->toString();
        $endpoint = $request->string('endpoint')->toString();

        $report = [
            'way' => $way,
            'endpoint' => $endpoint,
            'uploads' => array_map(fn (UploadedFile $upload): array => [
                'client_name' => $upload->getClientOriginalName(),
                'tmp_path' => $upload->getRealPath(),
            ], $uploads),
            'sent' => [],
            'accepted' => false,
            'result' => null,
            'error' => null,
        ];

        $this->bodies = [];

        try {
            $values = $way === 'zipped'
                ? [File::from($this->zip($uploads), 'upload-ui.zip')]
                : array_map(
                    fn (UploadedFile $upload, UploadedFileInterface $psrUpload): mixed => $this->value($way, $upload, $psrUpload),
                    $uploads,
                    $psrUploads,
                );

            $report['result'] = $this->send($this->recordingClient(), $endpoint, $values, $request, (int) $uploads[0]->getSize());
            $report['accepted'] = true;
        } catch (Throwable $e) {
            $report['error'] = class_basename($e).': '.$e->getMessage();
        } finally {
            Storage::deleteDirectory('uploads');
        }

        $report['sent'] = $this->sentFileParts();

        return response()->json($report);
    }

    /**
     * The value handed to the client for one uploaded file.
     */
    private function value(string $way, UploadedFile $upload, UploadedFileInterface $psrUpload): mixed
    {
        $name = $upload->getClientOriginalName();
        $path = $upload->getRealPath();

        return match ($way) {
            'tmp-resource' => fopen($path, 'r'),
            'tmp-resource-named' => File::from(fopen($path, 'r'), $name),
            'string' => $upload->getContent(),
            'string-named' => File::from($upload->getContent(), $name),
            'temp-stream' => $this->tempStream($upload),
            'temp-stream-named' => File::from($this->tempStream($upload), $name),
            'psr-stream' => $psrUpload->getStream(),
            'psr-stream-named' => File::from($psrUpload->getStream(), (string) $psrUpload->getClientFilename()),
            'psr-stream-metadata' => Utils::streamFor($upload->getContent(), ['metadata' => ['uri' => $name]]),
            'stored' => Storage::readStream($upload->store('uploads')),
            'stored-as' => Storage::readStream($upload->storeAs('uploads', $name)),
            'stored-named' => File::from(Storage::readStream($upload->store('uploads')), $name),
            'unicode-name' => File::from(fopen($path, 'r'), 'résumé '.$name),
            'quoted-name' => File::from(fopen($path, 'r'), 'my "final" '.$name),
            'directory-named' => File::from(fopen($path, 'r'), 'upload-ui/'.$name),
            'upload-object' => $upload,
            'upload-object-wrapped' => File::from($upload),
            'upload-object-renamed' => File::from($upload, 'renamed-'.$name),
            'psr-upload-object' => $psrUpload,
        };
    }

    /**
     * @param  list<mixed>  $values
     * @return array<string, mixed>
     */
    private function send(ClientContract $client, string $endpoint, array $values, Request $request, int $bytes): array
    {
        switch ($endpoint) {
            case 'files':
                $file = $client->files()->upload([
                    'purpose' => $request->input('purpose', 'user_data'),
                    'file' => $values[0],
                ]);
                $client->files()->delete($file->id);

                return ['id' => $file->id, 'filename' => $file->filename, 'bytes' => $file->bytes];

            case 'audio':
                $transcription = $client->audio()->transcribe([
                    'model' => 'gpt-4o-mini-transcribe',
                    'file' => $values[0],
                ]);

                return ['text' => $transcription->text];

            case 'image':
                $edit = $client->images()->edit([
                    'model' => $request->input('model', 'gpt-image-2'),
                    'image' => $values,
                    'prompt' => 'Make the background light blue.',
                    'quality' => 'low',
                    'size' => '1024x1024',
                ]);

                return ['images' => count($edit->data), 'b64_bytes' => strlen((string) $edit->data[0]->b64_json)];

            case 'upload-part':
                $upload = $client->uploads()->create([
                    'filename' => 'upload-ui.jsonl',
                    'purpose' => 'user_data',
                    'bytes' => $bytes,
                    'mime_type' => 'application/jsonl',
                ]);

                try {
                    $part = $client->uploads()->parts()->create($upload->id, ['data' => $values[0]]);

                    return ['id' => $part->id, 'upload_id' => $part->uploadId];
                } finally {
                    $client->uploads()->cancel($upload->id);
                }

            default:
                $skill = $client->skills()->create(['files' => $values]);
                $client->skills()->delete($skill->id);

                return ['id' => $skill->id, 'name' => $skill->name, 'description' => $skill->description];
        }
    }

    /**
     * @return resource
     */
    private function tempStream(UploadedFile $upload)
    {
        $stream = fopen('php://temp', 'r+');
        fwrite($stream, $upload->getContent());
        rewind($stream);

        return $stream;
    }

    /**
     * Every upload in one zip, under a single top-level directory.
     *
     * @param  list<UploadedFile>  $uploads
     */
    private function zip(array $uploads): string
    {
        $path = tempnam(sys_get_temp_dir(), 'zip');

        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        foreach ($uploads as $upload) {
            $zip->addFile($upload->getRealPath(), 'upload-ui/'.$upload->getClientOriginalName());
        }
        $zip->close();

        try {
            return (string) file_get_contents($path);
        } finally {
            unlink($path);
        }
    }

    /**
     * The headers of every file part that went over the wire, e.g. `name="file"; filename="a.jsonl"`.
     *
     * @return list<array{disposition: string, content_type: string|null}>
     */
    private function sentFileParts(): array
    {
        $parts = [];

        foreach ($this->bodies as $body) {
            preg_match_all('/Content-Disposition: form-data; (name="(?:file|image|data|files)(?:\[\])?"[^\r\n]*)\r\n((?:[^\r\n]+\r\n)*)/', $body, $matches, PREG_SET_ORDER);

            foreach ($matches as $match) {
                preg_match('/Content-Type: ([^\r\n]+)/', $match[2], $type);

                $parts[] = ['disposition' => $match[1], 'content_type' => $type[1] ?? null];
            }
        }

        return $parts;
    }

    /**
     * A client that keeps every multipart body before sending it on.
     */
    private function recordingClient(): ClientContract
    {
        $http = new class(new Client, function (string $body): void {
            $this->bodies[] = $body;
        }) implements ClientInterface
        {

            public function __construct(private ClientInterface $inner, private \Closure $record) {}

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                if (str_starts_with($request->getHeaderLine('Content-Type'), 'multipart/')) {
                    $body = $request->getBody();
                    ($this->record)((string) $body);

                    if ($body->isSeekable()) {
                        $body->rewind();
                    }
                }

                return $this->inner->sendRequest($request);
            }
        };

        return OpenAI::factory()
            ->withApiKey(config('openai.api_key'))
            ->withOrganization(config('openai.organization'))
            ->withHttpClient($http)
            ->make();
    }
}
