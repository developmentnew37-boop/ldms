<?php

namespace App\Console\Commands;

use App\Support\HorizonInstanceLock;
use Laravel\Horizon\Console\HorizonCommand;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'horizon')]
class StartHorizonCommand extends HorizonCommand
{
    /**
     * @return int|void
     */
    public function handle(MasterSupervisorRepository $masters)
    {
        if (! $this->laravel->environment('local')) {
            return parent::handle($masters);
        }

        $lock = $this->laravel->make(HorizonInstanceLock::class);

        if (! $lock->acquire()) {
            $this->components->error('Horizon is already running on this machine. Stop the other copy before starting a new one.');

            return self::FAILURE;
        }

        try {
            return parent::handle($masters);
        } finally {
            $lock->release();
        }
    }
}
