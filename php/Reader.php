<?php

declare(strict_types=1);

namespace Databases;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;

/**
 * A second user of a database who may only read. The host enforces it, not we.
 *
 * @property int $id
 * @property int|null $database_id
 * @property string|null $own_id
 * @property string $username
 * @property string|null $remote
 * @property string $password
 */
final class Reader extends Model
{
    public const null UPDATED_AT = null;

    protected $table = 'dbplus_readers';

    protected $guarded = [];

    protected $hidden = ['password'];

    protected $casts = ['database_id' => 'integer'];

    public function secret(): string
    {
        return Crypt::decryptString($this->password);
    }
}
