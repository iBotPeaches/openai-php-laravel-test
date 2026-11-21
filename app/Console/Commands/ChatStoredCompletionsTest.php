<?php

namespace App\Console\Commands;

use App\Console\Concerns\RetriesUntilReady;
use Illuminate\Console\Command;
use OpenAI\Contracts\ClientContract;
use OpenAI\Exceptions\ErrorException;
use OpenAI\Responses\Chat\CreateResponse;
use OpenAI\Responses\Chat\DeleteResponse;
use OpenAI\Responses\Chat\ListResponse;

class ChatStoredCompletionsTest extends Command
{
    use RetriesUntilReady;

    protected $signature = 'app:chat-stored-completions-test
        {--model=gpt-4o-mini}
        {--id= : Use an already stored completion instead of creating new ones}
        {--keep : Skip deleting the completions at the end}';

    protected $description = 'Test stored chat completions: create with store, retrieve, update metadata, list with filters and pagination, then delete.';

    public function handle(ClientContract $client): int
    {
        // Storing a completion can take several minutes on some projects,
        // so --id runs the read, update, list and delete steps against one that is already stored.
        if ($id = $this->option('id')) {
            $this->info('--- Retrieve ---');
            $retrieved = $client->chat()->retrieve($id);
            $this->printCompletion($retrieved);
            $this->check('retrieved id matches', $retrieved->id === $id);

            $run = $retrieved->metadata['run'] ?? 'run-'.bin2hex(random_bytes(4));
            $ids = [$id];
        } else {
            // A unique tag keeps the list filter to the completions of this run.
            $run = 'run-'.bin2hex(random_bytes(4));

            $this->info('--- Create (store: true) ---');
            $ids = [];
            foreach (['greeting' => 'Say hello in French.', 'farewell' => 'Say goodbye in French.'] as $topic => $prompt) {
                $completion = $client->chat()->create([
                    'model' => $this->option('model'),
                    'store' => true,
                    'metadata' => ['run' => $run, 'topic' => $topic],
                    'messages' => [['role' => 'user', 'content' => $prompt]],
                ]);
                $this->printCompletion($completion);
                $ids[] = $completion->id;
            }

            // Stored completions can take a moment before they are readable,
            // so back off 1s, 2s, 4s, 8s, then 15s for about a minute in total.
            $this->newLine();
            $this->info('--- Retrieve ---');
            $retrieved = $this->eventually(
                fn (): CreateResponse => $client->chat()->retrieve($ids[0]),
                retryIf: fn (ErrorException $e): bool => $e->getStatusCode() === 404,
                attempts: 8,
                seconds: 1,
                backoff: 2,
                maxSeconds: 15,
            );
            $this->printCompletion($retrieved);
            $this->check('retrieved id matches', $retrieved->id === $ids[0]);
            $this->check('retrieved metadata matches', $retrieved->metadata === ['run' => $run, 'topic' => 'greeting']);
        }

        $this->newLine();
        $this->info('--- Update metadata ---');
        $updated = $client->chat()->update($ids[0], [
            'metadata' => ['run' => $run, 'topic' => 'faq', 'reviewed' => 'yes'],
        ]);
        $this->printCompletion($updated);
        $this->check('updated metadata', $updated->metadata === ['run' => $run, 'topic' => 'faq', 'reviewed' => 'yes']);

        $this->newLine();
        $this->info('--- List filtered by metadata ---');
        $list = $this->eventually(
            fn (): ListResponse => $client->chat()->list(['metadata' => ['run' => $run], 'limit' => 10]),
            fn (ListResponse $list): bool => count($list->data) >= count($ids),
            attempts: 8,
            seconds: 1,
            backoff: 2,
            maxSeconds: 15,
        );
        $this->printList($list);
        $this->check('all completions listed', array_diff($ids, $this->ids($list)) === []);

        $this->newLine();
        $this->info('--- List filtered by model + metadata topic ---');
        $topicList = $this->eventually(
            fn (): ListResponse => $client->chat()->list([
                'model' => $retrieved->model,
                'metadata' => ['run' => $run, 'topic' => 'faq'],
            ]),
            fn (ListResponse $list): bool => count($list->data) === 1,
            attempts: 8,
            seconds: 1,
            backoff: 2,
            maxSeconds: 15,
        );
        $this->printList($topicList);
        $this->check('only the updated completion listed', $this->ids($topicList) === [$ids[0]]);

        $this->newLine();
        $this->info('--- List pagination (limit 1, order asc, after) ---');
        $page1 = $client->chat()->list(['metadata' => ['run' => $run], 'limit' => 1, 'order' => 'asc']);
        $this->printList($page1);
        if (count($list->data) < 2) {
            $this->check('page 1 has no more', ! $page1->hasMore);
            $this->comment('Skipping page 2: only one completion is stored for this run.');
        } else {
            $this->check('page 1 has more', $page1->hasMore);
            $page2 = $client->chat()->list(['metadata' => ['run' => $run], 'limit' => 1, 'order' => 'asc', 'after' => $page1->lastId]);
            $this->printList($page2);
            $this->check('page 2 differs from page 1', $page2->firstId !== null && $page2->firstId !== $page1->firstId);
        }

        if ($this->option('keep')) {
            $this->newLine();
            $this->comment('Skipping delete (--keep).');

            return self::SUCCESS;
        }

        $this->newLine();
        $this->info('--- Delete ---');
        foreach ($ids as $id) {
            $deleted = $client->chat()->delete($id);
            $this->printDeleted($deleted);
            $this->check('deleted '.$id, $deleted->deleted && $deleted->id === $id);
        }

        $this->newLine();
        $this->info('--- Retrieve after delete (expect 404) ---');
        try {
            $client->chat()->retrieve($ids[0]);
            $this->error('Retrieve after delete unexpectedly succeeded.');
        } catch (ErrorException $e) {
            $this->info('error ('.$e->getStatusCode().'): '.$e->getMessage());
        }

        return self::SUCCESS;
    }

