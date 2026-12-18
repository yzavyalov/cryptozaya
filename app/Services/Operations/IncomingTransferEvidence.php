<?php
namespace App\Services\Operations;

final class IncomingTransferEvidence
{
    public static function matches(object $row, array $tx): bool
    {
        if (($tx['found'] ?? false)!==true || ($tx['chain_id']??null)!=='1' || ($tx['status']??null)!=='confirmed' || ($tx['finalized']??false)!==true || TransferEvidence::hex((string)($tx['hash']??''))!==$row->tx_hash || TransferEvidence::hex((string)($tx['block_hash']??''))!==$row->block_hash || ($tx['block_number']??null)!==(int)$row->block_number) return false;
        $from=TransferEvidence::hex($row->sender); $to=TransferEvidence::hex($row->recipient);
        if (!$from || !$to || !preg_match('/^[1-9][0-9]{0,77}$/D',$row->amount_units)) return false;
        if ($row->asset==='ETH') return $row->event_key==='native:0' && $row->token_address===null && TransferEvidence::hex((string)($tx['from']??''))===$from && TransferEvidence::hex((string)($tx['to']??''))===$to && ($tx['value_wei']??null)===$row->amount_units;
        if (!in_array($row->asset,['USDT','USDC'],true) || !preg_match('/^log:(0|[1-9][0-9]*)$/D',$row->event_key,$m)) return false;
        $logs=array_values(array_filter($tx['logs']??[],static fn($l)=>is_array($l)&&($l['index']??null)===(int)$m[1]));
        $contract=TransferEvidence::hex((string)$row->token_address);
        return $contract!==null && count($logs)===1 && TransferEvidence::tokenLog($logs,$contract,$from,$to,$row->amount_units);
    }
}
