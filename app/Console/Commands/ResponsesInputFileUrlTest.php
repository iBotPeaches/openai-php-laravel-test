<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use OpenAI\Contracts\ClientContract;
use OpenAI\Responses\Responses\Input\InputMessageContentInputFile;
use OpenAI\Responses\Responses\Input\InputMessageContentInputImage;
use Throwable;

class ResponsesInputFileUrlTest extends Command
{
    protected $signature = 'app:responses-input-file-url-test
        {--model=gpt-4.1-mini : Model to use}
        {--file-url=https://www.w3.org/WAI/ER/tests/xhtml/testfiles/resources/pdf/dummy.pdf : Public PDF url}
        {--image-url=https://api.nga.gov/iiif/a2e6da57-3cd1-4235-b20e-95dcaefed6c8/full/!800,800/0/default.jpg : Public image url}';

    protected $description = 'Test listing response input items and conversation items holding a file by url, a file by id, an image by file id and an image by url.';

    private int $failures = 0;

    public function handle(ClientContract $client): int
    {
        $imageFileId = null;
        $textFileId = null;
        $responseId = null;
        $conversationId = null;

        set_error_handler(function (int $severity, string $message, string $file, int $line): bool {
            $this->failures++;
            $this->error("✘ PHP warning: {$message} at {$file}:{$line}");

            return true;
        }, E_WARNING | E_NOTICE | E_DEPRECATED);

        try {
            $this->info('--- Upload files ---');
            $imageFileId = $client->files()->upload([
                'purpose' => 'vision',
                'file' => fopen(storage_path('samples/logo_small.png'), 'r'),
            ])->id;
            $this->line('image file: '.$imageFileId);

            $pdfPath = sys_get_temp_dir().'/input-file-url-test.pdf';
            file_put_contents($pdfPath, Http::get($this->option('file-url'))->throw()->body());
            $textFileId = $client->files()->upload([
                'purpose' => 'user_data',
                'file' => fopen($pdfPath, 'r'),
            ])->id;
            $this->line('pdf file: '.$textFileId);

            $content = [
                ['type' => 'input_text', 'text' => 'Describe in one short sentence each thing I attached.'],
                ['type' => 'input_file', 'file_url' => $this->option('file-url')],
                ['type' => 'input_file', 'file_id' => $textFileId, 'detail' => 'high'],
                ['type' => 'input_image', 'file_id' => $imageFileId],
                ['type' => 'input_image', 'image_url' => $this->option('image-url')],
            ];

            $this->info('--- Create response ---');
            $response = $client->responses()->create([
                'model' => $this->option('model'),
                'input' => [['role' => 'user', 'content' => $content]],
            ]);
            $responseId = $response->id;
            $this->line($responseId.': '.$response->outputText);

            $this->info('--- List response input items ---');
            $this->raw("responses/{$responseId}/input_items?include[]=message.input_image.image_url");
            $items = $client->responses()->list($responseId, ['include' => ['message.input_image.image_url']]);
            $this->assertContent($items->data[0]->content, $imageFileId, $textFileId);
            $this->line(json_encode($items->data[0]->toArray()['content'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            $this->info('--- Create conversation with the same content ---');
            $conversation = $client->conversations()->create([
                'items' => [['type' => 'message', 'role' => 'user', 'content' => $content]],
            ]);
            $conversationId = $conversation->id;
            $this->line($conversationId);

            $this->info('--- List conversation items ---');
            $this->raw("conversations/{$conversationId}/items?include[]=message.input_image.image_url");
            $list = $client->conversations()->items()->list($conversationId, ['include' => ['message.input_image.image_url']]);
            $this->assertContent($list->data[0]->item->content, $imageFileId, $textFileId);

            $this->info('--- Retrieve conversation item ---');
            $item = $client->conversations()->items()->retrieve($conversationId, $list->data[0]->item->id, ['include' => ['message.input_image.image_url']]);
            $this->assertContent($item->item->content, $imageFileId, $textFileId);

            $this->info('--- Add items to conversation ---');
            $created = $client->conversations()->items()->create($conversationId, [
                'items' => [['type' => 'message', 'role' => 'user', 'content' => $content]],
            ]);
            $this->assertContent($created->data[0]->item->content, $imageFileId, $textFileId, expectImageUrl: false);
        } catch (Throwable $e) {
            $this->failures++;
            $this->error('✘ '.$e::class.': '.$e->getMessage());
            $this->line($e->getFile().':'.$e->getLine());
        } finally {
            restore_error_handler();
            $this->info('--- Cleanup ---');
            $this->quietly(fn () => $conversationId && $client->conversations()->delete($conversationId));
            $this->quietly(fn () => $responseId && $client->responses()->delete($responseId));
            $this->quietly(fn () => $imageFileId && $client->files()->delete($imageFileId));
            $this->quietly(fn () => $textFileId && $client->files()->delete($textFileId));
        }

        if ($this->failures > 0) {
            $this->error("{$this->failures} check(s) failed.");

            return self::FAILURE;
        }

        $this->info('All checks passed.');

        return self::SUCCESS;
    }

    /**
     * @param  array<int, object>  $content
     */
    private function assertContent(array $content, string $imageFileId, string $pdfFileId, bool $expectImageUrl = true): void
    {
        $this->check('5 content parts', count($content) === 5);

        [, $fileByUrl, $fileById, $imageById, $imageByUrl] = $content;

        $this->check('file by url is an input file', $fileByUrl instanceof InputMessageContentInputFile);
        $this->check('file by url: fileUrl set', ($fileByUrl->fileUrl ?? null) === $this->option('file-url'));
        $this->check('file by url: fileId null', $fileByUrl->fileId === null);
        $this->check('file by url: toArray has file_url', ($fileByUrl->toArray()['file_url'] ?? null) === $this->option('file-url'));
        $this->check('file by url: detail defaults to auto', ($fileByUrl->detail ?? null) === 'auto');
        $this->check('file by url: toArray has detail', ($fileByUrl->toArray()['detail'] ?? null) === 'auto');
        $this->line('  filename: '.var_export($fileByUrl->filename, true));

        $this->check('file by id is an input file', $fileById instanceof InputMessageContentInputFile);
        $this->check('file by id: fileId set', $fileById->fileId === $pdfFileId);
        $this->check('file by id: fileUrl null', ($fileById->fileUrl ?? null) === null);
        $this->check('file by id: toArray has no file_url', ! array_key_exists('file_url', $fileById->toArray()));
        $this->check('file by id: detail echoed as high', ($fileById->detail ?? null) === 'high');
        $this->check('file by id: toArray has detail', ($fileById->toArray()['detail'] ?? null) === 'high');
        $this->line('  filename: '.var_export($fileById->filename, true));

        $this->check('image by id is an input image', $imageById instanceof InputMessageContentInputImage);
        $this->check('image by id: fileId set', $imageById->fileId === $imageFileId);
        $this->check('image by id: imageUrl null', $imageById->imageUrl === null);

        $this->check('image by url is an input image', $imageByUrl instanceof InputMessageContentInputImage);
        // The url is only sent back when asked for with include[]=message.input_image.image_url.
        $expectImageUrl
            ? $this->check('image by url: imageUrl set', $imageByUrl->imageUrl === $this->option('image-url'))
            : $this->check('image by url: imageUrl null without include', $imageByUrl->imageUrl === null);
        $this->check('image by url: fileId null', $imageByUrl->fileId === null);
    }

    /**
     * Print the content of the first item exactly as the API sends it.
     */
    private function raw(string $path): void
    {
        $json = Http::withToken((string) config('openai.api_key'))
            ->get('https://api.openai.com/v1/'.$path)
            ->json();

        $this->line('raw: '.json_encode($json['data'][0]['content'] ?? $json, JSON_UNESCAPED_SLASHES));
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
