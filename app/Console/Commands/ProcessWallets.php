<?php
namespace App\Console\Commands;
use Illuminate\Console\Command;
class ProcessWallets extends Command
{
    protected $signature='wallets:process';
    protected $description='Disabled legacy wallet processing';
    public function handle(): int
    {
        $this->error('Legacy balance processing disabled. Use verified incoming pipeline.');
        return self::FAILURE;
    }
}
