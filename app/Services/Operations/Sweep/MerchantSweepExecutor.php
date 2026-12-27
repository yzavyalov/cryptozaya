<?php

namespace App\Services\Operations\Sweep;

use App\Services\Operations\CreditBoundary;
use App\Services\Operations\Fees\MerchantFeeLiabilities;
use App\Services\Operations\CurrencyService;
use App\Services\Operations\IncomingCreditService;
use App\Services\Operations\OutgoingPreflight;
use App\Services\Operations\OutgoingReconciliationService;
use App\Services\Operations\TransferForm;
use App\Services\Operations\WalletBalanceSnapshot;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * One durable operation per batch/purpose. Never rebuild a transaction after its
 * hash is persisted; never automatically broadcast again after a claim.
 */
final class MerchantSweepExecutor
{
    public const SOURCE = 'merchant_sweep';
    public const SIGNING = 'sweep_signing';
    public const SIGNED = 'sweep_signed';
    public const UNKNOWN = 'sweep_unknown';
    public const SUBMITTED = 'sweep_submitted';

    public function __construct(private MerchantSweepGateway $gateway, private MerchantSweepQuoter $quoter,
        private OutgoingReconciliationService $evidence) {}

    public static function enabled(): bool
    {
        return config('merchant_processing.enabled') === true && config('merchant_processing.sweep_planning') === true
            && config('merchant_processing.sweep_execution') === true && MerchantSweepPlanner::floor() !== null;
    }

    private function batch(string $id, bool $lock = false): ?object
    {
        return DB::table('merchant_sweep_batches')->where('id',$id)->when($lock, fn ($q) => $q->lockForUpdate())->first();
    }

    private function transfer(string $batchId, string $purpose, bool $lock = false): ?object
    {
        return DB::table('merchant_sweep_transfers as t')->join('outgoing_transfer_attempts as o','o.id','=','t.id')
            ->where('t.sweep_batch_id',$batchId)->where('t.purpose',$purpose)
            ->when($lock, fn ($q) => $q->lockForUpdate())
            ->first(['o.*','t.sweep_batch_id','t.purpose','t.amount_units','t.max_fee_units','t.signed_payload',
                't.signed_at','t.broadcast_claimed_at','t.finalized_at']);
    }

    private function updateBatch(object $batch, array $fields): void
    {
        DB::table('merchant_sweep_batches')->where('id',$batch->id)->update($fields+['updated_at'=>now()]);
    }

    private function review(object $batch, string $reason): string
    {
        // Keep the deposit reservation. A confirmed failure is not proof of collection.
        $this->updateBatch($batch,['state'=>'review','last_result'=>$reason]);
        return 'review';
    }

