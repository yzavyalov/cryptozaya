<?php
namespace App\Services\Operations;

use App\Services\Ethereum\EthereumService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Carbon;
use Illuminate\Database\Query\Builder;

class OutgoingReconciliationService
{
    /**
     * Submitted operations keep the existing behavior. A cold operation may
     * also have an expected hash before the network acknowledgement exists.
     * Recover only rows linked to their consumed ticket, never unknown hot
     * or merchant payments. A live processing claim gets five minutes grace.
     */
    public function candidates(): Builder
    {
        return DB::table('outgoing_transfer_attempts')
            ->whereNotNull('tx_hash')
            ->where(function (Builder $q) {
                $q->where('status','submitted')->orWhere(function (Builder $cold) {
                    $cold->where('source','manual')->where('wallet_type','wallet')
                        ->whereNotNull('active_sender')
                        ->where(function (Builder $state) {
                            $state->where('status','unknown')->orWhere(function (Builder $processing) {
                                $processing->where('status','processing')
                                    ->where('updated_at','<=',now()->subMinutes(5));
                            });
                        })
                        ->whereExists(function (Builder $ticket) {
                            $ticket->selectRaw('1')->from('cold_payment_tickets')
                                ->whereColumn('cold_payment_tickets.id','outgoing_transfer_attempts.id')
                                ->whereColumn('cold_payment_tickets.user_id','outgoing_transfer_attempts.user_id')
                                ->whereColumn('cold_payment_tickets.wallet_id','outgoing_transfer_attempts.wallet_id')
                                ->whereNotNull('cold_payment_tickets.consumed_at');
                        });
                });
            });
    }

    private function isCold(object $row): bool
    {
        return ($row->source??'manual')==='manual' && $row->wallet_type==='wallet'
            && DB::table('cold_payment_tickets')->where('id',$row->id)
                ->where('user_id',$row->user_id)->where('wallet_id',$row->wallet_id)
                ->whereNotNull('consumed_at')->exists();
    }

    private function eligible(object $row): bool
    {
        if (!$row->tx_hash) return false;
        if ($row->status==='submitted') return true;
        if (!in_array($row->status,['unknown','processing'],true) ||
            !$this->isCold($row) ||
            $row->active_sender!==hash('sha256',$row->network.':'.$row->sender)) return false;
        return $row->status==='unknown' ||
            Carbon::parse($row->updated_at)->lte(now()->subMinutes(5));
    }

    public function reconcile(object $row): bool
    {
        if (!$this->eligible($row)) return false;
        $cold=$this->isCold($row);
        $status = match ($row->network) {
            'ethereum' => $this->ethereum($row,$cold),
            'tron' => $this->tron($row),
            default => null,
        };
        if ($status === null) return false;
        return DB::transaction(function () use ($row,$status,$cold) {
            $current=DB::table('outgoing_transfer_attempts')->where('id',$row->id)->lockForUpdate()->first();
            if (!$current || !$this->eligible($current) || $this->isCold($current)!==$cold ||
                $current->status!==$row->status || $current->tx_hash!==$row->tx_hash ||
                $current->request_hash!==$row->request_hash) return false;
            foreach (['network','sender','recipient','asset','amount','wallet_id','wallet_type','user_id','source','active_sender'] as $field) {
                if (($current->$field??null)!==($row->$field??null)) return false;
            }
            if (($current->source??'manual')==='merchant_api') {
                $tx=DB::table('merchant_transactions')->where('id',$current->merchant_transaction_id)->where('merchant_id',$current->merchant_id)->lockForUpdate()->first();
                if (!$tx || (int)$tx->status!==6 || (int)$tx->type_transactions!==2 || $tx->network!==$current->network || $tx->wallet_from!==$current->sender || $tx->wallet_to!==$current->recipient || TransferEvidence::units((string)$tx->sum,18)!==TransferEvidence::units((string)$current->amount,18) || CurrencyService::curencyForTronBlockchain(CurrencyService::tronDBNameToken($tx->currency_id)??'')!==$current->asset) return false;
                DB::table('merchant_transactions')->where('id',$tx->id)->update(['status'=>$status==='confirmed'?2:3,'updated_at'=>now()]);
                app(MerchantCallbackOutbox::class)->enqueue($tx,$status==='confirmed'?'withdraw.confirmed':'withdraw.failed',$current->tx_hash,(string)$current->amount,$current->asset);
            }
            return DB::table('outgoing_transfer_attempts')->where('id',$current->id)->update(['status'=>$status,'active_sender'=>null,'updated_at'=>now()])===1;
        });
    }