    /**
     * @return array<int, string>
     */
    private function ids(ListResponse $list): array
    {
        return array_map(fn (CreateResponse $item): string => $item->id, $list->data);
    }

    private function printCompletion(CreateResponse $completion): void
    {
        $this->info('id: '.$completion->id.' / object: '.$completion->object.' / model: '.$completion->model);
        $this->info('content: '.var_export($completion->choices[0]->message->content ?? null, true));
        $this->info('metadata: '.json_encode($completion->metadata));
        $this->info('usage: '.json_encode($completion->usage?->toArray()));

        // Array access mirrors the properties, and toArray() should rebuild losslessly.
        $this->info('metadata via array access: '.json_encode($completion['metadata'] ?? null));
        $rebuilt = CreateResponse::from($completion->toArray(), $completion->meta());
        $this->info('toArray round trip: '.($rebuilt->toArray() === $completion->toArray() ? 'ok' : 'MISMATCH'));
    }

    private function printList(ListResponse $list): void
    {
        $this->info('object: '.$list->object.' / count: '.count($list->data).' / has_more: '.var_export($list->hasMore, true));
        $this->info('first_id: '.var_export($list->firstId, true).' / last_id: '.var_export($list->lastId, true));
        foreach ($list->data as $item) {
            $this->line('  - '.$item->id.' '.json_encode($item->metadata));
        }

        $rebuilt = ListResponse::from($list->toArray(), $list->meta());
        $this->info('toArray round trip: '.($rebuilt->toArray() === $list->toArray() ? 'ok' : 'MISMATCH'));
    }

    private function printDeleted(DeleteResponse $deleted): void
    {
        $this->info('id: '.$deleted->id.' / object: '.$deleted->object.' / deleted: '.var_export($deleted->deleted, true));
        $this->info('request id: '.var_export($deleted->meta()->requestId, true));
    }

    private function check(string $label, bool $passed): void
    {
        $passed ? $this->info('✔ '.$label) : $this->error('✘ '.$label);
    }
}
