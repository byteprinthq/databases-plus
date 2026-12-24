<?php

declare(strict_types=1);

namespace Databases;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Pterodactyl\Facades\Hashids;
use Pterodactyl\Models\Database;
use Pterodactyl\Models\Server;
use Throwable;

final class BrowseController extends Controller
{
    public function about(Request $request, Server $server): JsonResponse
    {
        abort_unless($request->user()->can('database.read', $server), 403, Rules::say('not_allowed'));
        $bases = Database::query()->with('host')->where('server_id', $server->id)->orderBy('database')->get();

        return new JsonResponse([
            'databases' => $bases->map(fn (Database $base): array => ['id' => Hashids::encode($base->id), 'name' => $base->database, 'on' => Rules::covers($base->host)])->all(),
            'parts' => Rules::parts($request->user(), $server),
            // The panel's own right to set a new password, for when a database no longer lets us in.
            'rotate' => $request->user()->can('database.update', $server),
            // Where phpMyAdmin is set up, for those who can do it.
            'setup' => $request->user()->root_admin && ! Rules::opens(),
            'limits' => ['seconds' => Rules::number('seconds'), 'rows' => Rules::number('sql_rows'), 'import' => Rules::importMegabytes($server) * 1024 * 1024, 'hours' => Rules::number('keep_hours'), 'part' => TasksController::PART],
        ]);
    }

    public function tables(Request $request, Server $server, string $base): JsonResponse
    {
        $found = Rules::need($request, $server, $base, 'see');
        try {
            $link = Link::look($found);

            return new JsonResponse(['tables' => Table::all($link), 'maria' => $link->maria, 'version' => sprintf('%d.%d', intdiv($link->version, 10000), intdiv($link->version, 100) % 100)]);
        } catch (Throwable $error) {
            throw Trouble::from($error);
        }
    }

    public function structure(Request $request, Server $server, string $base): JsonResponse
    {
        $found = Rules::need($request, $server, $base, 'see');
        $name = (string) Input::read($request, ['table' => ['required', 'string', 'max:64']])['table'];
        try {
            $link = Link::look($found);
            $table = Table::find($link, $name);
            $indexes = [];
            foreach ($link->all('SELECT INDEX_NAME AS name, NON_UNIQUE AS twice, INDEX_TYPE AS type, COLUMN_NAME AS column_name FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY INDEX_NAME, SEQ_IN_INDEX', [$table->name]) as $row) {
                $indexes[(string) $row['name']] ??= ['name' => $row['name'], 'unique' => $row['twice'] === '0', 'type' => $row['type'], 'columns' => []];
                $indexes[(string) $row['name']]['columns'][] = (string) $row['column_name'];
            }
            $links = [];
            foreach ($link->all('SELECT CONSTRAINT_NAME AS name, COLUMN_NAME AS column_name, REFERENCED_TABLE_NAME AS other, REFERENCED_COLUMN_NAME AS other_column FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND REFERENCED_TABLE_NAME IS NOT NULL ORDER BY CONSTRAINT_NAME, ORDINAL_POSITION', [$table->name]) as $row) {
                $links[(string) $row['name']] ??= ['name' => $row['name'], 'columns' => [], 'table' => $row['other'], 'others' => []];
                $links[(string) $row['name']]['columns'][] = (string) $row['column_name'];
                $links[(string) $row['name']]['others'][] = (string) $row['other_column'];
            }
            $made = $link->ask(($table->view ? 'SHOW CREATE VIEW ' : 'SHOW CREATE TABLE ').$table->sql())->fetch(\PDO::FETCH_NUM);

            return new JsonResponse(['name' => $table->name, 'view' => $table->view, 'columns' => array_values($table->columns), 'key' => $table->key, 'indexes' => array_values($indexes), 'links' => array_values($links), 'made' => mb_scrub((string) ($made[1] ?? ''))]);
        } catch (Throwable $error) {
            throw Trouble::from($error);
        }
    }
}
