<?php

declare(strict_types=1);

namespace Databases;

use Illuminate\Console\Command;

final class CopiesCommand extends Command
{
    protected $signature = 'databases-plus:copies';

    protected $description = 'Begin the copies whose time has come.';

    public function handle(): int
    {
        Place::mend();
        $this->components->info(Plan::run().' begun.');

        return self::SUCCESS;
    }
}
