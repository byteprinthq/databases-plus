<?php

declare(strict_types=1);

namespace Databases;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\File;
use Pterodactyl\Models\Database;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

/**
 * Work that is longer than one request, with where it stands.
 *
 * @property string $id
 * @property int $server_id
 * @property int $database_id
 * @property int|null $user_id
 * @property 'import'|'export'|'copy'|'empty' $kind
 * @property 'upload'|'waiting'|'running'|'stopping'|'done'|'failed'|'stopped' $status
 * @property string $name
 * @property int $done
 * @property int $total
 * @property array<string, mixed> $about
 * @property string|null $trouble
 */
final class Task extends Model
{
    use HasUuids;

    public const array BUSY = ['waiting', 'running', 'stopping'];

    private float $looked = 0;

    protected $table = 'dbplus_tasks';

    protected $guarded = [];

    protected $casts = ['about' => 'array', 'done' => 'integer', 'total' => 'integer', 'server_id' => 'integer', 'database_id' => 'integer', 'user_id' => 'integer'];

    /** @return BelongsTo<Server, $this> */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    /** @return BelongsTo<Database, $this> */
    public function base(): BelongsTo
    {
        return $this->belongsTo(Database::class, 'database_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public static function root(): string
    {
        return storage_path('app/databases-plus');
    }

    /** Its own folder, never named by anything a person wrote. */
    public function folder(): string
    {
        $folder = self::root().'/'.$this->id;
        // Made by somebody else, such as root on the command line, it may be closed to the web server.
        if (! is_dir($folder) && ! @mkdir($folder, 0700, true) && ! is_dir($folder)) {
            throw Trouble::say('no_write');
        }

        return $folder;
    }

    public function file(string $name): string
    {
        return $this->folder().'/'.$name;
    }

    public function clear(): void
    {
        File::deleteDirectory(self::root().'/'.$this->id);
    }

    /** @param array<string, mixed> $about */
    public function note(array $about, ?int $done = null): void
    {
        $this->about = [...$this->about, ...$about];
        $this->done = $done ?? $this->done;
        $this->updated_at = now();
        $this->save();
    }

    /** Whether a person asked to stop it since we last looked. */
    public function stopped(): bool
    {
        return self::query()->whereKey($this->id)->value('status') !== 'running';
    }

    /** Asked between the steps of a part: goes on only while nobody stopped it and the person still may. */
    public function still(): void
    {
        if (microtime(true) - $this->looked < 1) {
            return;
        }
        if ($this->stopped()) {
            throw Trouble::say('stopped', about: ['halts' => true]);
        }
        Rules::still($this);
        $this->looked = microtime(true);
    }

    /** Whether something is already at work on this database, as the one read or the one written. */
    public static function busy(int $base): bool
    {
        return self::query()->whereIn('status', self::BUSY)->where(fn (Builder $query) => $query->where('database_id', $base)->orWhere('about->target', $base))->exists();
    }
}
