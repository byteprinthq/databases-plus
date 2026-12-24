<?php

declare(strict_types=1);

namespace Databases;

use Pterodactyl\Models\Database;

/** One database into another of the same server: written to a file, then read back in. Each side with its own user. */
final readonly class Copy
{
    public function __construct(private Task $task) {}

    public function go(float $until): bool
    {
        $target = Database::query()->with('host')->where('server_id', $this->task->server_id)->find($this->task->about['target']) ?? throw Trouble::say('gone');
        throw_unless(Rules::covers($target->host), Trouble::say('host_off'));
        $step = $this->task->about['step'] ?? 'out';
        if ($step === 'out') {
            if (! (new Export($this->task, $this->task->base))->go($until)) {
                return false;
            }
            $step = ($this->task->about['first_empty'] ?? false) ? 'empty' : 'in';
            $size = (int) filesize($this->task->file('out'));
            rename($this->task->file('out'), $this->task->file('in'));
            // The second half of the way: the file is read once more.
            $this->task->total = $size * 2;
            $this->task->note(['step' => $step, 'size' => $size], $size);
        }
        if ($step === 'empty') {
            if (! (new Emptying($this->task, $target))->go($until)) {
                return false;
            }
            $this->task->note(['step' => 'in']);
        }

        return (new Import($this->task, $target, (int) ($this->task->about['size'] ?? 0)))->go($until);
    }
}
