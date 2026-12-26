<?php

declare(strict_types=1);

namespace Databases;

/** How to reach a database, in the words programs want: a command, an address, JDBC, a file of settings. Each also with the password hidden. */
final class Texts
{
    private const string HIDDEN = '••••••••';

    /** @return list<array{key: string, text: string, hidden: string}> */
    public static function of(Base $base, string $user, #[\SensitiveParameter] string $password): array
    {
        ['host' => $host, 'port' => $port, 'tls' => $tls] = $base->place();
        $name = $base->name;
        // An IPv6 address stands in brackets wherever a port follows.
        $at = (str_contains($host, ':') ? "[$host]" : $host).":$port";
        $url = rawurlencode(...);
        $shell = fn (string $text): string => preg_match('~^[A-Za-z0-9_./:@%+=-]+$~D', $text) === 1 ? $text : "'".str_replace("'", "'\\''", $text)."'";
        $env = fn (array $lines): string => implode("\n", array_map(fn (string $key, string|int $value): string => "$key=".(preg_match('~^[A-Za-z0-9_./:@%+=-]*$~D', (string) $value) === 1 ? $value : '"'.addcslashes((string) $value, '"\\$').'"'), array_keys($lines), $lines));
        $made = fn (string $secret, string $plain): array => match ($base->kind) {
            'mysql' => [
                'command' => 'mysql -h '.$shell($host)." -P $port -u ".$shell($user).' -p'.($plain === '' ? '' : $shell($plain)).' '.$shell($name),
                'url' => 'mysql://'.$url($user).":$secret@$at/".$url($name),
                'jdbc' => "jdbc:mysql://$at/".$url($name).'?user='.$url($user)."&password=$secret",
                'env' => $env(['DB_CONNECTION' => 'mysql', 'DB_HOST' => $host, 'DB_PORT' => $port, 'DB_DATABASE' => $name, 'DB_USERNAME' => $user, 'DB_PASSWORD' => $plain]),
            ],
            'postgres' => [
                'command' => "psql \"postgresql://{$url($user)}:$secret@$at/{$url($name)}".($tls ? '?sslmode=require' : '').'"',
                'url' => 'postgresql://'.$url($user).":$secret@$at/".$url($name).($tls ? '?sslmode=require' : ''),
                'jdbc' => "jdbc:postgresql://$at/".$url($name).'?user='.$url($user)."&password=$secret".($tls ? '&sslmode=require' : ''),
                'env' => $env(['DB_CONNECTION' => 'pgsql', 'DB_HOST' => $host, 'DB_PORT' => $port, 'DB_DATABASE' => $name, 'DB_USERNAME' => $user, 'DB_PASSWORD' => $plain]),
            ],
            'mongo' => [
                'command' => "mongosh \"mongodb://{$url($user)}:$secret@$at/{$url($name)}".($tls ? '?tls=true' : '').'"',
                'url' => 'mongodb://'.$url($user).":$secret@$at/".$url($name).($tls ? '?tls=true' : ''),
                'env' => $env(['MONGODB_URI' => 'mongodb://'.$url($user).":$secret@$at/".$url($name).($tls ? '?tls=true' : ''), 'MONGODB_DATABASE' => $name]),
            ],
            default => [
                'command' => 'redis-cli -u "'.($tls ? 'rediss' : 'redis').'://'.$url($user).":$secret@$at/0\"",
                'url' => ($tls ? 'rediss' : 'redis').'://'.$url($user).":$secret@$at/0",
                'env' => $env(['REDIS_HOST' => $host, 'REDIS_PORT' => $port, 'REDIS_USERNAME' => $user, 'REDIS_PASSWORD' => $plain, 'REDIS_PREFIX' => "$name:"]),
            ],
        };
        $open = $made($url($password), $password);
        $closed = array_map(fn (string $text): string => str_replace('XXPASSWORDXX', self::HIDDEN, $text), $made('XXPASSWORDXX', 'XXPASSWORDXX'));

        return array_map(fn (string $key): array => ['key' => $key, 'text' => $open[$key], 'hidden' => $closed[$key]], array_keys($open));
    }
}