    private function identity(object $batch): bool
    {
        if (!in_array($batch->network,['ethereum','tron'],true) || (int)$batch->active_wallet_id !== (int)$batch->source_wallet_id
            || $batch->source_address === $batch->main_address) return false;
        $merchant = DB::table('merchants')->where('id',$batch->merchant_id)->lockForUpdate()->first(['id','status']);
        if (!$merchant || (int)$merchant->status !== 2) return false;
        $wallets = [];
        foreach ([[$batch->source_wallet_id,1,$batch->source_address],[$batch->main_wallet_id,3,$batch->main_address]] as [$id,$role,$address]) {
            $wallet = DB::table('merchant_wallets')->where('id',$id)->lockForUpdate()->first();
            if (!$wallet || (int)$wallet->merchant_id !== (int)$batch->merchant_id || $wallet->network !== $batch->network
                || (int)$wallet->status !== $role || MerchantSweepWallets::uniqueAddress($wallet) !== $address) return false;
            $wallets[$role] = $wallet;
        }
        if (DB::table('merchant_wallets')->where('merchant_id',$batch->merchant_id)->where('network',$batch->network)
            ->where('status',3)->count() !== 1) return false;
        $order = DB::table('merchant_transactions')->where('id',$batch->merchant_transaction_id)->lockForUpdate()->first();
        if (!$order || (int)$order->merchant_id !== (int)$batch->merchant_id || (int)$order->type_transactions !== 1
            || !in_array((int)$order->status,[1,2],true) || $order->network !== $batch->network
            || !IncomingCreditService::addressMatches($batch->network,$order->wallet_to,$batch->source_address)
            || (string)$order->merchant_system_transaction_id !== (string)$wallets[1]->merchant_transaction_id
            || (string)$order->merchant_system_user_id !== (string)$wallets[1]->merchant_user_id) return false;
        $request = DB::table('merchant_deposit_requests')->where('merchant_id',$batch->merchant_id)
            ->where('merchant_transaction_id',$order->id)->first();
        $currency = DB::table('currencies')->where('id',$order->currency_id)->first();
        if (!$request || !$currency || $currency->network !== $batch->network
            || CurrencyService::curencyForTronBlockchain($currency->name) !== $batch->asset
            || (int)$batch->decimals !== ($batch->asset==='ETH'?18:6)) return false;
        $floor = MerchantSweepPlanner::floor();
        $boundary = DB::table('crypto_scan_boundaries')->where('network',$batch->network)->first();
        if ($floor === null || !$boundary || (int)$boundary->first_credit_block <= 0) return false;
        $credits = DB::table('merchant_sweep_receipts as r')
            ->join('incoming_transfer_credits as c','c.id','=','r.incoming_transfer_credit_id')
            ->join('incoming_transfer_events as e','e.id','=','c.incoming_transfer_event_id')
            ->where('r.sweep_batch_id',$batch->id)
            ->get(['c.*','r.amount_units as reserved_units','e.status as event_status','e.amount_units as event_units',
                'e.network as event_network','e.asset as event_asset','e.decimals as event_decimals','e.recipient as event_recipient',
                'e.sender as event_sender','e.block_number as event_block']);
        if ($credits->isEmpty() || $credits->count() !== (int)$batch->receipt_count || $credits->count() > 500) return false;
        $sum = '0';
        foreach ($credits as $credit) {
            if ((int)$credit->id < (int)$floor || $credit->wallet_type !== 'merchant' || $credit->user_id !== null
                || (int)$credit->merchant_id !== (int)$batch->merchant_id || (int)$credit->wallet_id !== (int)$batch->source_wallet_id
                || (int)$credit->merchant_transaction_id !== (int)$batch->merchant_transaction_id
                || $credit->network !== $batch->network || $credit->asset !== $batch->asset || (int)$credit->decimals !== (int)$batch->decimals
                || $credit->event_status !== 'credited' || $credit->event_network !== $batch->network || $credit->event_asset !== $batch->asset
                || (int)$credit->event_decimals !== (int)$batch->decimals || $credit->amount_units !== $credit->reserved_units
                || $credit->event_units !== $credit->reserved_units || !preg_match('/^[1-9][0-9]{0,77}$/D',$credit->reserved_units)
                || !IncomingCreditService::addressMatches($batch->network,$batch->source_address,$credit->event_recipient)
                || !CreditBoundary::allows($batch->network,(int)$credit->event_block,(int)$boundary->first_credit_block)
                || MerchantSweepWallets::addressQuery('merchant_wallets',$batch->network,$credit->event_sender)->first(['id'])) return false;
            $sum = ExactUnits::add($sum,$credit->reserved_units);
        }
        return $sum === $batch->principal_units;
    }

    private function intent(object $transfer): array
    {
        $asset = $transfer->asset;
        $amount = WalletBalanceSnapshot::decimal($transfer->amount_units,$asset==='ETH'?18:6);
        TransferForm::validate($transfer->network,$asset,$amount,$transfer->recipient);
        return ['network'=>$transfer->network,'asset'=>$asset,'sender'=>$transfer->sender,'recipient'=>$transfer->recipient,
            'amount'=>$amount,'maxFeeUnits'=>OutgoingPreflight::integer($transfer->max_fee_units)];
    }

    private function fingerprint(string $batch, string $purpose, array $intent): string
    {
        return hash('sha256',json_encode([$batch,$purpose,$intent],JSON_THROW_ON_ERROR));
    }

