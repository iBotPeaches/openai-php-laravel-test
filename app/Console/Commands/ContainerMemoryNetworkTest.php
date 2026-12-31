<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use OpenAI\Laravel\Facades\OpenAI;
use OpenAI\Responses\Containers\CreateContainer;
use OpenAI\Responses\Containers\RetrieveContainer;
use OpenAI\Responses\Responses\Tool\CodeInterpreterContainerAuto;
use OpenAI\Responses\Responses\Tool\CodeInterpreterTool;
use Throwable;

class ContainerMemoryNetworkTest extends Command
{
    protected $signature = 'app:container-memory-network-test {--model=gpt-4.1-mini} {--domain=pypi.org}';

    protected $description = 'Test that the memory_limit and network_policy of a container are kept when created, retrieved and listed, and on the auto container of the code interpreter tool of a response when created, retrieved and streamed.';

    private const KNOWN_CONTAINER_KEYS = ['id', 'object', 'created_at', 'status', 'expires_after', 'last_active_at', 'name', 'memory_limit', 'network_policy'];

    private const KNOWN_AUTO_KEYS = ['file_ids', 'type', 'memory_limit', 'network_policy'];

    private bool $failed = false;

    private bool $blocked = false;

    /** @var array<string, bool> */
    private array $seen = [];

    /** @var array<int, string> */
    private array $containerIds = [];

    /** @var array<int, string> */
    private array $autoContainerIds = [];

    /** @var array<int, string> */
    private array $responseIds = [];

    /** @var array<string, array<int, string>> */
    private array $unknown = [];

    public function handle(): int
    {
        try {
            $this->containers();
            $this->codeInterpreterTool();
        } finally {
            $this->cleanUp();
        }

        // What the API never sent was not tested at all.
        $this->newLine();

        foreach (['container memory_limit', 'container network_policy', 'container network_policy disabled'] as $what) {
            $this->check("the API sent {$what} at least once", $this->seen[$what] ?? false, true);
        }

        // An allowlist needs an organization that lets containers reach the network.
        if ($this->blocked) {
            $this->warn('  note: the organization does not allow container network access, so no allowlist was tested.');
        } else {
            $this->check('the API sent container network_policy allowlist at least once', $this->seen['container network_policy allowlist'] ?? false, true);
        }

        // The API does not echo these on the tool of a response so far: the container it makes has them instead.
        foreach (['tool memory_limit', 'tool network_policy'] as $what) {
            if (! ($this->seen[$what] ?? false)) {
                $this->warn("  note: the API never sent {$what}, so CodeInterpreterContainerAuto was only tested without it.");
            }
        }

        foreach ($this->unknown as $what => $keys) {
            $this->warn("  note: {$what} has keys the client does not keep: ".implode(', ', $keys));
        }

        return $this->failed ? self::FAILURE : self::SUCCESS;
    }

