<?php

namespace App\Console\Commands;

use App\Console\Concerns\RetriesUntilReady;
use Illuminate\Console\Command;
use OpenAI\Contracts\ClientContract;
use OpenAI\Enums\Webhooks\WebhookEvent;
use OpenAI\Exceptions\ErrorException;
use OpenAI\Responses\Webhooks\WebhookEndpointResponse;
use OpenAI\Responses\Webhooks\WebhookEndpointWithSecretResponse;
use OpenAI\Webhooks\WebhookSignatureVerifier;
use Throwable;

class WebhooksTest extends Command
{
    use RetriesUntilReady;

    protected $signature = 'app:webhooks-test
        {--url=https://example.com/webhooks/openai : The URL of the endpoint. The test step sends a sample event to it.}';

    protected $description = 'Test the Webhook Endpoints API: event types, create, list, retrieve, update, rotate secret, test and delete.';

    private int $failures = 0;

    public function handle(ClientContract $client): int
    {
        $webhooks = $client->webhooks();
        $url = (string) $this->option('url');

        // List the event types and compare them with the enum.
        $this->info('--- List event types ---');
        $eventTypes = $webhooks->eventTypes()->list();
        $this->info("Listed {$eventTypes->object} of ".count($eventTypes->data).' event type(s)');
        $this->line(implode(', ', $eventTypes->data));

        $known = array_column(WebhookEvent::cases(), 'value');
        $this->check('Every event type of the API is in the WebhookEvent enum', array_diff($eventTypes->data, $known) === [], implode(', ', array_diff($eventTypes->data, $known)));

        $notListed = array_diff($known, $eventTypes->data);
        if ($notListed !== []) {
            $this->comment('In the enum, but not listed for this project: '.implode(', ', $notListed));
        }

        // Create an endpoint.
        $this->newLine();
        $this->info('--- Create endpoint ---');
        $name = 'Test Endpoint '.uniqid();
        $endpoint = $webhooks->create([
            'name' => $name,
            'url' => $url,
            'event_types' => [WebhookEvent::ResponseCompleted],
        ]);

        try {
            $this->printEndpoint($endpoint);
            $this->info('Request ID: '.$endpoint->meta()->requestId);
            $this->check('Name is kept', $endpoint->name === $name, $endpoint->name);
            $this->check('URL is kept', $endpoint->url === $url, $endpoint->url);
            $this->check('Event types are kept', $endpoint->eventTypes === [WebhookEvent::ResponseCompleted->value], json_encode($endpoint->eventTypes));
            $this->checkSecret($endpoint);

            // List endpoints.
            $this->newLine();
            $this->info('--- List endpoints ---');
            $list = $this->eventually(
                fn () => $webhooks->list(['limit' => 100]),
                fn ($list) => collect($list->data)->contains(fn ($listed) => $listed->id === $endpoint->id),
            );

            $this->info("Listed {$list->object} of ".count($list->data).' endpoint(s) (has more: '.var_export($list->hasMore, true).')');
            $this->info("First ID: {$list->firstId}, Last ID: {$list->lastId}");
            foreach ($list->data as $listed) {
                $this->line("Endpoint ID: {$listed->id}, Name: {$listed->name}, URL: {$listed->url}");
            }
            $this->check('The list response has no signing secret', ! array_key_exists('signing_secret', $list->data[0]->toArray()));

            // Retrieve the endpoint.
            $this->newLine();
            $this->info('--- Retrieve endpoint ---');
            $retrieved = $this->eventually(fn () => $webhooks->retrieve($endpoint->id));
            $this->printEndpoint($retrieved);
            $this->check('Retrieved the same endpoint', $retrieved->id === $endpoint->id && $retrieved->name === $name);
            $this->check('Hint is the same as on create', $retrieved->signingSecretHint === $endpoint->signingSecretHint, (string) $retrieved->signingSecretHint);

            // Update the endpoint.
            $this->newLine();
            $this->info('--- Update endpoint ---');
            $updated = $webhooks->update($endpoint->id, [
                'name' => $name.' (renamed)',
                'event_types' => [WebhookEvent::ResponseCompleted, WebhookEvent::BatchCompleted],
            ]);
            $this->printEndpoint($updated);
            $this->check('Name is updated', $updated->name === $name.' (renamed)', $updated->name);
            $this->check(
                'Event types are updated',
                collect($updated->eventTypes)->sort()->values()->all() === [WebhookEvent::BatchCompleted->value, WebhookEvent::ResponseCompleted->value],
                json_encode($updated->eventTypes),
            );
            $this->check('URL is unchanged', $updated->url === $url, $updated->url);

            // Rotate the secret with the default parameters, then keep the old one active.
            $this->newLine();
            $this->info('--- Rotate secret (default) ---');
            $rotated = $webhooks->rotateSecret($endpoint->id);
            $this->printEndpoint($rotated);
            $this->checkSecret($rotated);
            $this->check('The secret is replaced', $rotated->signingSecret !== $endpoint->signingSecret);

            $this->newLine();
            $this->info('--- Rotate secret (keep old secret active for 24 hours) ---');
            $rotatedAgain = $webhooks->rotateSecret($endpoint->id, [
                'keep_old_secret_active_for_24_hours' => true,
            ]);
            $this->printEndpoint($rotatedAgain);
            $this->checkSecret($rotatedAgain);
            $this->check('The secret is replaced again', $rotatedAgain->signingSecret !== $rotated->signingSecret);

            // Send a sample event.
            $this->newLine();
            $this->info('--- Test endpoint ---');
            try {
                $test = $webhooks->test($endpoint->id, [
                    'event_type' => WebhookEvent::ResponseCompleted,
                ]);

                $this->info("Object: {$test->object}, Endpoint ID: {$test->webhookEndpointId}, Event type: {$test->eventType}");
                $this->info("Status code: {$test->statusCode}, Success: ".var_export($test->success, true));
                $this->check('Tested the same endpoint', $test->webhookEndpointId === $endpoint->id, $test->webhookEndpointId);
                $this->check('Event type is kept', $test->eventType === WebhookEvent::ResponseCompleted->value, $test->eventType);
            } catch (ErrorException $e) {
                // OpenAI answers with an error if it could not reach the URL at all.
                $this->check('Sample event is sent', false, $e->getMessage());
            }
        } finally {
            // Delete the endpoint.
            $this->newLine();
            $this->info('--- Delete endpoint ---');
            $deleted = $webhooks->delete($endpoint->id);
            $this->info("Deleted endpoint ID: {$deleted->id}, Object: {$deleted->object}, Deleted: ".var_export($deleted->deleted, true));
            $this->check('Endpoint is deleted', $deleted->deleted && $deleted->id === $endpoint->id);
        }

        $this->newLine();
        if ($this->failures > 0) {
            $this->error("{$this->failures} check(s) failed.");

            return self::FAILURE;
        }

        $this->info('All checks passed.');

        return self::SUCCESS;
    }

    /**
     * The secret must be usable by the signature verifier of the client.
     */
    private function checkSecret(WebhookEndpointWithSecretResponse $endpoint): void
    {
        $this->check('Signing secret is returned', $endpoint->signingSecret !== '');

        try {
            $signature = new WebhookSignatureVerifier($endpoint->signingSecret)->sign('msg_test', time(), '{}');
            $this->check('WebhookSignatureVerifier accepts the secret', str_starts_with($signature, 'v1,'));
        } catch (Throwable $e) {
            $this->check('WebhookSignatureVerifier accepts the secret', false, $e->getMessage());
        }
    }

    private function check(string $label, bool $passed, string $detail = ''): void
    {
        if ($passed) {
            $this->line("  <info>✓</info> {$label}");

            return;
        }

        $this->failures++;
        $this->line("  <error>✗</error> {$label}".($detail !== '' ? " [{$detail}]" : ''));
    }

    private function printEndpoint(WebhookEndpointResponse|WebhookEndpointWithSecretResponse $endpoint): void
    {
        $this->info("Endpoint ID: {$endpoint->id}, Object: {$endpoint->object}, Name: {$endpoint->name}");
        $this->info("URL: {$endpoint->url}, Event types: ".implode(', ', $endpoint->eventTypes));
        $this->info("Created at: {$endpoint->createdAt}, Updated at: ".var_export($endpoint->updatedAt, true).', Secret hint: '.var_export($endpoint->signingSecretHint, true));

        if ($endpoint instanceof WebhookEndpointWithSecretResponse) {
            // The secret is never printed in full.
            $this->info('Signing secret: '.substr($endpoint->signingSecret, 0, 10).'... ('.strlen($endpoint->signingSecret).' chars)');
        }
    }
}