    private function senderLock(string $network,string $address): string
    {
        return hash('sha256',$network.':'.$address);
    }

    private function matches(object $batch, object $transfer): bool
    {
        $fund = $transfer->purpose === 'funding';
        if (!$fund && $transfer->purpose !== 'sweep') return false;
        $native = $batch->network==='ethereum'?'ETH':'TRX';
        $expectedAmount = $fund ? $batch->funding_units : $batch->principal_units;
        $expectedCap = $fund ? $batch->funding_fee_units : $batch->sweep_fee_units;
        return $batch->state === ($fund?'funding':'sweeping')
            && (int)$batch->active_wallet_id === (int)$batch->source_wallet_id
            && $transfer->source === self::SOURCE && $transfer->wallet_type === 'merchant_wallet'
            && (int)$transfer->merchant_id === (int)$batch->merchant_id && $transfer->merchant_transaction_id === null
            && $transfer->network === $batch->network && $transfer->asset === ($fund?$native:$batch->asset)
            && (int)$transfer->wallet_id === (int)($fund?$batch->main_wallet_id:$batch->source_wallet_id)
            && $transfer->sender === ($fund?$batch->main_address:$batch->source_address)
            && $transfer->recipient === ($fund?$batch->source_address:$batch->main_address)
            && $transfer->amount_units === $expectedAmount && $transfer->max_fee_units === $expectedCap
            && $transfer->active_sender === $this->senderLock($transfer->network,$transfer->sender)
            && hash_equals($transfer->request_hash,$this->fingerprint($batch->id,$transfer->purpose,$this->intent($transfer)));
    }

    private function fresh(object $batch): bool
    {
        return $batch->quote_expires_at !== null && Carbon::parse($batch->quote_expires_at)->gt(now());
    }

    private function claim(string $id): string
    {
        return DB::transaction(function () use ($id) {
            $batch = $this->batch($id,true);
            if (!$batch || !in_array($batch->state,['ready_for_funding','ready_for_sweep'],true)) return 'retry';
            if (!$this->fresh($batch)) return 'retry';
            if (!$this->identity($batch)) return $this->review($batch,'identity_changed');
            $fund = $batch->state === 'ready_for_funding';
            $purpose = $fund?'funding':'sweep';
            if ($fund && $this->transfer($id,'funding',true)) return $this->review($batch,'funding_already_attempted');
            if ($this->transfer($id,$purpose,true)) return $this->review($batch,'transfer_already_exists');
            $sender = $fund?$batch->main_address:$batch->source_address;
            $recipient = $fund?$batch->source_address:$batch->main_address;
            $walletId = $fund?$batch->main_wallet_id:$batch->source_wallet_id;
            // Do not fund a deposit address that already has an unresolved outgoing payment.
            foreach (array_unique([$sender,$batch->source_address]) as $address) {
                if (DB::table('outgoing_transfer_attempts')->where('active_sender',$this->senderLock($batch->network,$address))->lockForUpdate()->first(['id'])) return 'retry';
            }
            $senderWallet=DB::table('merchant_wallets')->where('id',$walletId)->lockForUpdate()->first();
            \App\Services\Operations\Balances\MerchantPayoutReservations::guardWallet($senderWallet);
            $asset = $fund?($batch->network==='ethereum'?'ETH':'TRX'):$batch->asset;
            $units = OutgoingPreflight::integer($fund?$batch->funding_units:$batch->principal_units);
            $fee = OutgoingPreflight::integer($fund?$batch->funding_fee_units:$batch->sweep_fee_units);
            $amount = WalletBalanceSnapshot::decimal($units,$asset==='ETH'?18:6);
            TransferForm::validate($batch->network,$asset,$amount,$recipient);
            if ($fee==='0' || ($fund && $units==='0')) return $this->review($batch,'invalid_transfer_amount');
            if ($fund) {
                $main=DB::table('merchant_wallets')->where('id',$walletId)->lockForUpdate()->first();
                if (MerchantFeeLiabilities::applies($main)) {
                    MerchantFeeLiabilities::assertFunds($main,$asset,OutgoingPreflight::describe($batch->network,$asset,$units,
                        $batch->main_native_units,$batch->main_native_units,$fee));
                }
            }
            $intent = ['network'=>$batch->network,'asset'=>$asset,'sender'=>$sender,'recipient'=>$recipient,'amount'=>$amount,'maxFeeUnits'=>$fee];
            $operation = (string) Str::uuid();
            DB::table('outgoing_transfer_attempts')->insert([
                'id'=>$operation,'user_id'=>null,'source'=>self::SOURCE,'merchant_id'=>$batch->merchant_id,
                'merchant_transaction_id'=>null,'wallet_type'=>'merchant_wallet','wallet_id'=>$walletId,
                'network'=>$batch->network,'sender'=>$sender,'recipient'=>$recipient,'asset'=>$asset,'amount'=>$amount,
                'request_hash'=>$this->fingerprint($id,$purpose,$intent),'status'=>self::SIGNING,
                'active_sender'=>$this->senderLock($batch->network,$sender),'created_at'=>now(),'updated_at'=>now(),
            ]);
            DB::table('merchant_sweep_transfers')->insert([
                'id'=>$operation,'sweep_batch_id'=>$id,'purpose'=>$purpose,'amount_units'=>$units,'max_fee_units'=>$fee,
                'created_at'=>now(),'updated_at'=>now(),
            ]);
            $this->updateBatch($batch,['state'=>$fund?'funding':'sweeping','last_result'=>'sender_reserved']);
            return 'retry';
        },3);
    }

