<?php

namespace App\Console\Commands;

use App\Console\Concerns\RetriesUntilReady;
use Illuminate\Console\Command;
use OpenAI\Contracts\ClientContract;
use OpenAI\Exceptions\ErrorException;
use OpenAI\Responses\Agents\HistoryStores\AgentHistoryStoreResponse;
use OpenAI\Responses\Agents\Sessions\AgentSessionResponse;

class AgentHistoryStoresTest extends Command
{
    use RetriesUntilReady;

    protected $signature = 'app:agent-history-stores-test {--model=gpt-5.4-mini}';

    protected $description = 'Test Agent History Stores (beta): stores, and the sessions a store indexes through the history tool.';

    public function handle(ClientContract $client): int
    {
        $stores = $client->agents()->historyStores();
        $sessions = $client->agents()->sessions();
        $failed = false;
        $session = null;

        // Create a history store.
        $this->info('--- Create history store ---');
        $store = $stores->create([
            'name' => 'Test History '.uniqid(),
            'metadata' => ['source' => 'openai-php-laravel-test'],
        ]);
        $this->printStore($store);
        $this->info('Request ID: '.$store->meta()->requestId);

        try {
            // List history stores, following `next` until the new store shows up.
            $this->newLine();
            $this->info('--- List history stores ---');
            $storeList = $this->eventually(
                fn () => $this->pageThrough(fn (array $parameters) => $stores->list($parameters), $store->id),
                fn ($list) => $this->contains($list->data, $store->id),
            );

            $this->info("Listed {$storeList->object} of ".count($storeList->data).' store(s) (has more: '.var_export($storeList->hasMore, true).', next: '.var_export($storeList->next, true).')');
            foreach ($storeList->data as $listedStore) {
                $this->line("Store ID: {$listedStore->id}, Name: ".var_export($listedStore->name, true));
            }

            // Retrieve the history store.
            $this->newLine();
            $this->info('--- Retrieve history store ---');
            $this->printStore($this->eventually(fn () => $stores->retrieve($store->id)));

            // Update the history store.
            $this->newLine();
            $this->info('--- Update history store ---');
            $renamed = $stores->update($store->id, [
                'name' => $store->name.' (renamed)',
                'metadata' => ['source' => 'openai-php-laravel-test', 'renamed' => 'true'],
            ]);
            $this->printStore($renamed);
            $this->line(json_encode($renamed->toArray(), JSON_PRETTY_PRINT));

            if ($renamed->name !== $store->name.' (renamed)' || ($renamed->metadata['renamed'] ?? null) !== 'true') {
                $this->error('The update did not come back with the new name and metadata.');
                $failed = true;
            }

            // A new store has no sessions.
            $this->newLine();
            $this->info('--- List sessions of an empty store ---');
            $empty = $stores->sessions()->list($store->id, ['limit' => 10]);
            $this->info("Listed {$empty->object} of ".count($empty->data).' session(s) (has more: '.var_export($empty->hasMore, true).', next: '.var_export($empty->next, true).')');

            // Start a session whose agent points the history tool at the store, which enrolls it.
            $this->newLine();
            $this->info('--- Create session with the history tool ---');
            $session = $sessions->create([
                'agent' => [
                    'model' => $this->option('model'),
                    'instructions' => 'Be brief.',
                    'tools' => [['type' => 'history', 'store_id' => $store->id]],
                ],
                'environment' => ['type' => 'none'],
                'input' => 'Name one primary colour.',
                'metadata' => ['source' => 'openai-php-laravel-test'],
            ]);
            $this->printSession($session);
            $this->line('Tools: '.json_encode($session->agent->tools));

            $this->newLine();
            $this->info('--- Wait for turn ---');
            $this->printSession($this->eventually(
                fn () => $sessions->retrieve($session->id),
                fn (AgentSessionResponse $retrieved) => $retrieved->status !== 'in_progress'
                    && ($retrieved->usage?->totalTokens ?? 0) > 0,
                attempts: 60,
                seconds: 3,
            ));

            // List the store's sessions. A page can be empty while has_more is true, so follow `next`.
            $this->newLine();
            $this->info('--- List sessions of the store ---');
            $sessionList = $this->eventually(
                fn () => $this->pageThrough(fn (array $parameters) => $stores->sessions()->list($store->id, $parameters), $session->id),
                fn ($list) => $this->contains($list->data, $session->id),
                attempts: 30,
                seconds: 3,
            );

            $this->info("Listed {$sessionList->object} of ".count($sessionList->data).' session(s) (has more: '.var_export($sessionList->hasMore, true).', next: '.var_export($sessionList->next, true).')');
            foreach ($sessionList->data as $listedSession) {
                $this->printSession($listedSession);
            }
            $this->line(json_encode($sessionList->toArray(), JSON_PRETTY_PRINT));
        } finally {
            // Delete the store first: the session it indexed should survive that.
            $this->newLine();
            $this->info('--- Delete history store ---');
            $deleted = $stores->delete($store->id);
            $this->info("Deleted store ID: {$deleted->id}, Deleted: ".var_export($deleted->deleted, true));

            if ($session !== null) {
                $this->newLine();
                $this->info('--- Retrieve session after the store is deleted ---');
                $this->printSession($sessions->retrieve($session->id));

                $this->newLine();
                $this->info('--- Delete session ---');
                $deletedSession = $sessions->delete($session->id);
                $this->info("Deleted session ID: {$deletedSession->id}, Deleted: ".var_export($deletedSession->deleted, true));
            }
        }

        if ($deleted->id !== $store->id || ! $deleted->deleted) {
            $this->error('The delete did not confirm the store.');
            $failed = true;
        }

        // The store should be gone.
        $this->newLine();
        $this->info('--- Retrieve history store after delete ---');
        try {
            $this->eventually(
                fn () => $stores->retrieve($store->id),
                fn () => false,
                attempts: 5,
                retryIf: fn (ErrorException $e) => $e->getStatusCode() !== 404,
            );
        } catch (ErrorException $e) {
            $this->line("{$e->getStatusCode()} {$e->getErrorType()}: {$e->getMessage()}");

            if ($e->getStatusCode() !== 404) {
                $this->error('Retrieving a deleted store should fail with a 404.');
                $failed = true;
            }
        } catch (\RuntimeException) {
            $this->error('The deleted store can still be retrieved.');
            $failed = true;
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Follow `next` through a paged list until a page holds the ID, and return the last page read.
     *
     * @template TList of object{data: array<int, object{id: string}>, hasMore: bool, next: string|null}
     *
     * @param  callable(array<string, mixed>): TList  $list
     * @return TList
     */
    private function pageThrough(callable $list, string $id): object
    {
        $parameters = ['limit' => 100];

        do {
            $page = $list($parameters);
            $parameters['page'] = $page->next;
        } while ($page->next !== null && ! $this->contains($page->data, $id));

        return $page;
    }

    /**
     * @param  array<int, object{id: string}>  $items
     */
    private function contains(array $items, string $id): bool
    {
        return collect($items)->contains(fn ($item) => $item->id === $id);
    }

    private function printStore(AgentHistoryStoreResponse $store): void
    {
        $this->info("Store ID: {$store->id}, Name: ".var_export($store->name, true));
        $this->info("Created at: {$store->createdAt}, Metadata: ".json_encode($store->metadata));
    }

    private function printSession(AgentSessionResponse $session): void
    {
        $this->info("Session ID: {$session->id}, Status: {$session->status}, Model: {$session->agent->model}, Error: ".json_encode($session->error));
    }
}
