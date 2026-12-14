<?php

namespace App\Console\Commands;

use GuzzleHttp\Client as GuzzleClient;
use Illuminate\Console\Command;
use OpenAI;
use OpenAI\Contracts\ClientContract;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Swis\Laravel\Bridge\PsrHttpClient\Client;
use Throwable;

class RequestEncodingTest extends Command
{
    protected $signature = 'app:request-encoding-test';

    protected $description = 'Assert lists and booleans go over the wire like the official SDKs (key[]=, true/false) in queries and multipart bodies.';

    /** @var list<array{request: RequestInterface, body: string}> */
    private array $requests = [];

    public function handle(): int
    {
        $client = $this->recordingClient();

        $results = [
            'GET query sends a list as include[]' => fn () => $this->queryList($client),
            'GET query sends booleans as true/false' => fn () => $this->queryBoolean($client),
            'Multipart body sends false as "false"' => fn () => $this->multipartFalse($client),
            'Multipart body sends true as "true"' => fn () => $this->multipartTrue($client),
        ];

        $failed = false;

        foreach ($results as $name => $run) {
            $this->newLine();
            $this->info("--- {$name} ---");

            try {
                $run();
                $this->info('PASS');
            } catch (Throwable $e) {
                $failed = true;
                $this->error('FAIL: '.$e::class.': '.$e->getMessage());
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private function queryList(ClientContract $client): void
    {
        $response = $this->createResponse($client);

        try {
            $items = $client->responses()->list($response->id, [
                'limit' => 5,
                'include' => ['message.input_image.image_url', 'file_search_call.results'],
            ]);

            $query = $this->lastQuery();

            $this->assertContains($query, 'include[]=message.input_image.image_url&include[]=file_search_call.results');
            $this->assertNotContains($query, 'include[0]');
            $this->assertContains($query, 'limit=5');

            $this->info('Input items returned: '.count($items->data));
        } finally {
            $client->responses()->delete($response->id);
        }
    }

    private function queryBoolean(ClientContract $client): void
    {
        $response = $this->createResponse($client, ['background' => true, 'stream' => true]);

        try {
            $stream = $client->responses()->retrieveStreamed($response->id, [
                'include_obfuscation' => false,
            ]);

            $query = $this->lastQuery();

            $this->assertContains($query, 'include_obfuscation=false');
            $this->assertContains($query, 'stream=true');

            $events = 0;
            foreach ($stream as $event) {
                $events++;
            }

            $this->info("Events: {$events}");

            if ($events === 0) {
                throw new RuntimeException('Expected the stream to replay at least one event.');
            }
        } finally {
            $client->responses()->delete($response->id);
        }
    }

    private function multipartFalse(ClientContract $client): void
    {
        $transcription = $client->audio()->transcribe([
            'model' => 'gpt-4o-mini-transcribe',
            'file' => fopen(storage_path('samples/speech-quickbrownfox.mp3'), 'r'),
            'stream' => false,
        ]);

        $this->assertContains($this->lastBody(), "name=\"stream\"\r\n\r\nfalse\r\n");
        $this->info("Text: {$transcription->text}");
    }

    private function multipartTrue(ClientContract $client): void
    {
        $stream = $client->audio()->transcribeStreamed([
            'model' => 'gpt-4o-mini-transcribe',
            'file' => fopen(storage_path('samples/speech-quickbrownfox.mp3'), 'r'),
        ]);

        $this->assertContains($this->lastBody(), "name=\"stream\"\r\n\r\ntrue\r\n");

        $events = 0;
        foreach ($stream as $event) {
            $events++;
        }

        $this->info("Events: {$events}");

        if ($events === 0) {
            throw new RuntimeException('Expected at least one transcription event.');
        }
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function createResponse(ClientContract $client, array $extra = []): object
    {
        $parameters = [
            'model' => 'gpt-4o-mini',
            'input' => 'Reply with the single word: pong',
            ...$extra,
        ];

        if (($extra['stream'] ?? false) !== true) {
            return $client->responses()->create($parameters);
        }

        unset($parameters['stream']);

        // Read the stream to its end: a background response can't be replayed while it is still being written.
        $response = null;
        foreach ($client->responses()->createStreamed($parameters) as $event) {
            if ($event->event === 'response.created') {
                $response = $event->response->response;
            }
        }

        return $response ?? throw new RuntimeException('The stream ended without a response.created event.');
    }

    /**
     * A client that keeps every outbound request, streamed or not, before sending it on.
     */
    private function recordingClient(): ClientContract
    {
        $record = function (RequestInterface $request): RequestInterface {
            $body = $request->getBody();
            $contents = (string) $body;

            if ($body->isSeekable()) {
                $body->rewind();
            }

            $this->requests[] = ['request' => $request, 'body' => $contents];

            return $request;
        };

        $http = new class(new Client, $record) implements ClientInterface
        {
            public function __construct(private ClientInterface $inner, private \Closure $record) {}

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                return $this->inner->sendRequest(($this->record)($request));
            }
        };

        return OpenAI::factory()
            ->withApiKey(config('openai.api_key'))
            ->withOrganization(config('openai.organization'))
            ->withHttpClient($http)
            ->withStreamHandler(static fn (RequestInterface $request): ResponseInterface => (new GuzzleClient)->send($record($request), ['stream' => true]))
            ->make();
    }

    private function lastQuery(): string
    {
        $query = urldecode(end($this->requests)['request']->getUri()->getQuery());
        $this->line("Query: {$query}");

        return $query;
    }

    private function lastBody(): string
    {
        return end($this->requests)['body'];
    }

    private function assertContains(string $haystack, string $needle): void
    {
        if (! str_contains($haystack, $needle)) {
            throw new RuntimeException('Expected the request to contain '.json_encode($needle).'.');
        }
    }

    private function assertNotContains(string $haystack, string $needle): void
    {
        if (str_contains($haystack, $needle)) {
            throw new RuntimeException('Expected the request not to contain '.json_encode($needle).'.');
        }
    }
}
