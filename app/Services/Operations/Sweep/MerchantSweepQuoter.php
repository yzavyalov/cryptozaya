<?php

namespace App\Services\Operations\Sweep;

use App\Services\Operations\OutgoingPreflight;
use App\Services\Operations\TransferForm;
use App\Services\Operations\WalletBalanceSnapshot;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/** Plans only: never signs, reserves main balance, sends or marks a receipt collected. */
final class MerchantSweepQuoter
{
    public function __construct(private MerchantSweepQuoteProvider $provider) {}

    private function validatedQuote(array $quote, string $expectedUnits, string $asset, string $native): array
    {
        if (($quote['asset'] ?? null) !== $asset || ($quote['native'] ?? null) !== $native
            || OutgoingPreflight::integer($quote['amount_units'] ?? null) !== $expectedUnits) {
            throw new RuntimeException('Quote identity mismatch.');
        }
        $balance = OutgoingPreflight::integer($quote['asset_units'] ?? null);
        $nativeBalance = OutgoingPreflight::integer($quote['native_units'] ?? null);
        $fee = OutgoingPreflight::integer($quote['fee_units'] ?? null);
        if ($fee === '0' || ($asset === $native && $balance !== $nativeBalance)) throw new RuntimeException('Invalid quote.');
        return [$balance, $nativeBalance, $fee];
    }

    private function ownership(object $batch): bool
    {
        $merchant = DB::table('merchants')->where('id', $batch->merchant_id)->first(['id', 'status']);
        if (!$merchant || (int) $merchant->status !== 2) return false;
        foreach ([[$batch->source_wallet_id, 1, $batch->source_address], [$batch->main_wallet_id, 3, $batch->main_address]] as [$id, $role, $address]) {
            $wallet = DB::table('merchant_wallets')->where('id', $id)->first(['id','merchant_id','network','number','status']);
            if (!$wallet || (int) $wallet->merchant_id !== (int) $batch->merchant_id || $wallet->network !== $batch->network
                || (int) $wallet->status !== $role || MerchantSweepWallets::uniqueAddress($wallet, false) !== $address) return false;
        }
        if (DB::table('merchant_wallets')->where('merchant_id', $batch->merchant_id)
            ->where('network', $batch->network)->where('status', 3)->count() !== 1) return false;
        return $batch->source_address !== $batch->main_address
            && (int) $batch->active_wallet_id === (int) $batch->source_wallet_id;
    }

    private function store(object $batch, array $fields): string
    {
        $changed = DB::table('merchant_sweep_batches')->where('id', $batch->id)
            ->where('state', $batch->state)->where('active_wallet_id', $batch->source_wallet_id)
            ->where('principal_units', $batch->principal_units)->update($fields + ['updated_at' => now()]);
        if ($changed !== 1) return 'retry';
        return match ($fields['state']) {
            'ready_for_funding', 'ready_for_sweep' => 'done',
            'review' => 'review',
            default => 'retry',
        };
    }

    public function quote(string $id, bool $refresh = false): string
    {
        if (!config('merchant_processing.sweep_planning') || MerchantSweepPlanner::floor() === null) return 'retry';
        $batch = DB::table('merchant_sweep_batches')->where('id', $id)->first();
        if (!$batch) return 'review';
        if (!$refresh && in_array($batch->state, ['ready_for_funding','ready_for_sweep'], true)) return 'done';
        if ($batch->state === 'review') return 'review';
        if (!in_array($batch->state, $refresh ? ['planned','quote_retry','waiting_main_funds','ready_for_funding','ready_for_sweep','funded'] : ['planned','quote_retry','waiting_main_funds'], true)) return 'review';
        if (!$this->ownership($batch)) return $this->store($batch, ['state'=>'review','last_result'=>'wallet_identity_changed']);

        $native = $batch->network === 'ethereum' ? 'ETH' : 'TRX';
        $nativeDecimals = $batch->network === 'ethereum' ? 18 : 6;
        try {
            $principal = OutgoingPreflight::integer($batch->principal_units);
            $amount = WalletBalanceSnapshot::decimal($principal, (int) $batch->decimals);
            TransferForm::validate($batch->network, $batch->asset, $amount, $batch->main_address);
            [$assetBalance, $nativeBalance, $sweepFee] = $this->validatedQuote(
                $this->provider->quote($batch->network, $batch->asset, $batch->source_address, $batch->main_address, $amount),
                $principal, $batch->asset, $native
            );
            if (!$this->ownership($batch)) return $this->store($batch, ['state'=>'review','last_result'=>'wallet_identity_changed']);
            $quoted = [
                'source_asset_units'=>$assetBalance,'source_native_units'=>$nativeBalance,'sweep_fee_units'=>$sweepFee,
                'funding_units'=>null,'main_native_units'=>null,'funding_fee_units'=>null,
                'quoted_at'=>now(),'quote_expires_at'=>now()->addSeconds(60),
            ];
            if (!OutgoingPreflight::sufficient($assetBalance, $principal)) {
                return $this->store($batch, $quoted + ['state'=>'review','last_result'=>'principal_not_present']);
            }
            // Preserve all verified principal, including native deposits. Main pays the actual network funding.
            $required = $batch->asset === $native ? ExactUnits::add($principal, $sweepFee) : $sweepFee;
            $deficit = ExactUnits::deficit($required, $nativeBalance);
            $quoted['funding_units'] = $deficit;
            if ($deficit === '0') {
                return $this->store($batch, $quoted + ['state'=>'ready_for_sweep','last_result'=>'quote_only']);
            }
            $fundAmount = WalletBalanceSnapshot::decimal($deficit, $nativeDecimals);
            TransferForm::validate($batch->network, $native, $fundAmount, $batch->source_address);
            [, $mainBalance, $fundFee] = $this->validatedQuote(
                $this->provider->quote($batch->network, $native, $batch->main_address, $batch->source_address, $fundAmount),
                $deficit, $native, $native
            );
            $quoted['main_native_units'] = $mainBalance;
            $quoted['funding_fee_units'] = $fundFee;
            $enough = OutgoingPreflight::sufficient($mainBalance, ExactUnits::add($deficit, $fundFee));
            if (!$this->ownership($batch)) return $this->store($batch, ['state'=>'review','last_result'=>'wallet_identity_changed']);
            return $this->store($batch, $quoted + [
                'state'=>$enough ? 'ready_for_funding' : 'waiting_main_funds',
                'last_result'=>$enough ? 'quote_only' : 'insufficient_main_native',
            ]);
        } catch (Throwable) {
            // In particular ETH estimateGas can reject a zero-gas sender. Do not invent a funding amount.
            return $this->store($batch, [
                'state'=>'quote_retry','last_result'=>'quote_unavailable','quoted_at'=>null,'quote_expires_at'=>null,
                'source_asset_units'=>null,'source_native_units'=>null,'sweep_fee_units'=>null,
                'funding_units'=>null,'main_native_units'=>null,'funding_fee_units'=>null,
            ]);
        }
    }
}
