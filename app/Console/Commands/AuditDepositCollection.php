<?php
namespace App\Console\Commands;

use App\Services\Operations\TransferEvidence;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Read-only inventory. Legacy deposit rows are not proof of receipt. */
class AuditDepositCollection extends Command
{
    protected $signature = 'crypto:audit-deposit-collection {--merchant= : Limit to merchant ID}';
    protected $description = 'Audit legacy TRON deposits without sending funds or changing statuses';

    public function handle(): int
    {
        $merchant = $this->option('merchant');
        if ($merchant !== null && !preg_match('/^[1-9][0-9]{0,17}$/D', (string)$merchant)) {
            $this->error('Invalid merchant ID');
            return self::FAILURE;
        }
        $query = DB::table('merchant_transactions')->where('type_transactions', 1)
            ->where('network', 'tron')->whereIn('status', [2,4]);
        if ($merchant !== null) $query->where('merchant_id', $merchant);
        $counts = [];
        $query->chunkById(100, function ($rows) use (&$counts) {
            foreach ($rows as $row) {
                $reason = $this->classify($row);
                $counts[$reason] = ($counts[$reason] ?? 0) + 1;
            }
        });
        $this->table(['Classification', 'Count'], array_map(fn($k,$v)=>[$k,$v], array_keys($counts), array_values($counts)));
        $this->info('Read-only audit. No funds sent. All legacy deposits require verified incoming evidence.');
        return self::SUCCESS;
    }

    private function classify(object $row): string
    {
        $currency = DB::table('currencies')->where('id', $row->currency_id)->first();
        if (!$currency || $currency->network !== 'tron' || !in_array($currency->name,['TRX','USDT (trc20)'],true)) return 'unsupported_currency';
        $units = TransferEvidence::units((string)$row->sum,6);
        if (!$units || $units === '0') return 'invalid_amount';
        if (!TransferEvidence::tronAddress((string)$row->wallet_to)) return 'invalid_deposit_address';
        $wallets = DB::table('merchant_wallets')->where('merchant_id',$row->merchant_id)->where('network','tron')->where('status',1)->where('number',$row->wallet_to)->get(['id','number']);
        if ($wallets->count() !== 1 || $wallets->first()->number !== $row->wallet_to) return 'deposit_wallet_mismatch';
        $main = DB::table('merchant_wallets')->where('merchant_id',$row->merchant_id)->where('network','tron')->where('status',3)->get(['id','number']);
        if ($main->count() !== 1 || !TransferEvidence::tronAddress($main->first()->number) || $main->first()->number === $row->wallet_to) return 'main_wallet_mismatch';
        $active = DB::table('outgoing_transfer_attempts')->whereIn('active_sender', [hash('sha256','tron:'.$row->wallet_to),hash('sha256','tron:'.$main->first()->number)])->exists();
        return $active ? 'sender_locked' : 'awaiting_verified_incoming_evidence';
    }
}
