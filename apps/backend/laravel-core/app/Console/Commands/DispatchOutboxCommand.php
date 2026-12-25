<?php

namespace App\Console\Commands;

use App\Shared\Infrastructure\OutboxDispatcher;
use Illuminate\Console\Command;

class DispatchOutboxCommand extends Command
{
    protected $signature = 'payflow:outbox-dispatch
                            {--limit= : Maximum rows to claim in one batch}
                            {--loop : Keep polling until the process is stopped}';

    protected $description = 'Claim committed outbox events and dispatch them to the webhook engine';

    public function handle(OutboxDispatcher $dispatcher): int
    {
        $limit = $this->option('limit');
        $batch = $limit !== null && $limit !== '' ? (int) $limit : null;

        do {
            $claimed = $dispatcher->dispatchBatch($batch);
            if ($claimed > 0) {
                $this->info("Dispatched {$claimed} outbox event(s).");
            }

            if (! $this->option('loop')) {
                break;
            }

            sleep($claimed > 0 ? 1 : 2);
        } while (true);

        return self::SUCCESS;
    }
}
