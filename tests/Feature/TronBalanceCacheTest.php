<?php

namespace Tests\Feature;

use App\Services\Operations\WalletBalanceSnapshot;
use App\Services\Tron\TronService;
use Illuminate\Support\Facades\Cache;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class TronBalanceCacheTest extends TestCase
{
    private const ADDRESS = 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t';

    protected function setUp(): void
    {
        parent::setUp();
        config(['tron_balance.cache_store' => 'array']);
        Cache::store('array')->flush();
    }

    private function service()
    {
        $service = Mockery::mock(TronService::class);
        $this->app->instance(TronService::class, $service);
        return $service;
    }

    public function test_repeated_reads_use_cache_and_preserve_precision_and_zero(): void
    {
        $service = $this->service();
        $service->shouldReceive('exactBalance')->once()->with('TRX', self::ADDRESS)->andReturn('123456789012345678901');
        $service->shouldReceive('exactBalance')->once()->with('USDT', self::ADDRESS)->andReturn('0');
        $reader = app(WalletBalanceSnapshot::class);
        $expected = ['TRX' => '123456789012345.678901', 'USDT' => '0'];
        $this->assertSame($expected, $reader->read('tron', self::ADDRESS));
        $this->assertSame($expected, $reader->read('tron', self::ADDRESS));
    }

    public function test_expired_fresh_value_is_refreshed(): void
    {
        $service = $this->service();
        $service->shouldReceive('exactBalance')->twice()->with('TRX', self::ADDRESS)->andReturn('1000000', '2000000');
        $service->shouldReceive('exactBalance')->twice()->with('USDT', self::ADDRESS)->andReturn('0');
        $reader = app(WalletBalanceSnapshot::class);
        $this->assertSame('1', $reader->read('tron', self::ADDRESS)['TRX']);
        $this->travel(121)->seconds();
        $this->assertSame('2', $reader->read('tron', self::ADDRESS)['TRX']);
    }

    public function test_failed_refresh_returns_stale_only_via_detailed_api_and_throttles_retries(): void
    {
        $service = $this->service();
        $service->shouldReceive('exactBalance')->once()->with('TRX', self::ADDRESS)->andReturn('1234567');
        $service->shouldReceive('exactBalance')->once()->with('TRX', self::ADDRESS)->andThrow(new RuntimeException('RPC unavailable'));
        $service->shouldReceive('exactBalance')->twice()->with('USDT', self::ADDRESS)->andReturn('0');
        $reader = app(WalletBalanceSnapshot::class);
        $first = $reader->readDetailed('tron', self::ADDRESS);
        $this->travel(121)->seconds();
        $stale = $reader->readDetailed('tron', self::ADDRESS);
        $this->assertSame('stale', $stale['TRX']['status']);
        $this->assertSame('1.234567', $stale['TRX']['balance']);
        $this->assertSame($first['TRX']['observed_at'], $stale['TRX']['observed_at']);
        $this->assertSame(['TRX' => null, 'USDT' => '0'], $reader->read('tron', self::ADDRESS));
    }

    public function test_failure_without_prior_data_is_unknown_not_zero(): void
    {
        $service = $this->service();
        $service->shouldReceive('exactBalance')->once()->with('TRX', self::ADDRESS)->andThrow(new RuntimeException('RPC unavailable'));
        $service->shouldReceive('exactBalance')->once()->with('USDT', self::ADDRESS)->andReturn('1000000');
        $reader = app(WalletBalanceSnapshot::class);
        $this->assertSame(['TRX' => null, 'USDT' => '1'], $reader->read('tron', self::ADDRESS));
        $this->assertSame('unavailable', $reader->readDetailed('tron', self::ADDRESS)['TRX']['status']);
    }

    public function test_last_known_value_expires_after_seven_days(): void
    {
        $service = $this->service();
        $service->shouldReceive('exactBalance')->once()->with('TRX', self::ADDRESS)->andReturn('1000000');
        $service->shouldReceive('exactBalance')->once()->with('TRX', self::ADDRESS)->andThrow(new RuntimeException('RPC unavailable'));
        $service->shouldReceive('exactBalance')->twice()->with('USDT', self::ADDRESS)->andReturn('0');
        $reader = app(WalletBalanceSnapshot::class);
        $reader->read('tron', self::ADDRESS);
        $this->travel(604801)->seconds();
        $this->assertSame('unavailable', $reader->readDetailed('tron', self::ADDRESS)['TRX']['status']);
    }

    public function test_inflight_refresh_does_not_duplicate_rpc(): void
    {
        $service = $this->service();
        $service->shouldNotReceive('exactBalance')->with('TRX', self::ADDRESS);
        $service->shouldReceive('exactBalance')->once()->with('USDT', self::ADDRESS)->andReturn('0');
        $key = 'tron:balance:v1:'.hash('sha256', 'TRX:'.self::ADDRESS).':lock';
        $lock = Cache::store('array')->lock($key, 120);
        $this->assertTrue($lock->get());
        try {
            $this->assertNull(app(WalletBalanceSnapshot::class)->read('tron', self::ADDRESS)['TRX']);
        } finally {
            $lock->release();
        }
    }

    public function test_bad_cache_configuration_does_not_flood_rpc(): void
    {
        config(['tron_balance.cache_store' => 'missing-test-cache']);
        $this->service()->shouldNotReceive('exactBalance');
        $this->assertSame(['TRX' => null, 'USDT' => null], app(WalletBalanceSnapshot::class)->read('tron', self::ADDRESS));
    }

    public function test_invalid_address_does_not_call_rpc(): void
    {
        $this->service()->shouldNotReceive('exactBalance');
        $this->assertSame(['TRX' => null, 'USDT' => null], app(WalletBalanceSnapshot::class)->read('tron', 'invalid'));
    }
}
