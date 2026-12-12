<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use OpenAI\Contracts\ClientContract;
use OpenAI\Exceptions\ErrorException;
use OpenAI\Responses\Uploads\Parts\UploadPartResponse;
use OpenAI\Responses\Uploads\UploadResponse;
use Throwable;

class UploadsTest extends Command
{
    protected $signature = 'app:uploads-test
        {--size=3 : Size of the generated JSONL file in MB}
        {--part-size=1 : Size of each part in MB (max 64)}
        {--purpose=batch : Purpose of the uploaded file}
        {--md5 : Send an md5 checksum on complete, and check a wrong one is rejected (the API currently 500s on any md5)}';

    protected $description = 'Test the Uploads API: create, send a file in parts, complete, then cancel a second upload.';

    public function handle(ClientContract $client): int
    {
        $path = $this->generateFile((int) ($this->option('size') * 1024 * 1024));
        $bytes = filesize($path);
        $partSize = (int) ($this->option('part-size') * 1024 * 1024);
        $fileId = null;

        try {
            $this->info('--- Create upload ---');
            $before = time();
            $upload = $client->uploads()->create([
                'filename' => 'uploads-test.jsonl',
                'purpose' => $this->option('purpose'),
                'bytes' => $bytes,
                'mime_type' => 'application/jsonl',
            ]);
            $this->printUpload($upload);
            $this->check('id looks like an upload', str_starts_with($upload->id, 'upload_'));
            $this->check('object is upload', $upload->object === 'upload');
            $this->check('status is pending', $upload->status === 'pending');
            $this->check('bytes echoed', $upload->bytes === $bytes);
            $this->check('filename echoed', $upload->filename === 'uploads-test.jsonl');
            $this->check('purpose echoed', $upload->purpose === $this->option('purpose'));
            $this->check('created recently', $upload->createdAt >= $before - 60);
            $this->check('expires after creation', $upload->expiresAt > $upload->createdAt);
            $this->check('no file yet', $upload->file === null);

            $this->newLine();
            $this->info('--- Send parts ('.number_format($bytes).' bytes in '.number_format($partSize).' byte parts) ---');
            $handle = fopen($path, 'r');
            $partIds = [];

            // Same loop as the README: each chunk goes through a tmpfile so it is not held in a string.
            while (stream_copy_to_stream($handle, $chunk = tmpfile(), $partSize) > 0) {
                rewind($chunk);
                $part = $client->uploads()->parts()->create($upload->id, ['data' => $chunk]);
                $this->printPart($part);
                $this->check('part id looks like a part', str_starts_with($part->id, 'part_'));
                $this->check('object is upload.part', $part->object === 'upload.part');
                $this->check('upload id matches', $part->uploadId === $upload->id);
                $partIds[] = $part->id;
            }
            fclose($handle);

            $this->check('expected number of parts', count($partIds) === (int) ceil($bytes / $partSize));
            $this->check('part ids are distinct', count(array_unique($partIds)) === count($partIds));

            $this->newLine();
            $this->info('--- Complete upload'.($this->option('md5') ? ' with md5' : '').' ---');
            $completed = $client->uploads()->complete($upload->id, array_filter([
                'part_ids' => $partIds,
                'md5' => $this->option('md5') ? md5_file($path) : null,
            ]));
            $this->printUpload($completed);
            $fileId = $completed->file?->id;
            $this->check('same upload id', $completed->id === $upload->id);
            $this->check('status is completed', $completed->status === 'completed');
            $this->check('file is present', $completed->file !== null);
            $this->check('file id looks like a file', str_starts_with($fileId ?? '', 'file-'));
            $this->check('file bytes match', $completed->file?->bytes === $bytes);
            $this->check('file filename matches', $completed->file?->filename === 'uploads-test.jsonl');
            $this->check('file purpose matches', $completed->file?->purpose === $this->option('purpose'));
            $this->check('file array access works', $completed['file']['id'] === $fileId);

            if ($fileId !== null) {
                $retrieved = $client->files()->retrieve($fileId);
                $this->info("retrieved file: {$retrieved->id} / {$retrieved->bytes} bytes / status {$retrieved->status}");
                $this->check('retrieved file matches completed file', $retrieved->toArray()['id'] === $completed->file->toArray()['id']);
                $this->check('retrieved bytes match', $retrieved->bytes === $bytes);

                try {
                    $downloaded = $client->files()->download($fileId);
                    $this->check('downloaded content matches local file', md5($downloaded) === md5_file($path));
                } catch (ErrorException $e) {
                    $this->warn('download not allowed for this purpose, skipped: '.$e->getMessage());
                }
            }

            if ($this->option('md5')) {
                $this->newLine();
                $this->info('--- Complete with wrong md5 should fail ---');
                $mismatch = $client->uploads()->create([
                    'filename' => 'uploads-test-mismatch.jsonl',
                    'purpose' => $this->option('purpose'),
                    'bytes' => 2,
                    'mime_type' => 'application/jsonl',
                ]);
                $mismatchPart = $client->uploads()->parts()->create($mismatch->id, ['data' => $this->stream("\n\n")]);
                try {
                    $bad = $client->uploads()->complete($mismatch->id, [
                        'part_ids' => [$mismatchPart->id],
                        'md5' => md5('not the content'),
                    ]);
                    $this->check('wrong md5 rejected', false);
                    $this->warn('status: '.$bad->status);
                    if ($bad->file !== null) {
                        $client->files()->delete($bad->file->id);
                    }
                } catch (ErrorException $e) {
                    $this->check('wrong md5 rejected', true);
                    $this->info('error: '.$e->getMessage());
                    $client->uploads()->cancel($mismatch->id);
                }
            }

            $this->newLine();
            $this->info('--- Cancel upload ---');
            $pending = $client->uploads()->create([
                'filename' => 'uploads-test-cancel.jsonl',
                'purpose' => $this->option('purpose'),
                'bytes' => 1024,
                'mime_type' => 'application/jsonl',
            ]);
            $client->uploads()->parts()->create($pending->id, ['data' => $this->stream(str_repeat("\n", 512))]);
            $cancelled = $client->uploads()->cancel($pending->id);
            $this->printUpload($cancelled);
            $this->check('same upload id', $cancelled->id === $pending->id);
            $this->check('status is cancelled', $cancelled->status === 'cancelled');
            $this->check('no file', $cancelled->file === null);

            try {
                $client->uploads()->parts()->create($pending->id, ['data' => $this->stream(str_repeat("\n", 512))]);
                $this->check('part after cancel rejected', false);
            } catch (ErrorException $e) {
                $this->check('part after cancel rejected', true);
                $this->info('error: '.$e->getMessage());
            }
        } catch (Throwable $e) {
            $this->error(get_class($e).': '.$e->getMessage());

            return self::FAILURE;
        } finally {
            @unlink($path);

            if ($fileId !== null) {
                $client->files()->delete($fileId);
                $this->info("cleaned up file {$fileId}");
            }
        }

        return self::SUCCESS;
    }

