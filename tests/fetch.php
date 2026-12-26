<?php

// Bringing a database over from another host: which addresses the panel goes to, and the whole way. bench.php runs it. DBPLUS_AWAY names
// a real one that stands under a public address, as "mysql|postgres:address:port:database:user:password"; without it that part is left out.
declare(strict_types=1);

use Databases\Outside;
use Databases\Task;
use Pterodactyl\Facades\Hashids;

require __DIR__.'/desk.php';
$base = Hashids::encode($main->id);
$from = ['host' => 'db.example.com', 'port' => 3306, 'database' => 'x', 'username' => 'x', 'password' => 'geheim 123', 'tls' => 'off'];
$is('switched off at first', 403, $ask($admin, 'POST', '/fetch/check', $from));
$settings->setMany(['fetch_on' => true]);
$is('without the right', [403, 403, 404], [$ask($looker, 'POST', '/fetch/check', $from), $ask($asker, 'POST', '/fetch', $from + ['fresh' => false]), $ask($stranger, 'POST', '/fetch/check', $from)]);
// Many tries at once are slowed down; this test is allowed them.
$guard = function (string $host, int $port = 3306): string {
    try {
        return Outside::address($host, $port);
    } catch (Databases\Trouble $trouble) {
        return 'no';
    }
};
foreach (['localhost', 'localhost.', '127.0.0.1', '127.1', '0.0.0.0', '0', '10.1.2.3', '172.16.0.1', '172.31.255.255', '192.168.1.1', '169.254.169.254', '100.64.0.1', '100.100.100.200', '168.63.129.16', '192.0.0.192', '198.18.0.1', '224.0.0.1', '255.255.255.255', '::1', '[::1]', '::', '::ffff:127.0.0.1', '::ffff:8.8.8.8', '64:ff9b::7f00:1', 'fe80::1', 'fc00::1', 'fd00:ec2::254', '2002:7f00:1::', '2001:db8::1',
    '2130706433', '0x7f000001', '0x7f.1', '017700000001', '127.0.0.1.', '1.1.1.1.', "db.example.com\n", 'db.example.com/x', 'user@db.example.com', 'db.example.com;dbname=mysql', 'db.example.com:3306', '../x', 'a b.com', '',
    $host->host, (string) gethostbyname($host->host), 'metadata.google.internal', 'localtest.me', '127.0.0.1.nip.io', '169.254.169.254.nip.io', 'no-such-name-here.example.com'] as $bad) {
    $is('address '.json_encode($bad), 'no', $guard($bad));
}
$is('no encryption is promised for MySQL', 422, $ask($full, 'POST', '/fetch/check', ['tls' => 'strict'] + $from));
foreach ([22, 25, 80, 443, 6379, 9200, 0, 3305, 65535] as $port) {
    $is("port $port", 'no', $guard('1.1.1.1', $port));
}
$is('a public one', ['1.1.1.1', '2606:4700:4700::1111'], [$guard('1.1.1.1'), $guard('2606:4700:4700::1111', 5432)]);
foreach (['127.0.0.1', 'localhost', $host->host] as $bad) {
    $is("through the page: $bad", 422, $ask($full, 'POST', '/fetch/check', ['host' => $bad] + $from));
    $is("begun: $bad", 422, $ask($full, 'POST', '/fetch', ['host' => $bad, 'fresh' => false] + $from));
}
$is('nothing began', 0, Task::query()->where('kind', 'fetch')->count());

// DBPLUS_BAD: an address whose hosts behave badly. 3306 and 5432 send a letter each second, 3307 says nothing, 5433 talks nonsense.
[$pg] = $open('postgres') ?? exit("no host\n");
$bad = (string) getenv('DBPLUS_BAD');
if ($bad !== '') {
    foreach ([3306, 3307, 5432, 5433] as $port) {
        $base = $port < 5000 ? Hashids::encode($main->id) : "x-$pg->id";
        $began = microtime(true);
        $is("a bad host at $port", 422, $ask($full, 'POST', '/fetch/check', ['host' => $bad, 'port' => $port] + $from));
        $took = microtime(true) - $began;
        echo "$port: ", round($took, 1), " s, $content\n";
        $is("$port ends in time", true, $took < 25);
    }
    $base = Hashids::encode($main->id);
}

foreach (array_filter(explode(' ', (string) getenv('DBPLUS_AWAY'))) as $away) {
    [$kind, $address, $port, $name, $user, $password] = explode(':', $away);
    $there = ['host' => $address, 'port' => (int) $port, 'database' => $name, 'username' => $user, 'password' => $password, 'tls' => 'off'];
    $base = $kind === 'mysql' ? Hashids::encode($main->id) : "x-$pg->id";
    $title = Databases\Base::find($server, $base)->name;
    $is("$kind: a wrong password", 422, $ask($full, 'POST', '/fetch/check', ['password' => 'wrong'] + $there));
    $is("$kind: not repeated", false, str_contains($content, 'wrong"'));
    $is("$kind: another name", 422, $ask($full, 'POST', '/fetch/check', ['database' => 'nowhere'] + $there));
    echo "$content\n";
    $is("$kind: check", 200, $ask($full, 'POST', '/fetch/check', $there));
    echo "$content\n";
    $is("$kind: go", 200, $ask($full, 'POST', '/fetch', $there + ['fresh' => false]));
    $done = $over(120);
    $is("$kind: brought over", ['fetch', 'done', null], [$done['kind'], $done['status'], $done['trouble'] ?? null]);
    $is("$kind: rows", '3', (string) ($kind === 'mysql' ? $root->query("SELECT COUNT(*) FROM `$title`.away")->fetchColumn() : Databases\Engines\Postgres::as(Databases\Own::query()->findOrFail(substr($base, 2)))->value('SELECT count(*) FROM away')));
    $is("$kind: the password is not kept", [false, false], [str_contains(json_encode(Task::query()->findOrFail($done['id'])->about), '"from":"'), str_contains(json_encode(Pterodactyl\Models\ActivityLog::query()->latest('id')->limit(20)->get()), $password)]);
    $is("$kind: first emptied, by a wrong name", 422, $ask($full, 'POST', '/fetch', $there + ['fresh' => true, 'name' => 'x']));
    $is("$kind: first emptied", 200, $ask($full, 'POST', '/fetch', $there + ['fresh' => true, 'name' => $title]));
    $is("$kind: brought over again", 'done', $over(120)['status']);
    $is("$kind: with a copy from before", 200, $ask($full, 'GET', '/copies'));
    $is("$kind: one", 1, count($json('copies')));
}
