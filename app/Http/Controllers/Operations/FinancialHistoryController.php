<?php

namespace App\Http\Controllers\Operations;

use App\Http\Controllers\Controller;
use App\Services\Operations\FinancialHistory;
use App\Services\Operations\WalletBalanceSnapshot;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class FinancialHistoryController extends Controller
{
    public function index(Request $request, FinancialHistory $history)
    {
        $admin = $request->routeIs('financial.monitor');
        abort_if($admin && !auth()->user()->hasRole('admin'),403);
        $filters = $request->validate([
            'kind'=>'nullable|in:outgoing,incoming,legacy',
            'network'=>'nullable|in:tron,ethereum',
            'asset'=>'nullable|in:ETH,TRX,USDT,USDC',
            'status'=>'nullable|in:processing,submitted,unknown,confirmed,failed,observed,verified,credited,historical',
            'wallet'=>'nullable|integer|min:1',
            'recipient'=>'nullable|string|max:42',
            'date_from'=>'nullable|date_format:Y-m-d',
            'date_to'=>['nullable','date_format:Y-m-d', ...($request->filled('date_from') ? ['after_or_equal:date_from'] : [])],
        ]);
        $kind = $filters['kind'] ?? 'outgoing';
        $wallets = $admin ? collect() : DB::table('wallets')->where('user_id',auth()->id())->orderBy('id')->get(['id','label','number','network']);
        if (!$admin && isset($filters['wallet'])) abort_unless($wallets->contains(fn ($w) => (int)$w->id === (int)$filters['wallet']),404);
        $rows = $history->query((int)auth()->id(),$admin,$filters)->paginate(25)->withQueryString();
        foreach ($rows as $row) {
            if ($kind === 'incoming' && $row->origin !== 'internal') {
                try { $row->amount = WalletBalanceSnapshot::decimal($row->amount_units,(int)$row->decimals); }
                catch (\Throwable) { $row->amount = 'Unavailable'; }
            }
            $this->prepareDisplay($row);
        }
        $historyRoute = $admin ? 'financial.monitor' : 'transactions.index';
        $statusOptions = match ($kind) {
            'outgoing' => ['processing','submitted','unknown','confirmed','failed'],
            'incoming' => $admin ? ['observed','verified','credited'] : ['confirmed','credited'],
            default => [],
        };
        return view('cabinet.operations.financial-history',compact(
            'rows','admin','filters','wallets','kind','historyRoute','statusOptions'
        ));
    }

    /** Presentation only. Never round amounts or change the financial journal. */
    private function prepareDisplay(object $row): void
    {
        $amount = (string) $row->amount;
        $row->displayAmount = preg_match('/^[0-9]+\.[0-9]+$/D', $amount)
            ? rtrim(rtrim($amount, '0'), '.')
            : $amount;

        $row->shortSender = $this->shortAddress($row->sender ?? null);
        $row->shortRecipient = $this->shortAddress($row->recipient ?? null);
        $row->displayHash = $row->tx_hash ?? null;
        $row->shortHash = $this->shortAddress($row->displayHash);
        $row->explorerUrl = null;
        if (is_string($row->displayHash) && preg_match('/^(0x)?[a-fA-F0-9]{64}$/D', $row->displayHash)) {
            $hex = preg_replace('/^0x/', '', $row->displayHash);
            $row->explorerUrl = match ($row->network) {
                'tron' => 'https://tronscan.org/#/transaction/'.$hex,
                'ethereum' => 'https://etherscan.io/tx/0x'.$hex,
                default => null,
            };
        }

        $row->statusColor = match($row->status) {
            'confirmed', 'credited' => 'success',
            'failed', 'invalid', 'rejected' => 'danger',
            'processing', 'submitted', 'observed', 'verified', 'unknown' => 'warning',
            default => 'secondary',
        };
        $row->isInternal = ($row->origin ?? null) === 'internal';
    }

    private function shortAddress(mixed $value): string
    {
        $text = (string) $value;
        return strlen($text) > 18
            ? substr($text, 0, 9).'…'.substr($text, -7)
            : ($text === '' ? '—' : $text);
    }
}
