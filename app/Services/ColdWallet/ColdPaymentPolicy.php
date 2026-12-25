<?php
namespace App\Services\ColdWallet;

use App\Services\Operations\OutgoingPreflight;
use App\Services\Operations\WithdrawalAuthorization;

class ColdPaymentPolicy
{
    public function quote(array $intent): array {
        return app(OutgoingPreflight::class)->quote(
            $intent['network'],$intent['asset'],$intent['sender'],$intent['recipient'],$intent['amount']
        );
    }

    public function authorize(int $userId,string $fingerprint,string $units,string $balance,string $answer): void {
        app(WithdrawalAuthorization::class)->authorize($userId,$fingerprint,$units,$balance,$answer);
    }
}