    private function containers(): void
    {
        $allowlist = ['type' => 'allowlist', 'allowed_domains' => [$this->option('domain')]];

        $requests = [
            'defaults' => [],
            'memory 4g, network disabled' => ['memory_limit' => '4g', 'network_policy' => ['type' => 'disabled']],
            'memory 1g, network allowlist' => ['memory_limit' => '1g', 'network_policy' => $allowlist],
        ];

        foreach ($requests as $title => $extra) {
            $request = ['name' => "memory network test: {$title}", 'expires_after' => ['anchor' => 'last_active_at', 'minutes' => 5], ...$extra];

            // The client creates it: what it parsed against what the API holds.
            $this->case("containers: client create ({$title})");

            try {
                $created = OpenAI::containers()->create($request);
                $this->containerIds[] = $created->id;
                $this->check('create returns a CreateContainer', $created instanceof CreateContainer, true);
                $raw = $this->raw("containers/{$created->id}");
                $this->checkContainer('created', $created, $raw, $extra);
            } catch (Throwable $e) {
                $this->threw("create ({$title})", $e);

                continue;
            }

            // The API creates it: the raw answer of the create against what the client retrieves.
            $this->case("containers: raw create, client retrieve ({$title})");

            try {
                $raw = Http::withToken(config('openai.api_key'))
                    ->timeout(120)
                    ->post('https://api.openai.com/v1/containers', $request)
                    ->throw()
                    ->json();
                $this->containerIds[] = $raw['id'];

                $retrieved = OpenAI::containers()->retrieve($raw['id']);
                $this->check('retrieve returns a RetrieveContainer', $retrieved instanceof RetrieveContainer, true);
                $this->checkContainer('retrieved', $retrieved, $raw, $extra);
            } catch (Throwable $e) {
                $this->threw("raw create, retrieve ({$title})", $e);
            }
        }

        // Listed: every container made above, against the raw list.
        $this->case('containers: client list');

        try {
            // A new container takes a moment to show up in the list.
            for ($try = 0; $try < 12; $try++) {
                $listed = [];

                foreach (OpenAI::containers()->list(['limit' => 100, 'order' => 'desc'])->data as $container) {
                    $listed[$container->id] = $container;
                }

                $rawList = $this->raw('containers', ['limit' => 100, 'order' => 'desc'])['data'];
                $rawList = array_column($rawList, null, 'id');

                if (array_diff($this->containerIds, array_keys($listed)) === [] && array_diff($this->containerIds, array_keys($rawList)) === []) {
                    break;
                }

                sleep(5);
            }

            foreach ($this->containerIds as $id) {
                if (! isset($listed[$id], $rawList[$id])) {
                    $this->check("listed: container {$id} is in both lists", false, true);

                    continue;
                }

                $this->checkContainer('listed', $listed[$id], $rawList[$id]);
            }
        } catch (Throwable $e) {
            $this->threw('list', $e);
        }
    }

    private function codeInterpreterTool(): void
    {
        $containers = [
            'defaults' => ['type' => 'auto'],
            'memory 4g, network disabled' => ['type' => 'auto', 'memory_limit' => '4g', 'network_policy' => ['type' => 'disabled']],
            'memory 1g, network allowlist' => ['type' => 'auto', 'memory_limit' => '1g', 'network_policy' => ['type' => 'allowlist', 'allowed_domains' => [$this->option('domain')]]],
        ];

        foreach ($containers as $title => $container) {
            $request = [
                'model' => $this->option('model'),
                'input' => 'Use the python tool to compute 17 * 23 and reply with only the number.',
                'tool_choice' => 'required',
                'tools' => [['type' => 'code_interpreter', 'container' => $container]],
            ];

            $this->case("responses: client create and retrieve ({$title})");

            try {
                $created = OpenAI::responses()->create($request);
                $this->responseIds[] = $created->id;
                $raw = $this->raw("responses/{$created->id}");

                $this->checkTools('created', $created->tools, $raw['tools']);
                $this->checkTools('retrieved', OpenAI::responses()->retrieve($created->id)->tools, $raw['tools']);
                $this->checkAutoContainers('created', $raw['output'], $container);
            } catch (Throwable $e) {
                $this->threw("create ({$title})", $e);

                continue;
            }

            $this->case("responses: client stream ({$title})");

            try {
                $streamed = [];

                foreach (OpenAI::responses()->createStreamed($request) as $event) {
                    if (in_array($event->event, ['response.created', 'response.completed', 'response.failed', 'response.incomplete'], true)) {
                        $streamed[$event->event] = $event->response->response;
                    }
                }

                $this->check('streamed first and final response seen', count($streamed), 2);

                foreach ($streamed as $name => $response) {
                    $this->responseIds[] = $response->id;
                    $raw = $this->raw("responses/{$response->id}");
                    $this->checkTools($name, $response->tools, $raw['tools']);

                    if ($name !== 'response.created') {
                        $this->checkAutoContainers($name, $raw['output'], $container);
                    }
                }
            } catch (Throwable $e) {
                $this->threw("stream ({$title})", $e);
            }
        }
    }

