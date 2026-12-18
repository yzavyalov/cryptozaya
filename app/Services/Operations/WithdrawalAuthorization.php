<?php
namespace App\Services\Operations;

use App\Services\Security\SecurityQuestionService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

final class WithdrawalAuthorization
{
    public static function required(string $amount, string $balance): bool
    {
        $amount = OutgoingPreflight::integer($amount);
        $balance = OutgoingPreflight::integer($balance);
        // amount * 5 > balance; compare decimal strings without float or overflow.
        $five = '0';
        for ($i=0; $i<5; $i++) {
            // add() accepts at most 78 digits; fail closed on overflow.
            $five = OutgoingPreflight::add($five, $amount);
        }
        return strlen($five)>strlen($balance) || (strlen($five)===strlen($balance) && strcmp($five,$balance)>0);
    }

    public function authorize(int $userId, string $fingerprint, string $amount, string $balance, string $answer): void
    {
        $user = Auth::user();
        $questions = app(SecurityQuestionService::class);
        if (!$user || (int)$user->id !== $userId || (int)session()->get('security_verified_user_id') !== $userId || !$questions->isConfigured($user)) {
            throw new RuntimeException('Verified session required.');
        }
        if (!self::required($amount,$balance)) {
            if ($questions->isLocked($user)) throw new RuntimeException('Security lock active.');
            return;
        }
        $key = 'withdrawal-challenge:user:'.$userId;
        $binding = hash('sha256', session()->getId().':'.$fingerprint);
        Cache::lock($key.':lock',60)->block(5,function () use ($key,$binding,$user,$questions,$answer) {
            $state = Cache::get($key);
            if (!is_array($state) || ($state['expires'] ?? 0)<=time()) {
                $ttl = (int)config('security_questions.challenge_ttl',300);
                $state = ['question'=>$questions->randomQuestionId($user),'binding'=>$binding,'expires'=>time()+$ttl,'used'=>false];
                Cache::put($key,$state,$ttl);
                throw new WithdrawalChallengeRequired($questions->question($state['question']), 'Answer the security question to authorize this transfer.');
            }
            if ($state['used'] || $state['question'] !== $questions->randomQuestionId($user)) {
                $state=['question'=>$questions->randomQuestionId($user),'binding'=>$binding,'expires'=>time()+(int)config('security_questions.challenge_ttl',300),'used'=>false];
                Cache::put($key,$state,(int)config('security_questions.challenge_ttl',300));
                throw new WithdrawalChallengeRequired($questions->question($state['question']),'Confirm again.');
            }
            $question = $questions->question($state['question']);
            if ($question===null) throw new RuntimeException('Invalid challenge.');
            if ($state['used'] || !hash_equals($state['binding'],$binding)) {
                // Keep the same question and original expiry; require a fresh answer.
                $state['binding']=$binding; $state['used']=false;
                Cache::put($key,$state,max(1,$state['expires']-time()));
                throw new WithdrawalChallengeRequired($question,'Transfer changed or authorization used. Confirm again.');
            }
            if ($questions->isLocked($user)) throw new WithdrawalChallengeRequired($question,'Too many attempts. Try again after the security lock expires.');
            if ($answer==='') throw new WithdrawalChallengeRequired($question,'Answer the security question.');
            if (!$questions->verify($user,$state['question'],$answer)) throw new WithdrawalChallengeRequired($question,'Incorrect answer. Remaining attempts: '.$questions->remainingAttempts($user));
            if ($state['expires']<=time()) throw new WithdrawalChallengeRequired($question,'Authorization expired. Submit again.');
            $state['used']=true;
            Cache::put($key,$state,max(1,$state['expires']-time()));
        });
    }
}
