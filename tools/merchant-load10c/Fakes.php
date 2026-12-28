<?php
// Loaded exclusively by isolated benchmark CLI, never autoloaded by Laravel.
namespace App\Services\Operations {
    function gethostbynamel(string $host): array|false {
        return $host==='merchant10c.invalid' ? ['8.8.8.8'] : false;
    }
}
namespace {
    use Illuminate\Support\Facades\DB;
    use Illuminate\Support\Facades\Http;
    use App\Services\Operations\{MerchantCallbackOutbox, OutgoingPreflight, TransferEvidence, OutgoingReconciliationService};
    use App\Services\Operations\Sweep\{MerchantSweepGateway, MerchantSweepQuoteProvider};
    use App\Services\Operations\Ledger\MerchantFinalizedBalanceProvider;

    final class Load10CQuote extends MerchantSweepQuoteProvider {
        public function quote(string $network,string $asset,string $from,string $to,string $amount): array {
            $w=DB::table('cz10c_chain_wallets')->where('address',$from)->where('network',$network)->first();
            check($w!==null && $asset==='USDT','Unexpected simulated quote');
            return OutgoingPreflight::describe($network,$asset,TransferEvidence::units($amount,6),$w->token_units,$w->native_units,'100');
        }
    }

    final class Load10CBalance extends MerchantFinalizedBalanceProvider {
        public function read(string $network,string $address): array {
            $w=DB::table('cz10c_chain_wallets')->where('address',$address)->where('network',$network)->first();
            check($w!==null,'Unknown simulated balance');
            $block=(int)$w->block_number;
            return ['network'=>$network,'address'=>$address,'block_number'=>$block,'block_hash'=>fakeBlock($block),
                'method'=>$network==='ethereum'?'ethereum_finalized_hash':'tron_solid_bracket',
                'balances'=>$network==='ethereum'?['ETH'=>$w->native_units,'USDT'=>$w->token_units,'USDC'=>'0']:['TRX'=>$w->native_units,'USDT'=>$w->token_units]];
        }
    }
    function fakeBlock(int $n): string {return str_pad(dechex($n),16,'0',STR_PAD_LEFT).substr(hash('sha256','10c-block-'.$n),16);}
    final class Load10CGateway extends MerchantSweepGateway {
        private function expected(array $intent): string {
            return ($intent['network']==='ethereum'?'0x':'').hash('sha256',json_encode($intent,JSON_THROW_ON_ERROR));
        }
        public function sign(array $intent,string $key): array {
            check($key==='10c-not-a-private-key','Unexpected signing key');
            $prefix=$intent['network']==='ethereum'?'0x':'';
            return ['unsigned'=>$prefix.'0102','signature'=>$prefix.str_repeat('b',130),'hash'=>$this->expected($intent)];
        }
        public function verify(array $intent,string $unsigned,string $signature): array {
            $s=$this->sign($intent,'10c-not-a-private-key');
            return ['verified'=>$unsigned===$s['unsigned'] && $signature===$s['signature'],'hash'=>$s['hash']];
        }
        public function broadcast(array $intent,string $unsigned,string $signature,string $expectedHash): array {throw new \RuntimeException('Sweep forbidden in 10C');}
        public function broadcastFee(array $intent,string $unsigned,string $signature,string $expectedHash): array {throw new \RuntimeException('Fee forbidden in 10C');}
        public function broadcastFunding(array $intent,string $unsigned,string $signature,string $expectedHash): array {throw new \RuntimeException('Funding forbidden in 10C');}
        public function broadcastPayout(array $intent,string $unsigned,string $signature,string $expectedHash): array {
            check(DB::transactionLevel()===0,'Simulated broadcast inside transaction');
            check($this->expected($intent)===$expectedHash && $this->verify($intent,$unsigned,$signature)['verified'],'Invalid simulated signature');
            $id=DB::table('outgoing_transfer_attempts')->where('tx_hash',$expectedHash)->value('id');
            check(is_string($id),'Missing committed payout journal');
            DB::transaction(function() use($intent,$expectedHash,$id) {
                $w=DB::table('cz10c_chain_wallets')->where('address',$intent['sender'])->lockForUpdate()->first();
                check($w!==null && $w->network===$intent['network'],'Unexpected sender');
                $old=DB::table('cz10c_chain_transfers')->where('hash',$expectedHash)->first();
                if ($old) {
                    DB::table('cz10c_chain_transfers')->where('hash',$expectedHash)->increment('calls');
                    return;
                }
                $units=TransferEvidence::units($intent['amount'],6);
                check(bccomp($w->token_units,$units,0)>=0 && bccomp($w->native_units,'80',0)>=0,'Simulated overdraft');
                $block=(int)$w->block_number+1;
                DB::table('cz10c_chain_wallets')->where('address',$w->address)->update([
                    'token_units'=>bcsub($w->token_units,$units,0),'native_units'=>bcsub($w->native_units,'80',0),'block_number'=>$block]);
                DB::table('cz10c_chain_transfers')->insert(['hash'=>$expectedHash,'operation_id'=>$id,'network'=>$w->network,
                    'sender'=>$w->address,'recipient'=>$intent['recipient'],'units'=>$units,'block_number'=>$block,'calls'=>1]);
            },3);
            // Fake chain has accepted and committed. Simulate process death before RPC reply.
            if (control()->crash_id===$id) {
                changeControl(['crash_ready'=>true]);
                $end=clockSeconds()+40;
                while (clockSeconds()<$end) usleep(100000);
                throw new \RuntimeException('Crash injector was not stopped');
            }
            return ['hash'=>$expectedHash,'status'=>'submitted'];
        }
    }
    final class Load10CEvidence extends OutgoingReconciliationService {
        public function finalizedAccountingEvidence(object $row): ?array {
            $p=DB::table('cz10c_chain_transfers')->where('hash',$row->tx_hash)->first();
            if (!$p) return null;
            check($p->operation_id===$row->id && $p->network===$row->network && $p->sender===$row->sender
                && $p->recipient===$row->recipient && $p->units===TransferEvidence::units($row->amount,6),'Simulated finality identity mismatch');
            return ['status'=>'confirmed','fee_units'=>'80','block_number'=>(int)$p->block_number,'block_hash'=>fakeBlock((int)$p->block_number)];
        }
    }
    function bindFakes(): void {
        check(extension_loaded('curl') && extension_loaded('bcmath'),'curl and bcmath required');
        app()->instance(MerchantSweepGateway::class,new Load10CGateway());
        app()->instance(MerchantSweepQuoteProvider::class,new Load10CQuote());
        app()->instance(MerchantFinalizedBalanceProvider::class,new Load10CBalance());
        app()->instance(OutgoingReconciliationService::class,new Load10CEvidence());
        $dest=[];
        foreach(range(1,12) as $m) $dest[$m]=['url'=>'https://merchant10c.invalid/callback','secret'=>hash('sha256','10c-callback-'.$m)];
        Http::fake(function($request) {
            check($request->url()==='https://merchant10c.invalid/callback','Unexpected HTTP endpoint');
            $id=$request->header('X-Callback-Id')[0]??'';
            $ts=$request->header('X-Callback-Timestamp')[0]??'';
            $sig=$request->header('X-Callback-Signature')[0]??'';
            $r=DB::table('merchant_callback_outbox')->where('id',$id)->first();
            check($r!==null && $r->status==='sending' && $r->payload===$request->body(),'Callback body/lease mismatch');
            check(hash_equals(MerchantCallbackOutbox::signature(hash('sha256','10c-callback-'.$r->merchant_id),$id,$ts,$request->body()),$sig),'Callback HMAC mismatch');
            $n=(int)$r->attempts;
            DB::table('cz10c_callback_attempts')->insert(['event_id'=>$id,'attempt'=>$n,'body_hash'=>hash('sha256',$request->body()),'http_status'=>$n===1?503:200]);
            return Http::response([], $n===1?503:200);
        });
        Http::preventStrayRequests();
        config(['merchant_callbacks.destinations'=>$dest,'merchant_callbacks.enabled'=>true,
            'merchant_processing.financial_ledger'=>true,'merchant_processing.payout_reservations'=>true,
            'merchant_processing.payout_intake'=>true,'merchant_processing.payout_execution'=>true,'merchant_processing.payout_broadcast'=>true]);
    }
}
