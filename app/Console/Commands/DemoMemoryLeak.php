<?php

namespace App\Console\Commands;

use App\Jobs\GenerateBulkReceiptsJob;
use Illuminate\Console\Command;

class DemoMemoryLeak extends Command
{
    protected $signature = 'demo:memory-leak';
    protected $description = 'Run the memory leak demo with constrained memory';

    public function handle()
    {
        ini_set('memory_limit', '108M');
        
        $this->info('Memory limit set to 108MB');
        $this->info('Starting bulk receipt generation...');
        $this->info('Watch the memory grow until crash!');
        $this->newLine();
        
        // Run the job synchronously to see the crash
        (new GenerateBulkReceiptsJob())->handle();
    }
}