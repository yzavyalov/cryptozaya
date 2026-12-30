<?php

namespace Tests\Feature;

use App\Services\Operations\OutgoingPreflight;
use App\Services\Operations\OutgoingTransferService;
use App\Services\Operations\WithdrawalAuthorization;
use App\Services\Operations\WithdrawalChallengeRequired;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class ManualWithdrawalChallengeTest extends TestCase
{
    private int $broadcasts = 0;

    private string $sender =
        '0x1111111111111111111111111111111111111111';

    private string $recipient =
        '0x2222222222222222222222222222222222222222';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'manual_withdrawal_test',
            'database.connections.manual_withdrawal_test' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'prefix' => '',
                'foreign_key_constraints' => true,
            ],
        ]);

        DB::purge('manual_withdrawal_test');

        Schema::create('wallets', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('storage_type');
            $table->string('network');
            $table->string('number');
            $table->text('privateKey')->nullable();
            $table->boolean('is_hidden')->default(false);
        });

        (require database_path(
            'migrations/2026_12_15_200000_create_outgoing_transfer_attempts_table.php'
        ))->up();

        DB::table('wallets')->insert([
            'id' => 1,
            'user_id' => 10,
            'storage_type' => 'hot',
            'network' => 'ethereum',
            'number' => $this->sender,
            'privateKey' => 'fixture-only',
            'is_hidden' => false,
        ]);

        $this->app->instance(
            OutgoingPreflight::class,
            new class {
                public bool $reject = false;

                public function check(
                    string $network,
                    string $asset,
                    string $from,
                    string $to,
                    string $amount
                ): string {
                    if ($this->reject) {
                        throw new RuntimeException(
                            'Simulated preflight failure.'
                        );
                    }

                    return '10000000000000000000';
                }
            }
        );

        $this->app->instance(
            WithdrawalAuthorization::class,
            new class {
                public function authorize(
                    int $userId,
                    string $fingerprint,
                    string $units,
                    string $balance,
                    string $answer
                ): void {
                    if ($answer !== 'fixture-correct') {
                        throw new WithdrawalChallengeRequired(
                            'Fixture question?',
                            'Authorization required.'
                        );
                    }
                }
            }
        );
    }

    protected function tearDown(): void
    {
        DB::purge('manual_withdrawal_test');

        parent::tearDown();
    }

    private function submit(
        string $id,
        string $answer,
        bool $uncertain = false
    ): array {
        return app(OutgoingTransferService::class)->submit(
            $id,
            10,
            'wallet',
            1,
            'ethereum',
            'ETH',
            $this->recipient,
            '1',
            function ($wallet) use ($id, $uncertain) {
                ++$this->broadcasts;

                $this->assertSame(0, DB::transactionLevel());

                $row = DB::table('outgoing_transfer_attempts')
                    ->where('id', $id)
                    ->first();

                $this->assertNotNull($row);
                $this->assertSame('processing', $row->status);
                $this->assertNotNull($row->active_sender);

                if ($uncertain) {
                    throw new RuntimeException(
                        'Simulated network timeout.'
                    );
                }

                return [
                    'hash' => '0x'.str_repeat('a', 64),
                ];
            },
            $answer
        );
    }

    public function test_challenge_does_not_create_failed_payment(): void
    {
        $id = (string) Str::uuid();

        foreach (['', 'incorrect-answer'] as $answer) {
            try {
                $this->submit($id, $answer);

                $this->fail('Authorization challenge expected.');
            } catch (WithdrawalChallengeRequired $e) {
                $this->assertSame(
                    'Fixture question?',
                    $e->question
                );
            }

            $this->assertSame(
                0,
                DB::table('outgoing_transfer_attempts')->count()
            );

            $this->assertSame(0, $this->broadcasts);
        }

        $this->submit($id, 'fixture-correct');

        $this->assertSame(
            1,
            DB::table('outgoing_transfer_attempts')->count()
        );

        $row = DB::table('outgoing_transfer_attempts')->first();

        $this->assertSame($id, $row->id);
        $this->assertSame('submitted', $row->status);
        $this->assertSame(
            '0x'.str_repeat('a', 64),
            $row->tx_hash
        );

        $this->assertNotNull($row->active_sender);
        $this->assertSame(1, $this->broadcasts);

        try {
            $this->submit($id, 'fixture-correct');

            $this->fail('Duplicate submission was accepted.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString(
                'Operation already exists',
                $e->getMessage()
            );
        }

        $this->assertSame(1, $this->broadcasts);
        $this->assertSame(
            1,
            DB::table('outgoing_transfer_attempts')->count()
        );
    }

    public function test_real_preflight_failure_remains_in_journal(): void
    {
        app(OutgoingPreflight::class)->reject = true;

        try {
            $this->submit(
                (string) Str::uuid(),
                'fixture-correct'
            );

            $this->fail('Preflight rejection expected.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString(
                'Preflight rejected',
                $e->getMessage()
            );
        }

        $row = DB::table('outgoing_transfer_attempts')->first();

        $this->assertNotNull($row);
        $this->assertSame('failed', $row->status);
        $this->assertNull($row->active_sender);
        $this->assertNull($row->tx_hash);
        $this->assertSame(0, $this->broadcasts);
    }

    public function test_uncertain_broadcast_retains_sender_lock(): void
    {
        $id = (string) Str::uuid();

        try {
            $this->submit($id, 'fixture-correct', true);

            $this->fail('Uncertain submission expected.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString(
                'Submission uncertain',
                $e->getMessage()
            );
        }

        $row = DB::table('outgoing_transfer_attempts')->first();

        $this->assertNotNull($row);
        $this->assertSame('unknown', $row->status);
        $this->assertNotNull($row->active_sender);
        $this->assertSame(1, $this->broadcasts);
    }
}
