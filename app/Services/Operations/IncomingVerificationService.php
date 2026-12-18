<?php
namespace App\Services\Operations;

use App\Services\Ethereum\EthereumService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

final class IncomingVerificationService
{
    public function verify(object $row): bool
    {
        if ($row->status!=='observed') return false;
        if ($row->network==='tron') {
            if (!$this->verifyTron($row)) return false;
            return $this->markVerified($row);
        }
        if ($row->network!=='ethereum') return false;
        if ($row->asset!=='ETH') {
            if (!in_array($row->asset,['USDT','USDC'],true)) return false;
            $contract=config('services.ethereum.tokens.'.strtolower($row->asset));
            if (!is_string($contract)||strtolower($contract)!==$row->token_address) return false;
        }
        $tx=app(EthereumService::class)->getTransactionInfo('0x'.$row->tx_hash);
        if (!is_array($tx)||!IncomingTransferEvidence::matches($row,$tx)) return false;
        return $this->markVerified($row);
    }

    private function verifyTron(object $row): bool
    {
        if (!in_array($row->asset,['TRX','USDT'],true)) return false;
        $client=Http::acceptJson()->connectTimeout(5)->timeout(20)->withoutRedirecting();
        $key=config('services.tron.grid_key');
        if (is_string($key)&&$key!=='') $client=$client->withHeaders(['TRON-PRO-API-KEY'=>$key]);
        $results=[];
        foreach (['gettransactionbyid'=>['value'=>$row->tx_hash],'gettransactioninfobyid'=>['value'=>$row->tx_hash],'getblockbynum'=>['num'=>(int)$row->block_number]] as $endpoint=>$body) {
            $response=$client->post('https://api.trongrid.io/walletsolidity/'.$endpoint,$body);
            if (!$response->successful() || !is_array($response->json())) return false;
            $results[]=$response->json();
        }
        return TronIncomingEvidence::matches($row,...$results);
    }

    private function markVerified(object $row): bool
    {
        return DB::table('incoming_transfer_events')->where('id',$row->id)->where('status','observed')->where('payload_hash',$row->payload_hash)->update(['status'=>'verified','updated_at'=>now()])===1;
    }
}