    private function validHash(string $network, mixed $hash): bool
    {
        return is_string($hash) && preg_match($network==='ethereum'?'/^0x[a-f0-9]{64}$/D':'/^[a-f0-9]{64}$/D',$hash)===1;
    }

    private function validPayload(string $network, mixed $unsigned, mixed $signature): bool
    {
        if (!is_string($unsigned) || !is_string($signature) || strlen($unsigned)>8192) return false;
        return $network==='ethereum'
            ? preg_match('/^0x(?:[a-fA-F0-9]{2})+$/D',$unsigned)===1 && preg_match('/^0x[a-fA-F0-9]{130}$/D',$signature)===1
            : preg_match('/^(?:[a-fA-F0-9]{2})+$/D',$unsigned)===1 && preg_match('/^[a-fA-F0-9]{130}$/D',$signature)===1;
    }

    private function fundingQuote(object $transfer): ?array
    {
        if ($transfer->purpose!=='funding') return null;
        $wallet=DB::table('merchant_wallets')->where('id',$transfer->wallet_id)->first();
        if (!$wallet || !MerchantFeeLiabilities::applies($wallet)) return null;
        $intent=$this->intent($transfer);
        $quote=app(MerchantSweepQuoteProvider::class)->quote($intent['network'],$intent['asset'],$intent['sender'],$intent['recipient'],$intent['amount']);
        if (OutgoingPreflight::integer($quote['amount_units']??null)!==$transfer->amount_units
            || !OutgoingPreflight::sufficient($transfer->max_fee_units,$quote['fee_units']??'')) throw new RuntimeException('Funding quote exceeds fee cap.');
        $quote['fee_units']=$transfer->max_fee_units;
        return $quote;
    }

    private function checkFundingReserve(object $transfer,?array $quote): void
    {
        if ($transfer->purpose!=='funding') return;
        $wallet=DB::table('merchant_wallets')->where('id',$transfer->wallet_id)->lockForUpdate()->first();
        if (!$wallet || (int)$wallet->status!==3) throw new RuntimeException('Funding wallet changed.');
        if (MerchantFeeLiabilities::applies($wallet)) {
            if ($quote===null) throw new RuntimeException('Fee accounting changed; refresh funding quote.');
            MerchantFeeLiabilities::assertFunds($wallet,$transfer->asset,$quote);
        }
    }

