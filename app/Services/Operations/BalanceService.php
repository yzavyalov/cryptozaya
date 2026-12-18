<?php
namespace App\Services\Operations;
class BalanceService
{
    public function create($userId,$currencyID) { $this->disabled(); }
    public function topup($userId,$amount,$currencyID) { $this->disabled(); }
    public function reduction($userId,$amount,$currencyID) { $this->disabled(); }
    public function userBalanceCurrency($userId,$currencyID) { $this->disabled(); }
    private function disabled(): never
    {
        throw new \LogicException('Legacy balance ledger disabled; use exact blockchain balances.');
    }
}
