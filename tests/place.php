<?php

// A planned copy the scheduler begins as root: the web server can read it afterwards. Run as root in a test panel: php tests/place.php
declare(strict_types=1);

use Databases\Place;

require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
posix_geteuid() === 0 || exit("Run it as root.\n");
$asked = $wrong = 0;
$is = function (string $what, mixed $wanted, mixed $got) use (&$asked, &$wrong): void {
    $asked++;
    if ($wanted !== $got) {
        $wrong++;
        echo "WRONG $what: wanted ".json_encode($wanted).', got '.json_encode($got)."\n";
    }
};
$owner = fileowner(storage_path('app'));
$is('the storage belongs to somebody else than root', true, $owner !== 0);
$mine = [];
foreach (['databases-plus', 'databases-plus-copies'] as $name) {
    $root = storage_path("app/$name");
    is_dir($root) || mkdir($root, 0700);
    mkdir("$root/place-test", 0700);
    file_put_contents("$root/place-test/a", 'x');
    foreach ([$root, "$root/place-test", "$root/place-test/a"] as $one) {
        chown($one, 0);
        $mine[] = $one;
    }
}
$outside = tempnam('/tmp', 'place');
symlink($outside, storage_path('app/databases-plus/place-link'));
Place::mend();
clearstatcache();
foreach ($mine as $one) {
    $is("handed over: $one", $owner, fileowner($one));
}
$is('a link leads nowhere', 0, fileowner($outside));
unlink(storage_path('app/databases-plus/place-link'));
unlink($outside);
Place::settle();
$is('the process is the owner now', $owner, posix_geteuid());
$is('and its group', filegroup(storage_path('app')), posix_getegid());
$is('root is in none of its groups', false, in_array(0, posix_getgroups(), true));
$is('no way back', false, @posix_setuid(0));
foreach (['databases-plus', 'databases-plus-copies'] as $name) {
    $root = storage_path("app/$name");
    unlink("$root/place-test/a");
    rmdir("$root/place-test");
    $is("it can write in $name", true, is_writable($root));
}
echo "$asked asked, $wrong wrong\n";
exit($wrong > 0 ? 1 : 0);
