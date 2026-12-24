<?php

namespace App\Console\Commands;

use App\Console\Concerns\RetriesUntilReady;
use Illuminate\Console\Command;
use OpenAI\Contracts\ClientContract;
use OpenAI\Exceptions\ErrorException;
use OpenAI\Responses\Agents\MemoryStores\AgentMemoryStoreResponse;
use OpenAI\Responses\Agents\MemoryStores\Notes\AgentMemoryNoteResponse;

class AgentMemoryStoresTest extends Command
{
    use RetriesUntilReady;

    protected $signature = 'app:agent-memory-stores-test';

    protected $description = 'Test Agent Memory Stores (beta): stores, notes and the optimistic locking of note revisions.';

    public function handle(ClientContract $client): int
    {
        $stores = $client->agents()->memoryStores();
        $notes = $stores->notes();
        $failed = false;

        // Create a memory store. The API has no endpoint to delete one, so it stays behind.
        $this->info('--- Create memory store ---');
        $store = $stores->create([
            'name' => 'Test Memory '.uniqid(),
            'metadata' => ['source' => 'openai-php-laravel-test'],
        ]);
        $this->printStore($store);
        $this->info('Request ID: '.$store->meta()->requestId);

        // List memory stores, following `next` until the new store shows up.
        $this->newLine();
        $this->info('--- List memory stores ---');
        $storeList = $this->eventually(
            function () use ($stores, $store) {
                $parameters = ['limit' => 100];

                do {
                    $list = $stores->list($parameters);
                    $parameters['page'] = $list->next;
                } while ($list->hasMore && $list->next !== null && ! $this->contains($list->data, $store->id));

                return $list;
            },
            fn ($list) => $this->contains($list->data, $store->id),
        );

        $this->info("Listed {$storeList->object} of ".count($storeList->data).' store(s) (has more: '.var_export($storeList->hasMore, true).', next: '.var_export($storeList->next, true).')');
        foreach ($storeList->data as $listedStore) {
            $this->line("Store ID: {$listedStore->id}, Name: {$listedStore->name}");
        }

        // Retrieve the memory store.
        $this->newLine();
        $this->info('--- Retrieve memory store ---');
        $this->printStore($this->eventually(fn () => $stores->retrieve($store->id)));

        // Update the memory store.
        $this->newLine();
        $this->info('--- Update memory store ---');
        $renamed = $stores->update($store->id, [
            'name' => $store->name.' (renamed)',
            'metadata' => ['source' => 'openai-php-laravel-test', 'renamed' => 'true'],
        ]);
        $this->printStore($renamed);
        $this->line(json_encode($renamed->toArray(), JSON_PRETTY_PRINT));

        // Create notes.
        $this->newLine();
        $this->info('--- Create notes ---');
        /** @var array<int, AgentMemoryNoteResponse> $created */
        $created = [];

        try {
            foreach ($this->notePayloads() as $payload) {
                $note = $notes->create($store->id, $payload);
                $created[] = $note;
                $this->printNote($note);
            }

            // List notes. The list holds each note's path and revision, without its content.
            $this->newLine();
            $this->info('--- List notes ---');
            $noteList = $this->eventually(
                fn () => $notes->list($store->id, ['limit' => 100]),
                fn ($list) => count($list->data) >= count($created),
            );

            $this->info("Listed {$noteList->object} of ".count($noteList->data).' note(s) (has more: '.var_export($noteList->hasMore, true).')');
            $this->info("First ID: {$noteList->firstId}, Last ID: {$noteList->lastId}");
            foreach ($noteList->data as $listedNote) {
                $this->line("Note ID: {$listedNote->id}, Path: {$listedNote->path}, Revision: {$listedNote->revision}, Updated at: {$listedNote->updatedAt}");
            }

            // Retrieve each note with its content.
            $this->newLine();
            $this->info('--- Retrieve notes ---');
            foreach ($created as $note) {
                $this->printNote($this->eventually(fn () => $notes->retrieve($store->id, $note->id)));
            }

            // Update a note with the revision last read.
            $this->newLine();
            $this->info('--- Update note ---');
            $original = $created[0];
            $updated = $notes->update($store->id, $original->id, [
                'content' => 'The customer prefers email, never phone calls.',
                'expected_revision' => $original->revision,
            ]);
            $created[0] = $updated;
            $this->printNote($updated);
            $this->line(json_encode($updated->toArray(), JSON_PRETTY_PRINT));

            if ($updated->revision <= $original->revision) {
                $this->error("Expected the revision to increase past {$original->revision}, got {$updated->revision}.");
                $failed = true;
            }

            // Update and delete with the stale revision: both should be refused with a 409.
            $this->newLine();
            $this->info('--- Stale revision ---');
            $failed = ! $this->expectConflict('Update', fn () => $notes->update($store->id, $original->id, [
                'content' => 'This write should be refused.',
                'expected_revision' => $original->revision,
            ])) || $failed;

            $failed = ! $this->expectConflict('Delete', fn () => $notes->delete($store->id, $original->id, [
                'expected_revision' => $original->revision,
            ])) || $failed;

            $current = $notes->retrieve($store->id, $original->id);
            if ($current->content !== $updated->content || $current->revision !== $updated->revision) {
                $this->error('The note changed after the refused writes.');
                $this->printNote($current);
                $failed = true;
            } else {
                $this->info("Note is unchanged at revision {$current->revision}.");
            }
        } finally {
            // Delete each note, with the revision last read.
            $this->newLine();
            $this->info('--- Delete notes ---');
            foreach ($created as $note) {
                $deleted = $notes->delete($store->id, $note->id, [
                    'expected_revision' => $note->revision,
                ]);
                $this->info("Deleted note ID: {$deleted->id}, Deleted: ".var_export($deleted->deleted, true));
            }
        }

        // The store should be empty again.
        $this->newLine();
        $this->info('--- List notes after delete ---');
        $remaining = $this->eventually(
            fn () => $notes->list($store->id),
            fn ($list) => $list->data === [],
        );
        $this->info('Listed '.count($remaining->data).' note(s).');

        $this->newLine();
        $this->comment("Memory store {$store->id} is left behind: the API cannot delete one.");

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Run a write that carries a stale revision, and report whether it was refused with a 409.
     *
     * @param  callable(): mixed  $write
     */
    private function expectConflict(string $label, callable $write): bool
    {
        try {
            $write();
        } catch (ErrorException $e) {
            $this->line("{$label}: {$e->getStatusCode()} {$e->getErrorType()}: {$e->getMessage()}");

            if ($e->getStatusCode() === 409) {
                return true;
            }

            $this->error("{$label} with a stale revision should fail with a 409.");

            return false;
        }

        $this->error("{$label} with a stale revision was accepted.");

        return false;
    }

    /**
     * @param  array<int, object{id: string}>  $items
     */
    private function contains(array $items, string $id): bool
    {
        return collect($items)->contains(fn ($item) => $item->id === $id);
    }

    /**
     * @return array<int, array{path: string, content: string}>
     */
    private function notePayloads(): array
    {
        return [
            [
                'path' => 'customers/acme/preferences.md',
                'content' => 'The customer prefers email over phone calls.',
            ],
            [
                'path' => 'customers/acme/contacts.md',
                'content' => "# Contacts\n\n- Billing: billing@example.com\n- Unicode: café, 日本語, 🚀",
            ],
            [
                'path' => 'runbooks/refunds.md',
                'content' => 'Refunds over $500 need a manager to approve them.',
            ],
        ];
    }

    private function printStore(AgentMemoryStoreResponse $store): void
    {
        $this->info("Store ID: {$store->id}, Name: {$store->name}");
        $this->info("Created at: {$store->createdAt}, Metadata: ".json_encode($store->metadata));
    }

    private function printNote(AgentMemoryNoteResponse $note): void
    {
        $this->info("Note ID: {$note->id}, Path: {$note->path}, Revision: {$note->revision}");
        $this->info("Created at: {$note->createdAt}, Updated at: {$note->updatedAt}");
        $this->line('    Content: '.json_encode($note->content, JSON_UNESCAPED_UNICODE));
    }
}
