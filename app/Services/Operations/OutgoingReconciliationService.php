<?php
namespace App\Services\Operations;

use App\Services\Ethereum\EthereumService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class OutgoingReconciliationService
{
    public function reconcile(object $row): bool
    {
        if ($row->status !== 'submitted' || !$row->tx_hash) return false;
        $status = match ($row->network) {
            'ethereum' => $this->ethereum($row),
            'tron' => $this->tron($row),
            default => null,
        };
        if ($status === null) return false;
        return DB::transaction(function () use ($row,$status) {
            $current=DB::table('outgoing_transfer_attempts')->where('id',$row->id)->lockForUpdate()->first();
            if (!$current || $current->status!=='submitted' || $current->tx_hash!==$row->tx_hash || $current->request_hash!==$row->request_hash) return false;
            if (($current->source??'manual')==='merchant_api') {
                $tx=DB::table('merchant_transactions')->where('id',$current->merchant_transaction_id)->where('merchant_id',$current->merchant_id)->lockForUpdate()->first();
                if (!$tx || (int)$tx->status!==6 || (int)$tx->type_transactions!==2 || $tx->network!==$current->network || $tx->wallet_from!==$current->sender || $tx->wallet_to!==$current->recipient || TransferEvidence::units((string)$tx->sum,18)!==TransferEvidence::units((string)$current->amount,18) || CurrencyService::curencyForTronBlockchain(CurrencyService::tronDBNameToken($tx->currency_id)??'')!==$current->asset) return false;
                DB::table('merchant_transactions')->where('id',$tx->id)->update(['status'=>$status==='confirmed'?2:3,'updated_at'=>now()]);
                app(MerchantCallbackOutbox::class)->enqueue($tx,$status==='confirmed'?'withdraw.confirmed':'withdraw.failed',$current->tx_hash,(string)$current->amount,$current->asset);
            }
            return DB::table('outgoing_transfer_attempts')->where('id',$current->id)->update(['status'=>$status,'active_sender'=>null,'updated_at'=>now()])===1;
        });
    }

    private function ethereum(object $row): ?string
    {
        $tx=app(EthereumService::class)->getTransactionInfo($row->tx_hash);
        if (!is_array($tx) || ($tx['found']??false)!==true || ($tx['chain_id']??null)!=='1' || strtolower($tx['hash']??'')!==strtolower($row->tx_hash) || strtolower($tx['from']??'')!==strtolower($row->sender) || !is_int($tx['confirmations']??null) || $tx['confirmations']<64 || !is_int($tx['block_number']??null) || $tx['block_number']<1) return null;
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
        return match($tx['status']??null) {'confirmed'=>'confirmed','failed'=>'failed',default=>null};
    }

    private function tron(object $row): ?string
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
        if ($failed && is_string($ret) && $ret!=='SUCCESS') return 'failed';
        return !$failed && $ret==='SUCCESS'?'confirmed':null;
    }
}
