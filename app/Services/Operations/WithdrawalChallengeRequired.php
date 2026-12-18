<?php
namespace App\Services\Operations;

final class WithdrawalChallengeRequired extends \RuntimeException
{
    public function __construct(public readonly string $question, string $message)
    {
        parent::__construct($message);
    }
}
