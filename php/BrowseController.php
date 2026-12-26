<?php

declare(strict_types=1);

namespace Databases;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Pterodactyl\Models\Server;
use Throwable;

final class BrowseController extends Controller
{
    public function about(Request $request, Server $server): JsonResponse
    {
        abort_unless($request->user()->can('database.read', $server), 403, Rules::say('not_allowed'));
        $bases = Base::all($server);
        $user = $request->user();
        $makes = $user->can('database.create', $server) && Allowed::open($server);

        return new JsonResponse([
            'databases' => array_map(fn (Base $base): array => ['id' => $base->id, 'name' => $base->name, 'kind' => $base->kind, 'on' => $base->covered(), 'home' => $base->home === $server->id], $bases),
            // What can be made here besides the kind of the panel, and how many places are taken.
            'kinds' => $makes ? Host::kinds($server) : [],
            // Whether one of the panel's own kind can be made as well: our page then offers all kinds behind one button.
            'panel' => $user->can('database.create', $server) && Host::panelHas($server),
            'used' => Making::count($server),
            'limit' => (int) $server->database_limit,
            'may' => ['make' => $makes, 'renew' => $user->can('database.update', $server), 'remove' => $user->can('database.delete', $server), 'secret' => $user->can('database.view_password', $server)],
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
            if ($found->kind === 'postgres') {
                $wire = Postgres\Look::only($found);

                return new JsonResponse(['tables' => Postgres\Table::all($wire), 'maria' => false, 'version' => explode(' ', $wire->settings['server_version'] ?? '')[0]]);
            }
            $link = Link::look($found->mysql());

            return new JsonResponse(['tables' => Table::all($link), 'maria' => $link->maria, 'version' => sprintf('%d.%d', intdiv($link->version, 10000), intdiv($link->version, 100) % 100)]);
        } catch (Throwable $error) {
            throw Trouble::from($error);
        }
    }

    public function structure(Request $request, Server $server, string $base): JsonResponse
    {
        $found = Rules::need($request, $server, $base, 'see');
        $name = (string) Input::read($request, ['table' => ['required', 'string', 'max:140']])['table'];
        try {
            if ($found->kind === 'postgres') {
                $wire = Postgres\Look::only($found);

                return new JsonResponse(Postgres\Table::find($wire, $name)->structure($wire));
            }
            $link = Link::look($found->mysql());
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
