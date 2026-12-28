<?php

namespace App\Console\Commands;

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use OpenAI;
use OpenAI\Contracts\ClientContract;
use OpenAI\Responses\Responses\Tool\WebSearchTool;
use Throwable;

class ResponsesWebSearchToolTest extends Command
{
    protected $signature = 'app:responses-web-search-tool-test
        {--model=gpt-5.4-mini : Model to use}
        {--allowed-domain=connortumbleson.com : Domain for the allowed_domains filter}
        {--blocked-domain=reddit.com : Domain for the blocked_domains filter}';

    protected $description = 'Test that the web search tool of a response keeps its filters, external_web_access and return_token_budget, and still parses without a search_context_size.';

    private int $failures = 0;

    /** @var array<string, true> */
    private array $seenKeys = [];

    public function handle(ClientContract $client): int
    {
        $responseIds = [];
        $replayPayload = null;

        set_error_handler(function (int $severity, string $message, string $file, int $line): bool {
            $this->failures++;
            $this->error("✘ PHP warning: {$message} at {$file}:{$line}");

            return true;
        }, E_WARNING | E_NOTICE | E_DEPRECATED);

        $allowed = (string) $this->option('allowed-domain');
        $blocked = (string) $this->option('blocked-domain');

        $cases = [
            'plain web_search' => ['type' => 'web_search'],
            'allowed_domains' => ['type' => 'web_search', 'filters' => ['allowed_domains' => [$allowed]]],
            'blocked_domains' => ['type' => 'web_search', 'search_context_size' => 'low', 'filters' => ['blocked_domains' => [$blocked]]],
            'external_web_access off' => ['type' => 'web_search', 'external_web_access' => false],
            'allowed_domains + external_web_access + location' => [
                'type' => 'web_search',
                'search_context_size' => 'high',
                'filters' => ['allowed_domains' => [$allowed, 'php.net']],
                'external_web_access' => true,
                'user_location' => ['type' => 'approximate', 'country' => 'US', 'city' => 'Tampa', 'region' => 'Florida'],
            ],
            'web_search_preview' => ['type' => 'web_search_preview'],
        ];

        try {
            foreach ($cases as $label => $tool) {
                $this->newLine();
                $this->info("--- {$label} ---");
                $this->line('  sent: '.json_encode($tool, JSON_UNESCAPED_SLASHES));

                // The model is not asked to search, the tool only has to be echoed back.
                $parameters = [
                    'model' => $this->option('model'),
                    'tools' => [$tool],
                    'input' => 'Reply with just the word hello. Do not search the web.',
                ];

                try {
                    $created = $client->responses()->create($parameters);
                } catch (Throwable $e) {
                    $this->failures++;
                    $this->error('✘ create: '.$e::class.': '.$e->getMessage());

                    continue;
                }

                $responseIds[] = $created->id;
                $rawResponse = $this->raw($created->id);
                $raw = $this->rawTool($rawResponse);
                $this->line('  raw:  '.json_encode($raw, JSON_UNESCAPED_SLASHES));
                $replayPayload ??= $rawResponse;

                $this->compare('created', $raw, $this->tool($created->tools));
                $this->compare('retrieved', $raw, $this->tool($client->responses()->retrieve($created->id)->tools));

                $events = 0;
                foreach ($client->responses()->createStreamed($parameters) as $event) {
                    if (! in_array($event->event, ['response.created', 'response.completed'], true)) {
                        continue;
                    }

                    $events++;
                    $streamed = $event->response->response;

                    if ($event->event === 'response.created') {
                        $responseIds[] = $streamed->id;

                        continue;
                    }

                    $this->compare('streamed response.completed', $this->rawTool($this->raw($streamed->id)), $this->tool($streamed->tools));
                }
                $this->check('streamed: saw response.created and response.completed', $events === 2);
            }

            $this->newLine();
            $this->info('--- Replay: a real response with the tool cut down like other providers send it ---');
            if ($replayPayload === null) {
                $this->check('have a real response to replay', false);
            } else {
                $this->replay($replayPayload, ['type' => 'web_search']);
                $this->replay($replayPayload, ['type' => 'web_search', 'filters' => ['allowed_domains' => [$allowed]]]);
                $this->replay($replayPayload, ['type' => 'web_search', 'search_context_size' => null, 'user_location' => null, 'filters' => null]);
            }

            $this->newLine();
            $this->info('--- Keys the API sent on a web search tool ---');
            foreach (['search_context_size', 'user_location', 'filters', 'external_web_access', 'return_token_budget'] as $key) {
                isset($this->seenKeys[$key])
                    ? $this->info("✔ saw {$key}")
                    : $this->warn("⚠ the API never sent {$key}, so it is untested against live data in this run");
            }
            $this->line('  all keys seen: '.implode(', ', array_keys($this->seenKeys)));
        } catch (Throwable $e) {
            $this->failures++;
            $this->error('✘ '.$e::class.': '.$e->getMessage());
            $this->line($e->getFile().':'.$e->getLine());
        } finally {
            restore_error_handler();
            $this->newLine();
            $this->info('--- Cleanup ---');
            foreach (array_reverse($responseIds) as $id) {
                try {
                    $client->responses()->delete($id);
                } catch (Throwable $e) {
                    $this->warn('cleanup: '.$e->getMessage());
                }
            }
        }

        if ($this->failures > 0) {
            $this->error("{$this->failures} check(s) failed.");

            return self::FAILURE;
        }

        $this->info('All checks passed.');

        return self::SUCCESS;
    }

