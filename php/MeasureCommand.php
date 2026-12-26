<?php

declare(strict_types=1);

namespace Databases;

use Illuminate\Console\Command;

final class MeasureCommand extends Command
{
    protected $signature = 'databases-plus:measure';

    protected $description = 'Measure the size, rows and connections of every database now. The panel does it by itself once an hour.';

    public function handle(): int
    {
        $this->components->info(Measures::take().' measured.');

        return self::SUCCESS;
    }
}
