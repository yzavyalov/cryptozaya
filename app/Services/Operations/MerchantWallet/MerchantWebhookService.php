<?php
namespace App\Services\Operations\MerchantWallet;
final class MerchantWebhookService
{
    public function sendWebhook($merchant,$merchantTransactions): array { return $this->disabled(); }
    public function sendExampleDepositCallback($merchant): array { return $this->disabled(); }
    public function sendExampleWithdrawCallback($merchant): array { return $this->disabled(); }
    private function disabled(): array { return ['success'=>false,'status'=>null,'error'=>'Legacy callback disabled; use verified outbox or future sandbox']; }
}