    /** Read only: exact finalized evidence for the separately journaled sweep executor. */
    public function finalizedEvidence(object $row): ?string
    {
        if (!$row->tx_hash || !in_array($row->source ?? null,['merchant_sweep','merchant_fee'],true)) return null;
        return match ($row->network) {
            'ethereum' => $this->ethereum($row, true),
            'tron' => $this->tron($row),
            default => null,
        };
    }

    /** Exact finalized transfer plus actual network charge; no mutation. */
    public function finalizedAccountingEvidence(object $row): ?array
    {
        if (!$row->tx_hash || $row->wallet_type!=='merchant_wallet'
            || !in_array($row->source??null,['manual','merchant_api','merchant_sweep','merchant_fee','merchant_payout','merchant_funding'],true)) return null;
        $proof=[];
        $status=match($row->network) {
            'ethereum'=>$this->ethereum($row,true,$proof),
            'tron'=>$this->tron($row,$proof),
            default=>null,
        };
        return $status!==null && $proof ? $proof+['status'=>$status]:null;
    }

    private function ethereum(object $row,bool $cold,?array &$accounting=null): ?string
    {
        $tx=app(EthereumService::class)->getTransactionInfo($row->tx_hash);
        if (!is_array($tx) || ($tx['found']??false)!==true || ($tx['chain_id']??null)!=='1' || strtolower($tx['hash']??'')!==strtolower($row->tx_hash) || strtolower($tx['from']??'')!==strtolower($row->sender) || !is_int($tx['confirmations']??null) || $tx['confirmations']<64 || !is_int($tx['block_number']??null) || $tx['block_number']<1) return null;
        if ($cold && ($tx['finalized']??false)!==true) return null;
        $from=TransferEvidence::hex($row->sender); $to=TransferEvidence::hex($row->recipient);
        $units=TransferEvidence::units((string)$row->amount,$row->asset==='ETH'?18:6);
        if (!$from || !$to || !$units || $units==='0') return null;
        if ($row->asset==='ETH') {
            if (TransferEvidence::hex($tx['to']??'')!==$to || ($tx['value_wei']??null)!==$units || ($tx['input']??null)!=='0x') return null;
        } else {
            if (!in_array($row->asset,['USDT','USDC'],true)) return null;
            $contract=TransferEvidence::hex((string)config('services.ethereum.tokens.'.strtolower($row->asset)));
            if (!$contract || strlen($contract)!==40 || TransferEvidence::hex($tx['to']??'')!==$contract || ($tx['value_wei']??null)!=='0') return null;
            $input='a9059cbb'.str_pad($to,64,'0',STR_PAD_LEFT).str_pad(TransferEvidence::decimalHex($units),64,'0',STR_PAD_LEFT);
            if (TransferEvidence::hex($tx['input']??'')!==$input) return null;
            if (($tx['status']??null)==='confirmed' && !TransferEvidence::tokenLog($tx['logs']??[],$contract,$from,$to,$units)) return null;
        }
        $status=match($tx['status']??null) {'confirmed'=>'confirmed','failed'=>'failed',default=>null};
        if ($accounting!==null && $status!==null) {
            $blockHash=TransferEvidence::hex((string)($tx['block_hash']??''));
            $fee=$tx['fee_wei']??null;
            if (!$blockHash || strlen($blockHash)!==64 || !is_string($fee) || !preg_match('/^[0-9]{1,78}$/D',$fee)) return null;
            $accounting=['block_number'=>$tx['block_number'],'block_hash'=>$blockHash,'fee_units'=>OutgoingPreflight::integer($fee)];
        }
        return $status;
    }

