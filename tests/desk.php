<?php

// What the tests of the desk share: a host and databases of one kind on it, and waiting for what runs by itself.
declare(strict_types=1);

use Databases\Making;

require __DIR__.'/hosts.php';
$server->update(['database_limit' => 50]);
/** Two databases of this server and one of another. Null when there is no host of this kind. */
$open = function (string $kind) use ($hosts, $add, $server, $other): ?array {
    if (! isset($hosts[$kind])) {
        return null;
    }
    $add($hosts[$kind]);

    return [Making::make($server, $kind, 'desk'), Making::make($server, $kind, 'two'), Making::make($other, $kind, 'theirs')];
};
/** The newest task once it is over. */
$over = function (int $seconds = 60) use ($ask, $json, $admin): array {
    for ($wait = 0; $wait < $seconds * 5; $wait++) {
        $ask($admin, 'GET', '/tasks');
        if (! in_array($json('0.status'), ['queued', 'running', 'waiting'], true)) {
            break;
        }
        usleep(200_000);
    }

    return $json('0') ?? [];
};
$bring = function (Pterodactyl\Models\User $user, string $name, string $bytes, ?string $into = null) use ($ask, $json, $over): array {
    $code = $ask($user, 'POST', '/import', ['name' => $name, 'size' => strlen($bytes)] + ($into === null ? [] : ['into' => $into]));
    if ($code !== 200) {
        return ['status' => $code, 'trouble' => $json('message')];
    }
    $id = $json('id');
    foreach (str_split($bytes, 1 << 20) as $at => $part) {
        $ask($user, 'PUT', "/tasks/$id/part?at=".($at << 20), $part);
    }
    $ask($user, 'POST', "/tasks/$id/start");

    return $over();
};
$take = function (Pterodactyl\Models\User $user, array $how) use ($ask, $json, $over): string {
    if ($ask($user, 'POST', '/export', $how + ['tables' => null, 'what' => 'both', 'for' => 'import', 'gz' => false]) !== 200) {
        return 'refused: '.$json('message');
    }
    $task = $over();
    if (($task['status'] ?? '') !== 'done') {
        return ($task['status'] ?? '').': '.($task['trouble'] ?? '').' '.($task['details'] ?? '');
    }
    return (string) file_get_contents(Databases\Task::query()->findOrFail($task['id'])->file('out'));
};
/** Everything a helper without a right, and somebody else, tries. */
$walls = function (array $tries) use ($ask, $is, $people): void {
    foreach ($tries as [$method, $path, $body, $who]) {
        foreach (['stranger' => 404, 'noread' => 403] + array_fill_keys($who, 403) as $name => $code) {
            $is("$name $method $path", $code, $ask($people[$name], $method, $path, $body));
        }
        $is("nobody $method $path", 401, $ask(null, $method, $path, $body));
    }
};