    private function sign(object $batch, object $transfer): string
    {
        $quote=$this->fundingQuote($transfer);
        // Recheck identity and own operation; the gateway also checks live balance, fee and sender.
        $key = DB::transaction(function () use ($batch,$transfer,$quote) {
            $current = $this->batch($batch->id,true);
            $row = $this->transfer($batch->id,$transfer->purpose,true);
            if (!$current || !$row || $row->id !== $transfer->id || $row->status !== self::SIGNING
                || $row->tx_hash !== null || $row->signed_payload !== null || !$this->matches($current,$row)) return null;
            if (!$this->identity($current)) { $this->review($current,'identity_changed'); return null; }
            $this->checkFundingReserve($row,$quote);
            return DB::table('merchant_wallets')->where('id',$row->wallet_id)->value('private_key');
        },3);
        if (!is_string($key) || $key==='') return 'retry';
        $intent = $this->intent($transfer);
        $signed = $this->gateway->sign($intent,$key);
        unset($key);
        $unsigned = $signed['unsigned']??null; $signature = $signed['signature']??null; $hash = $signed['hash']??null;
        if (!$this->validPayload($batch->network,$unsigned,$signature) || !$this->validHash($batch->network,$hash)) return 'retry';
        $verified = $this->gateway->verify($intent,$unsigned,$signature);
        if (($verified['verified']??null)!==true || ($verified['hash']??null)!==$hash) return 'retry';
        $payload = Crypt::encryptString(json_encode(compact('unsigned','signature'),JSON_THROW_ON_ERROR));
        // Persist expected hash + encrypted signed bytes in one transaction. No call capable of broadcasting here.
        return DB::transaction(function () use ($batch,$transfer,$hash,$payload) {
            $current = $this->batch($batch->id,true);
            $row = $this->transfer($batch->id,$transfer->purpose,true);
            if (!$current || !$row || $row->id!==$transfer->id || $row->status!==self::SIGNING || $row->tx_hash!==null
                || $row->signed_payload!==null || !$this->matches($current,$row)) return 'retry';
            if (!$this->identity($current)) return $this->review($current,'identity_changed');
            DB::table('merchant_sweep_transfers')->where('id',$row->id)->update(['signed_payload'=>$payload,'signed_at'=>now(),'updated_at'=>now()]);
            DB::table('outgoing_transfer_attempts')->where('id',$row->id)->update(['tx_hash'=>$hash,'status'=>self::SIGNED,'updated_at'=>now()]);
            $this->updateBatch($current,['last_result'=>'signed_hash_persisted']);
            return 'retry';
        },3);
    }

    private function broadcast(object $batch, object $transfer): string
    {
        if (config('merchant_processing.sweep_broadcast')!==true) return 'retry';
        $quote=$this->fundingQuote($transfer);
        // BEFORE entering any broadcast-capable call, commit a one-time claim.
        $claim = DB::transaction(function () use ($batch,$transfer,$quote) {
            $current = $this->batch($batch->id,true);
            $row = $this->transfer($batch->id,$transfer->purpose,true);
            if (!$current || !$row || $row->id!==$transfer->id || $row->status!==self::SIGNED
                || $row->broadcast_claimed_at!==null || !$this->matches($current,$row)) return null;
            if (!$this->identity($current) || !$this->validHash($row->network,$row->tx_hash)
                || !$row->signed_payload || !$row->signed_at || Carbon::parse($row->signed_at)->lte(now()->subSeconds(60))) {
                $this->review($current,'signed_transfer_requires_review'); return null;
            }
            $this->checkFundingReserve($row,$quote);
            try {
                $payload = json_decode(Crypt::decryptString($row->signed_payload),true,512,JSON_THROW_ON_ERROR);
            } catch (Throwable) { $this->review($current,'signed_payload_unavailable'); return null; }
            if (!$this->validPayload($row->network,$payload['unsigned']??null,$payload['signature']??null)) {
                $this->review($current,'signed_payload_invalid'); return null;
            }
            DB::table('merchant_sweep_transfers')->where('id',$row->id)->update(['broadcast_claimed_at'=>now(),'updated_at'=>now()]);
            DB::table('outgoing_transfer_attempts')->where('id',$row->id)->update(['status'=>self::UNKNOWN,'updated_at'=>now()]);
            $this->updateBatch($current,['last_result'=>'broadcast_claim_committed']);
            return [$row,$payload];
        },3);
        if (!$claim) return 'retry';
        [$row,$payload] = $claim;
        try {
            $result = $this->gateway->broadcast($this->intent($row),$payload['unsigned'],$payload['signature'],$row->tx_hash);
            if (($result['hash']??null)===$row->tx_hash && ($result['status']??null)==='submitted') {
                DB::table('outgoing_transfer_attempts')->where('id',$row->id)->where('status',self::UNKNOWN)
                    ->where('tx_hash',$row->tx_hash)->update(['status'=>self::SUBMITTED,'updated_at'=>now()]);
            }
        } catch (Throwable) {
            // Never resend an unknown operation, including crash before the actual RPC.
        }
        return 'retry';
    }

