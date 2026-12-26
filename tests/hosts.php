<?php

// The hosts tests/kinds.php and the tests of the desk need, by kind. Real ones, in containers of their own. Their addresses come from the
// surroundings, for example DBPLUS_POSTGRES='host:5432:postgres:password'. Without one, that kind is left out and said so.
declare(strict_types=1);

$hosts = [];
foreach (['postgres' => 'DBPLUS_POSTGRES', 'mongo' => 'DBPLUS_MONGO', 'redis' => 'DBPLUS_REDIS'] as $kind => $name) {
    $given = explode(':', (string) getenv($name), 4);
    if (count($given) === 4) {
        $hosts[$kind] = ['kind' => $kind, 'name' => "$mark $kind", 'host' => $given[0], 'port' => (int) $given[1], 'username' => $given[2], 'password' => $given[3], 'tls' => 'off', 'connections' => 5, 'enabled' => true, 'scripts' => false];
    } else {
        echo "LEFT OUT $kind: $name is not set\n";
    }
}
$area = '//api/admin/extensions/databases-plus';
/** Adds a host through the page of the administrator and says its number. */
$add = function (array $data) use ($ask, $json, $admin, $area): ?int {
    $ask($admin, 'POST', "$area/hosts", $data);

    return $json('id');
};
register_shutdown_function(function () use ($mark): void {
    foreach (Databases\Host::query()->where('name', 'like', "$mark%")->get() as $one) {
        $one->bases()->get()->each(fn ($own) => rescue(fn () => Databases\Making::remove($own)));
        $one->bases()->delete();
        $one->delete();
    }
});
