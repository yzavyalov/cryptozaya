<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Wallet extends Model
{
    protected $fillable = [
        'id',
        'user_id',
        'status',
        'is_hidden',
        'number',
        'label',
        'hex',
        'network',
        'publicKey',
        'privateKey',
        'storage_type',
    ];

    protected $hidden = [
        'privateKey',
    ];

    public const STORAGE_HOT = 'hot';

    public const STORAGE_COLD = 'cold';

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function walletBalance()
    {
        return $this->hasMany(
            WalletBalance::class,
            'wallet_id',
            'id'
        );
    }

    public function isCold(): bool
    {
        return $this->storage_type === self::STORAGE_COLD;
    }

    public function isHot(): bool
    {
        return $this->storage_type === self::STORAGE_HOT;
    }
}
