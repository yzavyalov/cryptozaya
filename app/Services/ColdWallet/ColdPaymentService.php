<?php
namespace App\Services\ColdWallet;

use App\Models\Wallet;
use App\Services\Operations\{OutgoingPreflight,RecipientAddress,TransferEvidence,TransferForm,WithdrawalAuthorization};
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class ColdPaymentService
{
    public function __construct(private ColdPaymentGateway $gateway,private ColdPaymentPolicy $policy) {}

    private function wallet(int $userId,int $walletId,bool $lock=false): Wallet {
        $query=Wallet::query()->whereKey($walletId)->where('user_id',$userId)
            ->where('storage_type','cold')->whereNull('privateKey')
            ->where(fn($q)=>$q->whereNull('is_hidden')->orWhere('is_hidden',false));
        if ($lock) $query->lockForUpdate();
        return $query->firstOrFail();
    }

    private function intent(Wallet $wallet,string $asset,string $recipient,string $amount): array {
        $network=$wallet->network;
        TransferForm::validate($network,$asset,$amount,$recipient);
        $sender=RecipientAddress::canonical($network,$wallet->number);
        if ($sender===null) throw new RuntimeException('Invalid wallet address.');
        return ['network'=>$network,'asset'=>$asset,'sender'=>$sender,
            'recipient'=>RecipientAddress::canonical($network,$recipient),'amount'=>$amount];
    }

    private function checkQuote(array $intent,array $quote,string $cap): void {
        $units=TransferEvidence::units($intent['amount'],$intent['asset']==='ETH'?18:6);
        if ($units===null || $quote['amount_units']!==$units ||
            !OutgoingPreflight::sufficient($cap,$quote['fee_units'])) {
            throw new RuntimeException('Fee or amount changed; obtain a new quote.');
        }
        OutgoingPreflight::checkFunds($units,$quote['asset_units'],$quote['native_units'],$cap,
            in_array($intent['asset'],['ETH','TRX'],true));
    }

    public function quote(int $userId,int $walletId,string $asset,string $recipient,string $amount): array {
        $intent=$this->intent($this->wallet($userId,$walletId),$asset,$recipient,$amount);
        $quote=$this->policy->quote($intent);
        return ['intent'=>$intent,'quote'=>$quote];
    }

    public function prepare(int $userId,string $session,int $walletId,string $asset,string $recipient,
        string $amount,string $cap): array {
        $cap=OutgoingPreflight::integer($cap);
        $intent=$this->intent($this->wallet($userId,$walletId),$asset,$recipient,$amount);
        $intent['maxFeeUnits']=$cap;
        $this->checkQuote($intent,$this->policy->quote($intent),$cap);
        $active=hash('sha256',$intent['network'].':'.$intent['sender']);
        if (DB::table('outgoing_transfer_attempts')->where('active_sender',$active)->exists()) {
            throw new RuntimeException('A payment is already pending for this address.');
        }
        $prepared=$this->gateway->prepare($intent);
        $unsigned=$prepared['unsigned']??null;
        $fee=OutgoingPreflight::integer($prepared['feeUnits']??null);
        if (!is_string($unsigned)||strlen($unsigned)>8192||
            !preg_match($intent['network']==='ethereum'?'/^0x(?:[a-f0-9]{2})+$/iD':'/^(?:[a-f0-9]{2})+$/iD',$unsigned)||
            !OutgoingPreflight::sufficient($cap,$fee)) throw new RuntimeException('Invalid preparation response.');
        $ttl=max(1,min(90,(int)config('cold_payment.ticket_ttl',90)));
        if ($intent['network']==='tron') {
            if (!is_int($prepared['expires']??null)) throw new RuntimeException('Missing expiry.');
            $ttl=min($ttl,intdiv($prepared['expires'],1000)-time()-10);
            if ($ttl<15) throw new RuntimeException('Prepared transaction expired.');
        }
        $id=(string)Str::uuid();
        $expires=now()->addSeconds($ttl);
        DB::table('cold_payment_tickets')->insert([
            'id'=>$id,'user_id'=>$userId,'wallet_id'=>$walletId,'session_hash'=>hash('sha256',$session),
            'intent'=>json_encode($intent,JSON_THROW_ON_ERROR),'unsigned_payload'=>$unsigned,
            'fee_units'=>$fee,'expires_at'=>$expires,'created_at'=>now(),'updated_at'=>now(),
        ]);
        return ['operation_id'=>$id,'intent'=>$intent,'unsigned'=>$unsigned,
            'feeUnits'=>$fee,'expires_at'=>$expires->timestamp];
    }

    private function ticket(int $userId,string $session,string $id,bool $lock=false): object {
        $q=DB::table('cold_payment_tickets')->where('id',$id)->where('user_id',$userId)
            ->where('session_hash',hash('sha256',$session))->whereNull('consumed_at')
            ->where('expires_at','>',now());
        if ($lock) $q->lockForUpdate();
        $row=$q->first();
        if (!$row) throw new RuntimeException('Payment expired or already used. Check history.');
        return $row;
    }

    public function submit(int $userId,string $session,string $id,string $signature,string $answer): array {
        if (config('cold_payment.broadcast_enabled')!==true) throw new RuntimeException('Broadcast disabled.');
        if (DB::transactionLevel()!==0) throw new RuntimeException('Broadcast requires committed journal.');
        $row=$this->ticket($userId,$session,$id);
        $intent=json_decode($row->intent,true,512,JSON_THROW_ON_ERROR);
        $wallet=$this->wallet($userId,(int)$row->wallet_id);
        if ($this->intent($wallet,$intent['asset'],$intent['recipient'],$intent['amount'])+
                ['maxFeeUnits'=>$intent['maxFeeUnits']] !== $intent) throw new RuntimeException('Wallet changed.');
        $verified=$this->gateway->verify($intent,$row->unsigned_payload,$signature);
        $hash=$verified['hash']??null;
        if (($verified['verified']??null)!==true || !is_string($hash)||
            !preg_match($intent['network']==='ethereum'?'/^0x[a-f0-9]{64}$/iD':'/^[a-f0-9]{64}$/iD',$hash))
            throw new RuntimeException('Invalid payment signature.');
        $hash=strtolower($hash);
        $quote=$this->policy->quote($intent);
        $this->checkQuote($intent,$quote,$intent['maxFeeUnits']);
        $wasChallengeRequired=WithdrawalAuthorization::required($quote['amount_units'],$quote['asset_units']);
        $fingerprint=hash('sha256',json_encode([$id,$userId,(int)$row->wallet_id,$intent,
            $row->unsigned_payload],JSON_THROW_ON_ERROR));
        $this->policy->authorize($userId,$fingerprint,$quote['amount_units'],$quote['asset_units'],$answer);

        DB::transaction(function () use ($userId,$session,$id,$row,$intent,$hash,$fingerprint) {
            $current=$this->ticket($userId,$session,$id,true);
            if ($current->intent!==$row->intent || $current->unsigned_payload!==$row->unsigned_payload ||
                (int)$current->wallet_id!==(int)$row->wallet_id) throw new RuntimeException('Payment changed.');
            $wallet=$this->wallet($userId,(int)$row->wallet_id,true);
            if ($this->intent($wallet,$intent['asset'],$intent['recipient'],$intent['amount'])+
                    ['maxFeeUnits'=>$intent['maxFeeUnits']] !== $intent) throw new RuntimeException('Wallet changed.');
            DB::table('outgoing_transfer_attempts')->insert([
                'id'=>$id,'user_id'=>$userId,'wallet_type'=>'wallet','wallet_id'=>$row->wallet_id,
                'network'=>$intent['network'],'sender'=>$intent['sender'],'recipient'=>$intent['recipient'],
                'asset'=>$intent['asset'],'amount'=>$intent['amount'],'request_hash'=>$fingerprint,
                'status'=>'processing','active_sender'=>hash('sha256',$intent['network'].':'.$intent['sender']),
                'tx_hash'=>$hash,'created_at'=>now(),'updated_at'=>now(),
            ]);
            if (DB::table('cold_payment_tickets')->where('id',$id)->whereNull('consumed_at')
                ->update(['consumed_at'=>now(),'updated_at'=>now()])!==1) throw new RuntimeException('Ticket used.');
        });

        // Repeat the read-only preflight while holding the durable sender claim.
        // If the balance has changed enough to require a new question, stop.
        try {
            $fresh=$this->policy->quote($intent);
            $this->checkQuote($intent,$fresh,$intent['maxFeeUnits']);
            if ((!$wasChallengeRequired && WithdrawalAuthorization::required(
                $fresh['amount_units'],$fresh['asset_units'])) || now()->gte(\Illuminate\Support\Carbon::parse($row->expires_at))) {
                throw new RuntimeException('Authorization expired or balance changed.');
            }
        } catch (Throwable) {
            DB::table('outgoing_transfer_attempts')->where('id',$id)->where('status','processing')
                ->update(['status'=>'failed','active_sender'=>null,'tx_hash'=>null,'updated_at'=>now()]);
            return ['operation_id'=>$id,'hash'=>null,'status'=>'failed'];
        }

        try {
            $result=$this->gateway->broadcast($intent,$row->unsigned_payload,$signature,$hash);
            if (($result['status']??null)!=='submitted'||($result['hash']??null)!==$hash)
                throw new RuntimeException('Uncertain broadcast.');
            if (DB::table('outgoing_transfer_attempts')->where('id',$id)->where('status','processing')
                ->update(['status'=>'submitted','updated_at'=>now()])!==1) throw new RuntimeException('Journal changed.');
            return ['operation_id'=>$id,'hash'=>$hash,'status'=>'submitted'];
        } catch (Throwable $e) {
            // Expected hash and sender lock remain available to reconciliation.
            DB::table('outgoing_transfer_attempts')->where('id',$id)->where('status','processing')
                ->update(['status'=>'unknown','updated_at'=>now()]);
            return ['operation_id'=>$id,'hash'=>$hash,'status'=>'unknown'];
        }
    }
}