    private function reconcile(object $batch, object $transfer): string
    {
        if (!$this->matches($batch,$transfer) || !$this->validHash($transfer->network,$transfer->tx_hash)
            || $transfer->broadcast_claimed_at===null) return 'review';
        // Do not use the legacy decimal column for exact evidence (SQLite may coerce to float).
        $evidenceRow = clone $transfer;
        $evidenceRow->amount = $this->intent($transfer)['amount'];
        $status = $this->evidence->finalizedEvidence($evidenceRow);
        if (!in_array($status,['confirmed','failed'],true)) return 'retry';
        return DB::transaction(function () use ($batch,$transfer,$status) {
            $current = $this->batch($batch->id,true);
            $row = $this->transfer($batch->id,$transfer->purpose,true);
            if (!$current || !$row || $row->id!==$transfer->id || !$this->matches($current,$row)
                || $row->tx_hash!==$transfer->tx_hash || !in_array($row->status,[self::UNKNOWN,self::SUBMITTED],true)
                || $row->broadcast_claimed_at===null) return 'retry';
            DB::table('outgoing_transfer_attempts')->where('id',$row->id)->update(['status'=>$status,'active_sender'=>null,'updated_at'=>now()]);
            // Erase broadcast-capable signatures after a proven terminal outcome; retain hash and immutable evidence.
            DB::table('merchant_sweep_transfers')->where('id',$row->id)->update(['finalized_at'=>now(),'signed_payload'=>null,'updated_at'=>now()]);
            if ($status==='failed') return $this->review($current,'finalized_transfer_failed');
            if ($row->purpose==='funding') {
                $this->updateBatch($current,['state'=>'funded','last_result'=>'funding_finalized','quote_expires_at'=>null]);
                return 'retry';
            }
            $this->updateBatch($current,['state'=>'collected','active_wallet_id'=>null,'last_result'=>'sweep_finalized']);
            return 'done';
        },3);
    }

    public function process(string $id): string
    {
        if (!self::enabled() || DB::transactionLevel()!==0) return 'retry';
        $batch = $this->batch($id);
        if (!$batch || $batch->state==='review') return 'review';
        if ($batch->state==='collected') return 'done';
        if (in_array($batch->state,['funding','sweeping'],true)) {
            $row = $this->transfer($id,$batch->state==='funding'?'funding':'sweep');
            if (!$row || !$this->matches($batch,$row)) return 'review';
            return match ($row->status) {
                self::SIGNING => $this->sign($batch,$row),
                self::SIGNED => $this->broadcast($batch,$row),
                self::UNKNOWN,self::SUBMITTED => $this->reconcile($batch,$row),
                default => 'review',
            };
        }
        if (!in_array($batch->state,['planned','quote_retry','waiting_main_funds','ready_for_funding','ready_for_sweep','funded'],true)) return 'review';
        if (!in_array($batch->state,['ready_for_funding','ready_for_sweep'],true) || !$this->fresh($batch)) {
            $result = $this->quoter->quote($id,true);
            if ($result!=='done') return $result;
        }
        return $this->claim($id);
    }
}
