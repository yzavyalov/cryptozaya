<?php

namespace Tests\Feature;

use App\Queue\MerchantDatabaseQueue;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Queue;
use Mockery;
use PDOException;
use Tests\TestCase;

final class MerchantDatabaseQueueTest extends TestCase
{
    private function syntheticLockException(int $code): QueryException
    {
        $previous = new PDOException('Synthetic lock/error');
        $previous->errorInfo = [$code === 1213 ? '40001' : 'HY000', $code, 'Synthetic error'];
        return new QueryException('merchant-queue-test', 'delete from jobs where id = ?', [1], $previous);
    }

    private function newTransportForTest(Connection $db): MerchantDatabaseQueue
    {
        return new MerchantDatabaseQueue($db, 'jobs', 'merchant-processing', 180, false);
    }

    public function test_dedicated_driver_resolves_without_changing_normal_queue(): void
    {
        config(['database.connections.merchant_queue_test'=>[
            'driver'=>'sqlite','database'=>':memory:','prefix'=>'',
        ],'database.default'=>'merchant_queue_test']);
        $this->assertInstanceOf(MerchantDatabaseQueue::class,Queue::connection('merchant-processing'));
        $this->assertSame('database',config('queue.connections.database.driver'));
    }

    public function test_ack_retries_only_the_failed_delete_transaction(): void
    {
        $db=Mockery::mock(Connection::class);
        $db->shouldReceive('transactionLevel')->andReturn(0);
        $db->shouldReceive('transaction')->once()->ordered()->andThrow($this->syntheticLockException(1213));
        $db->shouldReceive('transaction')->once()->ordered()->andReturnNull();
        $queue=$this->newTransportForTest($db);
        $queue->deleteReserved('merchant-credit-tron',1);
        $this->assertSame(1,$queue->ackLockRetryCount());
        $this->assertSame(0,$queue->popLockRetryCount());
    }

    public function test_pop_retries_lock_timeout(): void
    {
        $db=Mockery::mock(Connection::class);
        $db->shouldReceive('transactionLevel')->andReturn(0);
        $db->shouldReceive('transaction')->once()->ordered()->andThrow($this->syntheticLockException(1205));
        $db->shouldReceive('transaction')->once()->ordered()->andReturnNull();
        $queue=$this->newTransportForTest($db);
        $this->assertNull($queue->pop('merchant-credit-tron'));
        $this->assertSame(1,$queue->popLockRetryCount());
        $this->assertSame(0,$queue->ackLockRetryCount());
    }

    public function test_other_database_errors_are_not_retried(): void
    {
        $db=Mockery::mock(Connection::class);
        $db->shouldReceive('transactionLevel')->andReturn(0);
        $error=$this->syntheticLockException(1062);
        $db->shouldReceive('transaction')->once()->andThrow($error);
        $queue=$this->newTransportForTest($db);
        try {
            $queue->deleteReserved('merchant-credit-ethereum',1);
            $this->fail('Expected database failure');
        } catch (QueryException $e) {
            $this->assertSame($error,$e);
            $this->assertSame(0,$queue->ackLockRetryCount());
        }
    }

    public function test_nested_transaction_is_not_retried(): void
    {
        $db=Mockery::mock(Connection::class);
        $db->shouldReceive('transactionLevel')->andReturn(1);
        $db->shouldReceive('transaction')->once()->andThrow($this->syntheticLockException(1213));
        $queue=$this->newTransportForTest($db);
        $this->expectException(QueryException::class);
        $queue->deleteReserved('merchant-credit-tron',1);
    }

    public function test_persistent_lock_errors_have_a_retry_bound(): void
    {
        $db=Mockery::mock(Connection::class);
        $db->shouldReceive('transactionLevel')->andReturn(0);
        $error=$this->syntheticLockException(1213);
        $db->shouldReceive('transaction')->times(6)->andThrow($error);
        $queue=$this->newTransportForTest($db);
        try {
            $queue->deleteReserved('merchant-credit-tron',1);
            $this->fail('Expected bounded retry exhaustion');
        } catch (QueryException $e) {
            $this->assertSame($error,$e);
            $this->assertSame(5,$queue->ackLockRetryCount());
        }
    }
}
