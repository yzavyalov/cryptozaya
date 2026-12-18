<?php
namespace App\Services\Operations;

final class SandboxPayload
{
    public static function normalize(string $type, array $data): array
    {
        $currencies = ['ETH'=>['ethereum',8], 'TRX'=>['tron',6], 'USDT (erc20)'=>['ethereum',6], 'USDC (erc20)'=>['ethereum',6], 'USDT (trc20)'=>['tron',6]];
        $currency=$data['currency']??null;
        $amount=$data['amount']??null;
        $key=$data['transaction_id']??null;
        $user=$data['user_id']??null;
        if (!in_array($type,['deposit','withdraw'],true) || !is_string($currency) || !isset($currencies[$currency]) || !is_string($amount) || !is_string($key) || !preg_match('/^[A-Za-z0-9_.:-]{1,128}$/D',$key) || !(is_int($user)||is_string($user)) || !preg_match('/^[0-9]{1,18}$/D',(string)$user) || !empty($data['currency_to'])) throw new \InvalidArgumentException('INVALID_PAYLOAD');
        [$network,$decimals]=$currencies[$currency];
        if (!preg_match('/^[0-9]{1,8}(?:\.[0-9]{1,'.$decimals.'})?$/D',$amount) || ($units=TransferEvidence::units($amount,$decimals))==='0') throw new \InvalidArgumentException('INVALID_AMOUNT');
        $address=null;
        if ($type==='withdraw') {
            $address=$data['address']??null;
            if (!is_string($address) || ($network==='ethereum' ? !preg_match('/^0x[0-9a-fA-F]{40}$/D',$address)||strtolower($address)==='0x'.str_repeat('0',40) : strlen($address)!==34||TransferEvidence::tronAddress($address)===null)) throw new \InvalidArgumentException('INVALID_ADDRESS');
            if ($network==='ethereum') $address=strtolower($address);
        }
        $padded=str_pad($units,$decimals+1,'0',STR_PAD_LEFT);
        return ['type'=>$type,'transaction_id'=>$key,'user_id'=>ltrim((string)$user,'0')?:'0','network'=>$network,'currency'=>$currency,'amount'=>substr($padded,0,-$decimals).'.'.substr($padded,-$decimals),'address'=>$address];
    }
}
