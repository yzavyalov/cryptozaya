<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UserSecurityAnswer extends Model
{
    protected $fillable = [
        'user_id',
        'question_id',
        'answer_hash',
    ];

    protected $hidden = [
        'answer_hash',
    ];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'question_id' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
