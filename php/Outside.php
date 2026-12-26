<?php

declare(strict_types=1);

namespace Databases;

use Illuminate\Support\Facades\DB;

/**
 * Which addresses the panel connects to when a customer types them. Only public ones: nothing of the panel's own network, of the machine
 * itself or of a cloud's inner services. The name is looked up once, and the connection goes to the address that was checked.
 */
final class Outside
{
    /** @return string the address to connect to */
    public static function address(string $host, int $port): string
    {
        if (! self::port($port)) {
            throw Trouble::say('fetch_port', ['ports' => (string) Rules::get('fetch_ports')]);
        }
        $host = trim($host, '[]');
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            $all = [$host];
        } else {
            // Only a full name out of letters: not "localhost", not 2130706433, not 0x7f.1.
            if (preg_match('/^(?=.{4,253}$)(?:[a-z0-9_](?:[a-z0-9_-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]\.?$/iD', $host) !== 1) {
                throw Trouble::say('fetch_name');
            }
            $all = self::look($host);
        }
        if ($all === []) {
            throw Trouble::say('wire_unknown_name');
        }
        $ours = self::ours();
        foreach ($all as $one) {
            // One bad address among good ones is a trick, not a mistake.
            if (! self::open($one) || in_array(inet_pton($one), $ours, true)) {
                throw Trouble::say('fetch_inside');
            }
        }

        // The older kind first: many machines have no way out over the newer one.
        return array_find($all, fn (string $one): bool => ! str_contains($one, ':')) ?? $all[0];
    }

    public static function port(int $port): bool
    {
        foreach (explode(',', (string) Rules::get('fetch_ports')) as $part) {
            [$from, $to] = array_map(intval(...), explode('-', trim($part), 2)) + [0, 0];
            if ($port > 0 && $port >= $from && $port <= max($from, $to)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    private static function look(string $host): array
    {
        $all = gethostbynamel($host) ?: [];
        foreach (@dns_get_record(rtrim($host, '.'), DNS_AAAA) ?: [] as $row) {
            $all[] = (string) ($row['ipv6'] ?? '');
        }

        return array_values(array_unique(array_filter($all)));
    }

    public static function open(string $ip): bool
    {
        $bytes = @inet_pton($ip);
        if ($bytes === false) {
            return false;
        }
        if (strlen($bytes) === 16) {
            // Only what is handed out to the public (2000::/3), and of that nothing that leads back into the older kind or is for examples.
            return (ord($bytes[0]) & 0xE0) === 0x20 && ! self::in($bytes, ['2001::/23', '2001:db8::/32', '2002::/16', '3fff::/20', '2620:4f:8000::/48']);
        }

        return ! self::in($bytes, ['0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12', '192.0.0.0/24', '192.0.2.0/24', '192.31.196.0/24', '192.52.193.0/24', '192.88.99.0/24', '192.168.0.0/16', '192.175.48.0/24', '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/3', '168.63.129.16/32']);
    }

    /** @param list<string> $nets */
    private static function in(string $bytes, array $nets): bool
    {
        foreach ($nets as $net) {
            [$start, $bits] = explode('/', $net);
            $start = (string) inet_pton($start);
            $whole = intdiv((int) $bits, 8);
            $mask = 0xFF << (8 - (int) $bits % 8) & 0xFF;
            if (strlen($start) === strlen($bytes) && strncmp($start, $bytes, $whole) === 0 && ($mask === 0 || (ord($start[$whole] ?? "\0") & $mask) === (ord($bytes[$whole] ?? "\0") & $mask))) {
                return true;
            }
        }

        return false;
    }

    /** The panel, its nodes and its hosts of databases, by their public addresses: from the inside they may answer where they do not outside. @return list<string> */
    private static function ours(): array
    {
        $names = [parse_url((string) config('app.url'), PHP_URL_HOST) ?: '', ...DB::table('nodes')->pluck('fqdn')->all(), ...DB::table('database_hosts')->pluck('host')->all(), ...DB::table('dbplus_hosts')->pluck('host')->all()];
        foreach (net_get_interfaces() ?: [] as $one) {
            array_push($names, ...array_column($one['unicast'] ?? [], 'address'));
        }
        $all = [];
        foreach (array_unique(array_filter($names)) as $name) {
            foreach (filter_var($name, FILTER_VALIDATE_IP) !== false ? [$name] : self::look((string) $name) as $ip) {
                $all[] = (string) @inet_pton($ip);
            }
        }

        return array_values(array_filter($all));
    }
}
