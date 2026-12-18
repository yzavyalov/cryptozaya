<?php
namespace App\Services\Operations;

final class TronIncomingEvidence
{
    // TRON log indexes are receipt-local, not block-global.
    public static function matches(object $row, array $raw, array $info, array $block): bool
    {
        $hex = static fn($v) => is_string($v) ? TransferEvidence::hex($v) : null;
        if ($row->network !== 'tron' || $hex($raw['txID'] ?? null) !== $row->tx_hash || $hex($info['id'] ?? null) !== $row->tx_hash || $hex($block['blockID'] ?? null) !== $row->block_hash || ($info['blockNumber'] ?? null) !== (int)$row->block_number || ($block['block_header']['raw_data']['number'] ?? null) !== (int)$row->block_number) return false;
        $included = array_filter($block['transactions'] ?? [], static fn($t) => is_array($t) && $hex($t['txID'] ?? null) === $row->tx_hash);
        if (count($included) !== 1 || ($raw['ret'][0]['contractRet'] ?? null) !== 'SUCCESS' || ($info['result'] ?? null) === 'FAILED') return false;
        $from = TransferEvidence::tronAddress($row->sender); $to = TransferEvidence::tronAddress($row->recipient);
        if (!$from || !$to || (int)$row->decimals !== 6 || !preg_match('/^[1-9][0-9]{0,77}$/D', $row->amount_units) || strlen(TransferEvidence::decimalHex($row->amount_units)) > 64) return false;
        if ($row->asset === 'TRX') {
            $contracts = $raw['raw_data']['contract'] ?? [];
            if (count($contracts) !== 1 || $row->event_key !== 'native:0' || $row->token_address !== null) return false;
            $c = $contracts[0]; $v = $c['parameter']['value'] ?? [];
            return ($c['type'] ?? null) === 'TransferContract' && $hex($v['owner_address'] ?? null) === $from && $hex($v['to_address'] ?? null) === $to && is_int($v['amount'] ?? null) && (string)$v['amount'] === $row->amount_units;
        }
        if ($row->asset !== 'USDT' || $row->token_address !== 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t' || ($info['receipt']['result'] ?? null) !== 'SUCCESS' || !preg_match('/^log:(0|[1-9][0-9]{0,9})$/D', $row->event_key, $m)) return false;
        $logs = $info['log'] ?? [];
        if (!is_array($logs) || !array_is_list($logs) || !is_array($logs[(int)$m[1]] ?? null)) return false;
        return TransferEvidence::tokenLog([$logs[(int)$m[1]]], substr(TransferEvidence::tronAddress($row->token_address),2), substr($from,2), substr($to,2), $row->amount_units);
    }
}
