<?php
namespace App\Console\Commands;
use Illuminate\Console\Command;
class CheckWalletsCommand extends Command
{
    protected $signature='tron:check-wallets';
    protected $description='Disabled legacy wallet scanner';
    public function handle(): int
    {
        $this->error('Legacy scanner disabled.');
        return self::FAILURE;
    }
}
