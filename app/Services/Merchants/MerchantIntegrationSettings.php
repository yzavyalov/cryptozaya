<?php

namespace App\Services\Merchants;

use App\Services\MerchantTokenService;
use App\Services\Operations\SandboxCallbackSettings;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class MerchantIntegrationSettings
{
    /** Preferences only: the payment-link adapters are introduced separately. */
    public const WALLETS = [
        'tronlink'=>'TronLink', 'trust'=>'Trust Wallet', 'metamask'=>'MetaMask',
        'okx'=>'OKX Wallet', 'tokenpocket'=>'TokenPocket', 'bitget'=>'Bitget Wallet',
        'coinbase'=>'Coinbase Wallet', 'imtoken'=>'imToken', 'walletconnect'=>'WalletConnect',
    ];

    public function __construct(private MerchantTokenService $tokens) {}

    /** A cabinet member may manage only an active or unpaid merchant. Caller is authenticated. */
    private function locked(int $userId, int $merchantId): object
    {
        $merchant=DB::table('merchants')->where('id',$merchantId)->lockForUpdate()->first(['id','status','token']);
        $membership=DB::table('merchant_user')->where('user_id',$userId)->where('merchant_id',$merchantId)->lockForUpdate()->first();
        abort_unless($merchant && $membership,404);
        abort_unless(in_array((int)$merchant->status,[1,2],true),403);
        return $merchant;
    }

    private function save(int $merchantId,array $fields): void
    {
        $row=DB::table('merchant_integration_settings')->where('merchant_id',$merchantId);
        if ($row->exists()) $row->update($fields+['updated_at'=>now()]);
        else DB::table('merchant_integration_settings')->insert($fields+['merchant_id'=>$merchantId,'created_at'=>now(),'updated_at'=>now()]);
    }

    /** Rotation changes the API hash and retrievable encrypted copy in one commit. */
    public function issue(int $userId,int $merchantId,bool $confirmed,string $expectedRevision): string
    {
        return DB::transaction(function () use ($userId,$merchantId,$confirmed,$expectedRevision) {
            $merchant=$this->locked($userId,$merchantId);
            abort_if(!empty($merchant->token) && !$confirmed,409,'Confirm replacement of the current token.');
            $revision=DB::table('merchant_integration_settings')->where('merchant_id',$merchantId)->value('token_revision');
            $current=empty($merchant->token)?'none':($revision??'legacy');
            abort_unless(hash_equals($current,$expectedRevision),409,'Token changed. Reload the merchant page.');
            $token=$this->tokens->createToken();
            if (!is_string($token) || !preg_match('/^[a-f0-9]{64}$/D',$token)) throw new RuntimeException('Credential generation failed.');
            $encrypted=Crypt::encryptString(json_encode(['merchant_id'=>$merchantId,'token'=>$token],JSON_THROW_ON_ERROR));
            DB::table('merchants')->where('id',$merchantId)->update(['token'=>hash('sha256',$token),'updated_at'=>now()]);
            $this->save($merchantId,['encrypted_token'=>$encrypted,'token_issued_at'=>now(),'token_revision'=>(string)Str::uuid()]);
            return $token;
        },3);
    }

    public function reveal(int $userId,int $merchantId): string
    {
        return DB::transaction(function () use ($userId,$merchantId) {
            $merchant=$this->locked($userId,$merchantId);
            $cipher=DB::table('merchant_integration_settings')->where('merchant_id',$merchantId)->value('encrypted_token');
            abort_unless(is_string($cipher) && is_string($merchant->token),409,'Token cannot be recovered. Generate a replacement.');
            try {
                $data=json_decode(Crypt::decryptString($cipher),true,512,JSON_THROW_ON_ERROR);
            } catch (Throwable) {
                abort(409,'Token cannot be recovered. Generate a replacement.');
            }
            $token=$data['token']??null;
            abort_unless(($data['merchant_id']??null)===$merchantId && is_string($token) && preg_match('/^[a-f0-9]{64}$/D',$token)
                && hash_equals($merchant->token,hash('sha256',$token)),409,'Token cannot be recovered. Generate a replacement.');
            return $token;
        },3);
    }

    public function configure(int $userId,int $merchantId,string $mode,array $wallets,?string $callback): void
    {
        abort_unless(in_array($mode,['h2h','redirect'],true),422);
        foreach ($wallets as $wallet) abort_unless(is_string($wallet) && array_key_exists($wallet,self::WALLETS),422);
        abort_unless(count($wallets)===count(array_unique($wallets)),422);
        abort_unless($callback===null || SandboxCallbackSettings::validUrl($callback),422);
        DB::transaction(function () use ($userId,$merchantId,$mode,$wallets,$callback) {
            $this->locked($userId,$merchantId);
            $this->save($merchantId,['integration_mode'=>$mode,
                'payment_wallets'=>json_encode(array_values($wallets),JSON_THROW_ON_ERROR),'requested_callback_url'=>$callback]);
        },3);
    }
}