    /**
     * A container the client parsed, against the same container as the API sent it.
     *
     * @param  array<string, mixed>  $raw
     * @param  array<string, mixed>|null  $asked  what the request asked for, when it is known
     */
    private function checkContainer(string $label, CreateContainer|RetrieveContainer $container, array $raw, ?array $asked = null): void
    {
        $this->line('  raw keys: '.implode(', ', array_keys($raw)));
        $this->line('  raw memory_limit: '.json_encode($raw['memory_limit'] ?? null).', network_policy: '.json_encode($raw['network_policy'] ?? null));

        $array = $container->toArray();

        $this->check("{$label} ->id", $container->id, $raw['id']);
        $this->checkFields($label, 'container', $container->memoryLimit, $container->networkPolicy, $array, $raw);
        $this->check("{$label} ->memoryLimit (array access)", $container['memory_limit'] ?? null, $raw['memory_limit'] ?? null);

        // The container is the one that was asked for.
        foreach ($asked ?? [] as $key => $value) {
            $this->check("{$label} {$key} is what was asked for", $array[$key] ?? null, $value);
        }

        // Key order aside, the keys the client knows come back as the API sent them.
        // last_active_at moves between two requests, so it is left out.
        $known = array_intersect_key($raw, array_flip(self::KNOWN_CONTAINER_KEYS));
        unset($known['last_active_at'], $array['last_active_at']);
        ksort($known);
        ksort($array);
        $this->check("{$label} toArray()", $array, $known);

        $this->noteUnknown('a container', $raw, self::KNOWN_CONTAINER_KEYS);
    }

    /**
     * The code interpreter tools the client parsed, against the tools the API sent.
     *
     * @param  array<int, object>  $tools
     * @param  array<int, array<string, mixed>>  $rawTools
     */
    private function checkTools(string $label, array $tools, array $rawTools): void
    {
        $tools = array_values(array_filter($tools, fn (object $tool) => $tool instanceof CodeInterpreterTool));
        $rawTools = array_values(array_filter($rawTools, fn (array $tool) => $tool['type'] === 'code_interpreter'));

        $this->check("{$label}: code interpreter tools parsed", count($tools), count($rawTools));
        $this->check("{$label}: the API sent a code interpreter tool", count($rawTools), 1);

        if (count($tools) !== 1 || count($rawTools) !== 1) {
            return;
        }

        $container = $tools[0]->container;
        $raw = $rawTools[0]['container'];
        $this->line('  raw container: '.json_encode($raw));

        if (! is_array($raw)) {
            $this->check("{$label} ->container", $container, $raw);

            return;
        }

        $this->check("{$label} ->container is a CodeInterpreterContainerAuto", $container instanceof CodeInterpreterContainerAuto, true);

        if (! $container instanceof CodeInterpreterContainerAuto) {
            return;
        }

        $array = $container->toArray();

        $this->check("{$label} ->container->type", $container->type, $raw['type']);
        $this->checkFields($label, 'tool', $container->memoryLimit, $container->networkPolicy, $array, $raw);

        // toArray() always has file_ids, also when the API sent none.
        $known = ['file_ids' => null, ...array_intersect_key($raw, array_flip(self::KNOWN_AUTO_KEYS))];
        ksort($known);
        ksort($array);
        $this->check("{$label} container toArray()", $array, $known);
        $this->check("{$label} tool toArray()[container] is the container", $tools[0]->toArray()['container'], $container->toArray());

        $this->noteUnknown('the auto container of a code interpreter tool', $raw, self::KNOWN_AUTO_KEYS);
    }

