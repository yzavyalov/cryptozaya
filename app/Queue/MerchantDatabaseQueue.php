<?php

namespace App\Queue;

use Illuminate\Database\QueryException;
use Illuminate\Queue\DatabaseQueue;

/** Retry only the transport transaction, never the serialized job handler. */
final class MerchantDatabaseQueue extends DatabaseQueue
{
    private const MAX_ATTEMPTS = 6;
    private int $popLockRetries = 0;
    private int $ackLockRetries = 0;

    public function pop($queue = null)
    {
        return $this->retryLock(fn () => parent::pop($queue), false);
    }

    public function deleteReserved($queue, $id)
    {
        $this->retryLock(fn () => parent::deleteReserved($queue, $id), true);
    }

    public function popLockRetryCount(): int
    {
        return $this->popLockRetries;
    }

    public function ackLockRetryCount(): int
    {
        return $this->ackLockRetries;
    }

    private function retryLock(callable $operation, bool $ack): mixed
    {
        for ($attempt = 1; ; ++$attempt) {
            // Never retry inside someone else's transaction. A deadlock may
            // have invalidated that entire transaction, not just this call.
            $outerLevel = $this->database->transactionLevel();
            try {
                return $operation();
            } catch (QueryException $e) {
                if ($outerLevel !== 0 || $this->database->transactionLevel() !== 0
                    || $attempt >= self::MAX_ATTEMPTS
                    || !in_array((int) ($e->errorInfo[1] ?? 0), [1205, 1213], true)) {
                    throw $e;
                }
                if ($ack) ++$this->ackLockRetries;
                else ++$this->popLockRetries;
                usleep(random_int(10000, 30000) * $attempt);
            }
        }
    }
}
