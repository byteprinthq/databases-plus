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
 * @property int|null $database_id one of the panel, or
 * @property string|null $own_id one of ours, or
 * @property int|null $panel_id one of the panel, for the kinds of work version 1 does not know
 * @property int|null $user_id
 * @property 'import'|'export'|'copy'|'empty'|'save'|'back'|'fetch' $kind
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

    /** Done by a process of its own, see Desk. */
    private const array ALONE = ['save', 'back', 'fetch'];

    /** @param Builder<Task> $query @return Builder<Task> */
    public static function alone(Builder $query): Builder
    {
        return $query->where(fn (Builder $query) => $query->whereNotNull('own_id')->orWhereIn('kind', self::ALONE));
    }

    /** The part whose rights count for it. */
    public function part(): string
    {
        return $this->kind === 'save' ? 'copies' : $this->kind;
    }

    public function byItself(): bool
    {
        return $this->own_id !== null || in_array($this->kind, self::ALONE, true);
    }

    protected $table = 'dbplus_tasks';

    protected $guarded = [];

    protected $casts = ['about' => 'array', 'done' => 'integer', 'total' => 'integer', 'server_id' => 'integer', 'database_id' => 'integer', 'panel_id' => 'integer', 'user_id' => 'integer'];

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

    /** @return BelongsTo<Own, $this> */
    public function own(): BelongsTo
    {
        return $this->belongsTo(Own::class);
    }

    /** @return BelongsTo<Database, $this> */
    public function apart(): BelongsTo
    {
        return $this->belongsTo(Database::class, 'panel_id');
    }

    /**
     * Where a copy, bringing one back or fetching is written down. Version 1 breaks off at a kind of work it does not know, so after "byp undo"
     * it must not find these with a database of the panel.
     *
     * @return array{panel_id: int}|array{own_id: string}
     */
    public static function aside(Base $base): array
    {
        return $base->panel !== null ? ['panel_id' => $base->panel->id] : ['own_id' => $base->own->id];
    }

    public function held(): ?Base
    {
        $one = $this->own_id !== null ? $this->own : $this->base ?? $this->apart;

        return $one === null ? null : Base::from($one);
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
    public static function busy(Base $base): bool
    {
        return self::query()->whereIn('status', self::BUSY)->where(fn (Builder $query) => self::of($query, $base))->exists();
    }

    /** Begun at this database, not only aimed at it. @param Builder<Task> $query @return Builder<Task> */
    public static function at(Builder $query, Base $base): Builder
    {
        return $base->panel !== null ? $query->where('database_id', $base->panel->id)->orWhere('panel_id', $base->panel->id) : $query->where('own_id', $base->own?->id);
    }

    /** @param Builder<Task> $query @return Builder<Task> */
    public static function of(Builder $query, Base $base): Builder
    {
        return $query->where(fn (Builder $query) => self::at($query, $base))->orWhere('about->target', $base->panel->id ?? $base->own?->id);
    }
}