    /**
     * The containers the code interpreter calls of a response ran in: made from the auto container
     * of the tool, so they hold the memory limit and network policy it asked for.
     *
     * @param  array<int, array<string, mixed>>  $rawOutput
     * @param  array<string, mixed>  $asked
     */
    private function checkAutoContainers(string $label, array $rawOutput, array $asked): void
    {
        $ids = array_values(array_unique(array_column(
            array_filter($rawOutput, fn (array $item) => $item['type'] === 'code_interpreter_call'),
            'container_id',
        )));

        $this->check("{$label}: the response ran code in a container", $ids !== [], true);
        unset($asked['type']);

        foreach ($ids as $id) {
            $this->autoContainerIds[] = $id;
            $this->checkContainer("{$label} auto container", OpenAI::containers()->retrieve($id), $this->raw("containers/{$id}"), $asked);
        }
    }

    /**
     * Nothing the API sent may be dropped, and nothing it did not send may be invented.
     *
     * @param  array<string, mixed>|null  $networkPolicy
     * @param  array<string, mixed>  $array
     * @param  array<string, mixed>  $raw
     */
    private function checkFields(string $label, string $kind, ?string $memoryLimit, ?array $networkPolicy, array $array, array $raw): void
    {
        $rawMemory = $raw['memory_limit'] ?? null;
        $rawPolicy = $raw['network_policy'] ?? null;

        $this->check("{$label} ->memoryLimit", $memoryLimit, $rawMemory);
        $this->check("{$label} ->networkPolicy", $networkPolicy, $rawPolicy);
        $this->check("{$label} toArray() has memory_limit", array_key_exists('memory_limit', $array), $rawMemory !== null);
        $this->check("{$label} toArray() has network_policy", array_key_exists('network_policy', $array), $rawPolicy !== null);

        if ($rawMemory !== null) {
            $this->seen["{$kind} memory_limit"] = true;
            $this->check("{$label} memory_limit is a known limit", in_array($rawMemory, ['1g', '4g', '16g', '64g'], true), true);
        }

        if ($rawPolicy !== null) {
            $this->seen["{$kind} network_policy"] = true;
            $this->seen["{$kind} network_policy {$rawPolicy['type']}"] = true;
            $this->check("{$label} network_policy type is a known type", in_array($rawPolicy['type'], ['allowlist', 'disabled'], true), true);
        }
    }

    /**
     * @param  array<string, mixed>  $raw
     * @param  array<int, string>  $known
     */
    private function noteUnknown(string $what, array $raw, array $known): void
    {
        $unknown = array_values(array_diff(array_keys($raw), $known));

        if ($unknown !== []) {
            $this->unknown[$what] = array_values(array_unique([...($this->unknown[$what] ?? []), ...$unknown]));
        }
    }

    private function cleanUp(): void
    {
        foreach (array_unique([...$this->containerIds, ...$this->autoContainerIds]) as $id) {
            rescue(fn () => OpenAI::containers()->delete($id), report: false);
        }

        foreach ($this->responseIds as $id) {
            rescue(fn () => OpenAI::responses()->delete($id), report: false);
        }
    }

    private function case(string $title): void
    {
        $this->newLine();
        $this->line("Case: {$title}");
    }

    /**
     * What the API really sends, without the client in between.
     *
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    private function raw(string $path, array $query = []): array
    {
        return Http::withToken(config('openai.api_key'))
            ->timeout(120)
            ->get("https://api.openai.com/v1/{$path}", $query)
            ->throw()
            ->json();
    }

    private function threw(string $label, Throwable $e): void
    {
        if (str_contains($e->getMessage(), 'organization policy disables container network access')) {
            $this->blocked = true;
            $this->warn("  skip {$label}: ".$e->getMessage());

            return;
        }

        $this->failed = true;
        $this->error("  FAIL {$label}: ".$e::class.': '.substr($e->getMessage(), 0, 500));
    }

    private function check(string $label, mixed $actual, mixed $expected): void
    {
        if ($actual === $expected) {
            $shown = json_encode($actual);
            $this->info("  ok   {$label}: ".(strlen($shown) > 200 ? substr($shown, 0, 200).'…' : $shown));

            return;
        }

        $this->failed = true;
        $this->error("  FAIL {$label}: got ".substr(json_encode($actual), 0, 300).', expected '.substr(json_encode($expected), 0, 300));
    }
}
