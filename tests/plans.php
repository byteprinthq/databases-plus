<?php

// With Plans: changing data, the SQL console, the size of an import.
// docker cp . <panel>:/tmp/wire-databases-plus && docker exec <panel> php /tmp/wire-databases-plus/tests/plans.php
declare(strict_types=1);

use Databases\Rules;

require __DIR__.'/stand.php';
$begin();
$all = ['see', 'change', 'sql', 'import', 'export', 'copy', 'empty', 'open'];
$on = fn (): array => array_values(array_filter($all, fn (string $part): bool => Rules::on($part, $server)));
$panel = array_values(array_filter($all, fn (string $part): bool => Rules::on($part)));
$mb = Rules::number('import_megabytes');

$is('without: the switches of the panel', $panel, $on());
$is('without: size of the panel', $mb, Rules::importMegabytes($server));
$plans();
$is('defaults change nothing', $panel, $on());
$limit([], false);
$is('closed: nothing', [], $on());
$is('closed: a task that runs goes on', $panel, array_values(array_filter($all, fn (string $part): bool => Rules::on($part))));
$limit(['change' => false]);
$is('no changes', array_values(array_intersect(['see', 'sql', 'export'], $panel)), $on());
$limit(['sql' => false]);
$is('no console', array_values(array_diff($panel, ['sql', 'open'])), $on());
$limit(['import_size' => 1]);
$is('smaller of the two', 1, Rules::importMegabytes($server));
$limit(['import_size' => 100_000]);
$is('the panel stays the bound', $mb, Rules::importMegabytes($server));
$end();
