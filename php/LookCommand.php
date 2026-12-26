<?php

declare(strict_types=1);

namespace Databases;

use Illuminate\Console\Command;
use Throwable;

/** Looks at a MySQL somewhere else. What to look at comes in through the standard input, so no password stands in the list of processes. */
final class LookCommand extends Command
{
    protected $signature = 'databases-plus:look';

    protected $description = 'Looks at a database on another host. Started by the panel itself.';

    protected $hidden = true;

    public function handle(): int
    {
        try {
            $want = json_decode((string) stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
            app()->setLocale((string) $want['locale']);
            $said = ['seen' => Fetch::look($want['from'], $want['ip'])];
        } catch (Throwable $error) {
            $said = ['trouble' => Trouble::from($error)->getMessage()];
        }
        fwrite(STDOUT, json_encode($said, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));

        return self::SUCCESS;
    }
}
