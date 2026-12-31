<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Event;
use OpenAI\Events\RequestHandled;
use OpenAI\Events\StreamOpened;
use OpenAI\Laravel\Facades\OpenAI;

class EventsTest extends Command
{
    protected $signature = 'app:events-test';

    protected $description = 'Test that the client events reach Laravel: RequestHandled for each request, and StreamOpened for a streamed one';

    public function handle(): int
    {
        $handled = [];

        Event::listen(function (RequestHandled $event) use (&$handled): void {
            $handled[] = $event;

            $this->line(sprintf(
                '<info>RequestHandled</info> %s %s -> %s',
                $event->payload->method->value,
                $event->payload->uri->toString(),
                get_debug_type($event->response),
            ));
        });

        $opened = [];

        Event::listen(function (StreamOpened $event) use (&$opened): void {
            $opened[] = $event;

            $this->line(sprintf(
                '<info>StreamOpened</info> %s %s (request %s)',
                $event->payload->method->value,
                $event->payload->uri->toString(),
                $event->meta->requestId,
            ));
        });

        $this->comment('models()->list()');
        OpenAI::models()->list();

        $this->comment('responses()->create()');
        OpenAI::responses()->create([
            'model' => 'gpt-4o-mini',
            'input' => 'Say "hello" and nothing else.',
        ]);

        $this->comment('responses()->createStreamed()');
        $stream = OpenAI::responses()->createStreamed([
            'model' => 'gpt-4o-mini',
            'input' => 'Say "hello" and nothing else.',
        ]);

        $this->line(sprintf('StreamOpened events before the stream is read: %d', count($opened)));

        $chunks = 0;
        foreach ($stream as $chunk) {
            $chunks++;
        }

        $this->line(sprintf('stream chunks read: %d', $chunks));

        if (count($handled) !== 2 || count($opened) !== 1) {
            $this->error(sprintf('Expected 2 RequestHandled events and 1 StreamOpened event, got %d and %d.', count($handled), count($opened)));

            return self::FAILURE;
        }

        $this->info('2 requests with a RequestHandled event each, 1 streamed request with a StreamOpened event.');

        return self::SUCCESS;
    }
}