    private function tron(object $row,?array &$accounting=null): ?string
    {
        $client=Http::acceptJson()->connectTimeout(5)->timeout(15)->withoutRedirecting();
        $key=config('services.tron.grid_key');
        if (is_string($key)&&$key!=='') $client=$client->withHeaders(['TRON-PRO-API-KEY'=>$key]);
        $response=$client->post('https://api.trongrid.io/walletsolidity/gettransactioninfobyid',['value'=>$row->tx_hash]);
        if (!$response->successful()) return null;
        $info=$response->json();
        if (!is_array($info)||strtolower($info['id']??'')!==strtolower($row->tx_hash)||!is_int($info['blockNumber']??null)||$info['blockNumber']<1) return null;
        $response=$client->post('https://api.trongrid.io/walletsolidity/gettransactionbyid',['value'=>$row->tx_hash]);
        if (!$response->successful()) return null;
        $raw=$response->json();
        if (!is_array($raw)||strtolower($raw['txID']??'')!==strtolower($row->tx_hash)||count($raw['raw_data']['contract']??[])!==1) return null;
        $c=$raw['raw_data']['contract'][0]; $v=$c['parameter']['value']??[];
        $from=TransferEvidence::tronAddress($row->sender); $to=TransferEvidence::tronAddress($row->recipient);
        $units=TransferEvidence::units((string)$row->amount,6);
        if (!$from||!$to||!$units||$units==='0'||TransferEvidence::hex($v['owner_address']??'')!==$from) return null;
        $ret=$raw['ret'][0]['contractRet']??null;
        $failed=($info['result']??null)==='FAILED';
        if ($row->asset==='TRX') {
            if (($c['type']??null)!=='TransferContract'||TransferEvidence::hex($v['to_address']??'')!==$to||!is_int($v['amount']??null)||(string)$v['amount']!==$units) return null;
        } else {
            // Match the gateway's existing token allowlist. Do not silently substitute contracts.
            $address=match($row->asset){'USDT'=>'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t','USDC'=>'TLZSucJRjnqBKwvQz6n5hd29gbS4P7u7w8',default=>null};
            $contract=$address?TransferEvidence::tronAddress($address):null;
            if (!$contract||($c['type']??null)!=='TriggerSmartContract'||TransferEvidence::hex($v['contract_address']??'')!==$contract) return null;
            $input='a9059cbb'.str_pad(substr($to,2),64,'0',STR_PAD_LEFT).str_pad(TransferEvidence::decimalHex($units),64,'0',STR_PAD_LEFT);
            if (TransferEvidence::hex($v['data']??'')!==$input) return null;
            if (!$failed && (($info['receipt']['result']??null)!=='SUCCESS'||!TransferEvidence::tokenLog($info['log']??[],substr($contract,2),substr($from,2),substr($to,2),$units))) return null;
        }
        $status=$failed && is_string($ret) && $ret!=='SUCCESS'?'failed':(!$failed && $ret==='SUCCESS'?'confirmed':null);
        if ($accounting!==null && $status!==null) {
            // Require explicit fee evidence (zero is valid if explicitly returned).
            $fee=$info['fee']??null;
            if (is_int($fee)) $fee=(string)$fee;
            if (!is_string($fee) || !preg_match('/^[0-9]{1,78}$/D',$fee)) return null;
            $blockResponse=$client->post('https://api.trongrid.io/walletsolidity/getblockbynum',['num'=>$info['blockNumber']]);
            if (!$blockResponse->successful()) return null;
            $block=$blockResponse->json(); $hash=$block['blockID']??null;
            if (!is_string($hash) || !preg_match('/^[a-f0-9]{64}$/D',$hash)
                || ($block['block_header']['raw_data']['number']??null)!==$info['blockNumber']
                || substr($hash,0,16)!==str_pad(dechex($info['blockNumber']),16,'0',STR_PAD_LEFT)) return null;
            $included=false;
            foreach (($block['transactions']??[]) as $item) if (($item['txID']??null)===strtolower($row->tx_hash)) { $included=true; break; }
            if (!$included) return null;
            $accounting=['block_number'=>$info['blockNumber'],'block_hash'=>$hash,'fee_units'=>OutgoingPreflight::integer($fee)];
        }
        return $status;
    }
}
