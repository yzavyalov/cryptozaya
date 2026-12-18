<?php
namespace App\Services\Operations;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class CryptoWebhookService
{
    public function handle(Request $request, string $network)
    {
        $data=json_decode($request->getContent(),true);
        if (!is_array($data)) return response()->json(['error'=>'Invalid JSON'],400);
        // Fail closed until scanners provide indexed, block-bound observations.
        $tokens=$network==='ethereum' ? ['USDT'=>config('services.ethereum.tokens.usdt'),'USDC'=>config('services.ethereum.tokens.usdc')] : ['USDT'=>'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t'];
        try { $row=IncomingTransferPayload::normalize($network,$data,$tokens); }
        catch (InvalidArgumentException) { return response()->json(['error'=>'Invalid or unsupported observation'],422); }
        return DB::transaction(function () use ($row) {
            $identity=array_intersect_key($row,array_flip(['network','tx_hash','event_key']));
            // Atomic upsert; on conflict leave the original observation untouched.
            DB::table('incoming_transfer_events')->upsert([$row+['status'=>'observed','created_at'=>now(),'updated_at'=>now()]],array_keys($identity),['event_key']);
            $saved=DB::table('incoming_transfer_events')->where($identity)->lockForUpdate()->first();
            if (!$saved || !hash_equals($saved->payload_hash,$row['payload_hash'])) return response()->json(['error'=>'Conflicting observation'],409);
            return response()->json(['ok'=>true,'event_id'=>$saved->id,'status'=>$saved->status,'credited'=>false]);
        },3);
    }
}
