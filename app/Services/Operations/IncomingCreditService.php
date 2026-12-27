<?php
namespace App\Services\Operations;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class IncomingCreditService
{
    public static function addressMatches(string $network, string $a, string $b): bool
    {
        return match($network) {
            'ethereum' => preg_match('/^0x[0-9a-fA-F]{40}$/D',$a) && strtolower($a)===strtolower($b),
            'tron' => $a===$b && strlen($a)===34 && TransferEvidence::tronAddress($a)!==null,
            default => false,
        };
    }

    public static function amountMatches(object $event, string $amount): bool
    {
        $decimals=$event->asset==='ETH'?18:6;
        return (int)$event->decimals===$decimals && $event->amount_units!=='0'
            && TransferEvidence::units($amount,$decimals)===$event->amount_units;
    }

    // Explicit operator action only. Never adds to the live on-chain balance.
    public function credit(int $eventId, ?int $merchantTransactionId=null): string
    {
        // Explicit operator action for registered API orders uses the same attribution and deduplication rules.
        if ($merchantTransactionId !== null
            && DB::table('merchant_deposit_requests')->where('merchant_transaction_id', $merchantTransactionId)->exists()) {
            $result = app(MerchantDepositProcessor::class)->process($eventId, $merchantTransactionId);
            if (!in_array($result, ['credited', 'already_credited'], true)) throw new RuntimeException('Deposit requires review or verification');
            return $result === 'already_credited' ? 'already credited' : 'credited';
        }
        return DB::transaction(function () use ($eventId,$merchantTransactionId) {
            $event=DB::table('incoming_transfer_events')->where('id',$eventId)->lockForUpdate()->first();
            if (!$event) throw new RuntimeException('Event not found');
            $existing=DB::table('incoming_transfer_credits')->where('incoming_transfer_event_id',$eventId)->first();
            if ($existing) {
                if ($event->status!=='credited' || ($existing->merchant_transaction_id===null?null:(int)$existing->merchant_transaction_id)!==$merchantTransactionId) throw new RuntimeException('Credit conflict');
                return 'already credited';
            }
            CreditBoundary::assertAllowed($event);
            if ($event->status!=='verified') throw new RuntimeException('Event is not verified');
            if (!in_array($event->asset,match($event->network){'ethereum'=>['ETH','USDT','USDC'],'tron'=>['TRX','USDT'],default=>[]},true)) throw new RuntimeException('Unsupported asset');
            if (!preg_match('/^[1-9][0-9]{0,77}$/D',$event->amount_units) || (int)$event->decimals!==($event->asset==='ETH'?18:6)) throw new RuntimeException('Invalid units');
            $matches=[];
            foreach (['wallets'=>'manual','merchant_wallets'=>'merchant'] as $table=>$type) {
                $q=DB::table($table)->where('network',$event->network);
                if ($event->network==='ethereum') $q->whereRaw('LOWER(number) = ?', [strtolower($event->recipient)]);
                else $q->where('number',$event->recipient);
                foreach ($q->lockForUpdate()->get(['id','number',...($type==='manual'?['user_id']:['merchant_id','merchant_user_id','merchant_transaction_id','status'])]) as $wallet) {
                    if (self::addressMatches($event->network,$wallet->number,$event->recipient)) $matches[]=[$type,$wallet];
                }
            }
            if (count($matches)!==1) throw new RuntimeException('Recipient missing or ambiguous');
            [$type,$wallet]=$matches[0];
            $merchantId=null; $userId=null;
            if ($type==='manual') {
                if ($merchantTransactionId!==null) throw new RuntimeException('Unexpected merchant transaction');
                $userId=$wallet->user_id;
            } else {
                if ($merchantTransactionId===null || (int)$wallet->status!==1) throw new RuntimeException('Explicit deposit transaction required');
                $merchantId=$wallet->merchant_id;
                $tx=DB::table('merchant_transactions')->where('id',$merchantTransactionId)->lockForUpdate()->first();
                if (!$tx || (int)$tx->merchant_id!==(int)$merchantId || (int)$tx->type_transactions!==1 || (int)$tx->status!==1 || $tx->network!==$event->network || !self::addressMatches($event->network,$tx->wallet_to,$event->recipient) || $wallet->merchant_transaction_id===null || $wallet->merchant_user_id===null || (string)$tx->merchant_system_transaction_id!==(string)$wallet->merchant_transaction_id || (string)$tx->merchant_system_user_id!==(string)$wallet->merchant_user_id || !self::amountMatches($event,(string)$tx->sum)) throw new RuntimeException('Deposit does not match');
                $currency=DB::table('currencies')->where('id',$tx->currency_id)->first();
                if (!$currency || $currency->network!==$event->network || CurrencyService::curencyForTronBlockchain($currency->name)!==$event->asset) throw new RuntimeException('Currency mismatch');
                if (DB::table('incoming_transfer_credits')->where('merchant_transaction_id',$merchantTransactionId)->exists()) throw new RuntimeException('Deposit already credited');
                DB::table('merchant_transactions')->where('id',$tx->id)->update(['status'=>2,'wallet_from'=>$event->sender,'updated_at'=>now()]);
                app(MerchantCallbackOutbox::class)->enqueue($tx,'deposit.confirmed',$event->tx_hash,(string)$tx->sum,$event->asset);
            }
            DB::table('incoming_transfer_credits')->insert(['incoming_transfer_event_id'=>$eventId,'wallet_type'=>$type,'wallet_id'=>$wallet->id,'user_id'=>$userId,'merchant_id'=>$merchantId,'merchant_transaction_id'=>$merchantTransactionId,'network'=>$event->network,'asset'=>$event->asset,'amount_units'=>$event->amount_units,'decimals'=>$event->decimals,'created_at'=>now(),'updated_at'=>now()]);
            DB::table('incoming_transfer_events')->where('id',$eventId)->update(['status'=>'credited','updated_at'=>now()]);
            return 'credited';
        },3);
    }
}
