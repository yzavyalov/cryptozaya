<?php
namespace App\Http\Controllers;

use App\Services\ColdWallet\ColdPaymentService;
use App\Services\Operations\WithdrawalChallengeRequired;
use Illuminate\Http\{Request,JsonResponse};
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Throwable;

class ColdPaymentController extends Controller
{
    private function user(Request $request): int {
        abort_unless(config('cold_payment.enabled')===true,404);

        abort_unless(
            $request->isSecure() ||
            (
                app()->environment('local') &&
                in_array($request->getHost(), [
                    'localhost', '127.0.0.1', '::1', '[::1]'
                ], true)
            ),
            403
        );
        $id=Auth::id();
        abort_unless($id && (int)$request->session()->get('security_verified_user_id')===(int)$id,403);
        return (int)$id;
    }
    private function payload(Request $request,array $fields): array {
        if (!$request->isJson()) throw new \RuntimeException('JSON required.');
        $data=$request->json()->all();
        if (array_diff(array_keys($data),$fields)||array_diff($fields,array_keys($data)))
            throw new \RuntimeException('Invalid request fields.');
        return $data;
    }
    private function text(array $data,string $key,int $max,bool $empty=false): string {
        $v=$data[$key]??null;
        if (!is_string($v)||strlen($v)>$max||(!$empty&&$v==='')) throw new \RuntimeException('Invalid field.');
        return $v;
    }
    private function reply(array $result,int $status=200): JsonResponse {
        return response()->json($result,$status)->header('Cache-Control','no-store, private');
    }
    public function quote(Request $request,ColdPaymentService $service,int $walletId): JsonResponse {
        $id=$this->user($request);
        try {
            $d=$this->payload($request,['asset','recipient','amount']);
            return $this->reply(['ok'=>true,'data'=>$service->quote($id,$walletId,
                $this->text($d,'asset',8),$this->text($d,'recipient',128),$this->text($d,'amount',38))]);
        } catch(Throwable) { return $this->reply(['ok'=>false,'message'=>'Quote unavailable. Check amount, address and network.'],422); }
    }
    public function prepare(Request $request,ColdPaymentService $service,int $walletId): JsonResponse {
        $id=$this->user($request);
        try {
            $d=$this->payload($request,['asset','recipient','amount','maxFeeUnits']);
            return $this->reply(['ok'=>true,'data'=>$service->prepare($id,$request->session()->getId(),$walletId,
                $this->text($d,'asset',8),$this->text($d,'recipient',128),$this->text($d,'amount',38),
                $this->text($d,'maxFeeUnits',78))]);
        } catch(Throwable) { return $this->reply(['ok'=>false,'message'=>'Preparation rejected. Refresh quote and check pending payments.'],422); }
    }
    public function submit(Request $request,ColdPaymentService $service): JsonResponse {
        $id=$this->user($request);
        if (config('cold_payment.broadcast_enabled')!==true) return $this->reply(['ok'=>false,'message'=>'Broadcast disabled.'],403);
        try {
            $d=$this->payload($request,['operation_id','signature','security_answer']);
            $op=$this->text($d,'operation_id',36);
            $sig=$this->text($d,'signature',132);
            if (!Str::isUuid($op)||!preg_match('/^(?:0x)?[0-9a-f]{130}$/iD',$sig))
                throw new \RuntimeException('Invalid submission.');
            $result=$service->submit($id,$request->session()->getId(),$op,$sig,$this->text($d,'security_answer',1024,true));
            return $this->reply(['ok'=>$result['status']==='submitted','data'=>$result],
                $result['status']==='submitted'?200:202);
        } catch(WithdrawalChallengeRequired $e) {
            return $this->reply(['ok'=>false,'challenge_required'=>true,'question'=>$e->question,
                'message'=>$e->getMessage()],409);
        } catch(Throwable) {
            // A DB/network failure might have occurred after claiming the ticket.
            return $this->reply(['ok'=>false,'message'=>'Payment not confirmed. Check transaction history before any new payment.'],422);
        }
    }
}