    /**
     * @param  array<string, mixed>|null  $raw
     */
    private function compare(string $label, ?array $raw, ?WebSearchTool $tool): void
    {
        $this->check("{$label}: web search tool present in raw payload and client", $raw !== null && $tool !== null);
        if ($raw === null || $tool === null) {
            return;
        }

        foreach (array_keys($raw) as $key) {
            $this->seenKeys[$key] = true;
        }

        if (array_key_exists('search_context_size', $raw)) {
            $this->check("{$label}: searchContextSize", $tool->searchContextSize === $raw['search_context_size']);
        }
        if (array_key_exists('filters', $raw)) {
            $this->check("{$label}: filters->allowedDomains", $tool->filters?->allowedDomains === ($raw['filters']['allowed_domains'] ?? null));
            $this->check("{$label}: filters->blockedDomains", $tool->filters?->blockedDomains === ($raw['filters']['blocked_domains'] ?? null));
        }
        if (array_key_exists('external_web_access', $raw)) {
            $this->check("{$label}: externalWebAccess", $tool->externalWebAccess === $raw['external_web_access']);
        }
        if (array_key_exists('return_token_budget', $raw)) {
            $this->check("{$label}: returnTokenBudget", $tool->returnTokenBudget === $raw['return_token_budget']);
        }

        $rawSorted = $this->sorted($raw);
        $parsedSorted = $this->sorted($tool->toArray());
        $same = $rawSorted === $parsedSorted;
        $this->check("{$label}: toArray() equals the raw tool", $same);
        if (! $same) {
            $this->line('      raw:    '.json_encode($rawSorted, JSON_UNESCAPED_SLASHES));
            $this->line('      client: '.json_encode($parsedSorted, JSON_UNESCAPED_SLASHES));
        }
    }

    /**
     * Send a real response payload through the client again, with its tool swapped for one OpenAI itself does not send.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $tool
     */
    private function replay(array $payload, array $tool): void
    {
        $label = 'replay '.json_encode($tool, JSON_UNESCAPED_SLASHES);
        $payload['tools'] = [$tool];
        $body = (string) json_encode($payload);
        $headers = ['Content-Type' => 'application/json', 'x-request-id' => 'req_replay'];

        $fake = OpenAI::factory()
            ->withApiKey('replay')
            ->withHttpClient(new GuzzleClient(['handler' => HandlerStack::create(new MockHandler([
                new Psr7Response(200, $headers, $body),
                new Psr7Response(200, $headers, $body),
            ]))]))
            ->make();

        try {
            foreach (['create' => $fake->responses()->create(['model' => 'replay', 'input' => 'replay']), 'retrieve' => $fake->responses()->retrieve($payload['id'])] as $method => $response) {
                $parsed = $this->tool($response->tools);
                $this->check("{$label}: {$method} parses", $parsed !== null);
                $this->check("{$label}: {$method} searchContextSize", $parsed?->searchContextSize === ($tool['search_context_size'] ?? null));
                $this->check("{$label}: {$method} filters->allowedDomains", $parsed?->filters?->allowedDomains === ($tool['filters']['allowed_domains'] ?? null));
                $this->line('      client toArray(): '.json_encode($parsed?->toArray(), JSON_UNESCAPED_SLASHES));
            }
        } catch (Throwable $e) {
            $this->failures++;
            $this->error("✘ {$label}: ".$e::class.': '.$e->getMessage());
        }
    }

    /**
     * @param  array<int, object>  $tools
     */
    private function tool(array $tools): ?WebSearchTool
    {
        foreach ($tools as $tool) {
            if ($tool instanceof WebSearchTool) {
                return $tool;
            }
        }

        return null;
    }

    /**
     * The response exactly as the API sends it.
     *
     * @return array<string, mixed>
     */
    private function raw(string $id): array
    {
        return Http::withToken((string) config('openai.api_key'))
            ->timeout(60)
            ->get("https://api.openai.com/v1/responses/{$id}")
            ->throw()
            ->json();
    }

    /**
     * @param  array<string, mixed>  $response
     * @return array<string, mixed>|null
     */
    private function rawTool(array $response): ?array
    {
        foreach ($response['tools'] ?? [] as $tool) {
            if (str_starts_with((string) ($tool['type'] ?? ''), 'web_search')) {
                return $tool;
            }
        }

        return null;
    }

    private function sorted(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(fn (mixed $item): mixed => $this->sorted($item), $value);
    }

    private function check(string $label, bool $passed): void
    {
        if (! $passed) {
            $this->failures++;
        }

        $passed ? $this->info('✔ '.$label) : $this->error('✘ '.$label);
    }
}