    /**
     * Writes a valid batch JSONL file of roughly the given size.
     */
    private function generateFile(int $targetBytes): string
    {
        $path = tempnam(sys_get_temp_dir(), 'uploads-test-');
        $handle = fopen($path, 'w');
        $padding = str_repeat('lorem ipsum ', 80);
        $written = 0;
        $i = 0;

        while ($written < $targetBytes) {
            $line = json_encode([
                'custom_id' => 'request-'.$i++,
                'method' => 'POST',
                'url' => '/v1/chat/completions',
                'body' => [
                    'model' => 'gpt-4o-mini',
                    'messages' => [['role' => 'user', 'content' => 'Summarize: '.$padding]],
                ],
            ])."\n";
            $written += fwrite($handle, $line);
        }

        fclose($handle);
        $this->info("generated {$path}: ".number_format($written)." bytes, {$i} lines");

        return $path;
    }

    /**
     * @return resource
     */
    private function stream(string $contents)
    {
        $handle = tmpfile();
        fwrite($handle, $contents);
        rewind($handle);

        return $handle;
    }

    private function printUpload(UploadResponse $upload): void
    {
        $this->info("upload: {$upload->id} / status {$upload->status} / {$upload->bytes} bytes / expires ".date('c', $upload->expiresAt));
        $this->info('file: '.($upload->file ? $upload->file->id : 'null'));
        $this->info('request id: '.var_export($upload->meta()->requestId, true));

        $rebuilt = UploadResponse::from($upload->toArray(), $upload->meta());
        $this->info('toArray round trip: '.($rebuilt->toArray() === $upload->toArray() ? 'ok' : 'MISMATCH'));
    }

    private function printPart(UploadPartResponse $part): void
    {
        $this->info("part: {$part->id} / created ".date('c', $part->createdAt));

        $rebuilt = UploadPartResponse::from($part->toArray(), $part->meta());
        $this->info('toArray round trip: '.($rebuilt->toArray() === $part->toArray() ? 'ok' : 'MISMATCH'));
    }

    private function check(string $label, bool $passed): void
    {
        $passed ? $this->info('✔ '.$label) : $this->error('✘ '.$label);
    }
}
