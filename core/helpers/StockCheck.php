<?php
/**
 * StockCheck — do the stock, build and rack records still agree?
 *
 * Read only. Every write path keeps these in step by itself, so each list here should be
 * empty; a line in one means a record was changed by hand or a write path has a fault.
 * It compares records with records: only a physical count can compare them with the shelf.
 *
 * Reads whole tables (a few thousand short rows) and compares in PHP, because the tables do
 * not share one collation and a joined comparison would fail on some of them.
 */

require_once __DIR__ . '/SchemaHelper.php';
require_once __DIR__ . '/../models/rack/RackPlacement.php';

class StockCheck
{
    const SHOWN = 50;

    /** @return array{agree:bool, checked:array, checks:array} */
    public static function run($pdo)
    {
        $found = array_fill_keys(array_keys(self::checks()), []);
        $same = function ($a, $b) {
            return strcasecmp(trim((string)$a), trim((string)$b)) === 0;
        };

        $servers = [];
        foreach (self::rows($pdo, 'server_configurations',
            ['id', 'config_uuid', 'server_name', 'serial_number', 'is_virtual', 'location_uuid', 'chassis_uuid']) as $row) {
            $servers[$row['config_uuid']] = $row;
        }
        $server = function ($uuid) use ($servers) {
            return isset($servers[$uuid]) ? "server {$servers[$uuid]['id']} ({$servers[$uuid]['server_name']})" : 'a deleted server';
        };

        $units = [];
        foreach (VALID_COMPONENT_TYPES as $type) {
            foreach (self::rows($pdo, $type . 'inventory',
                ['ID', 'UUID', 'AssetTag', 'SerialNumber', 'Status', 'ServerUUID', 'location_uuid', 'SourceType']) as $row) {
                $units[$type . 'inventory'][(int)$row['ID']] = $row + ['type' => $type];
            }
        }
        $unitName = function ($unit) {
            return "{$unit['type']} unit {$unit['ID']}" . (!empty($unit['AssetTag']) ? " ({$unit['AssetTag']})" : '');
        };

        $placed = [];
        foreach (self::rows($pdo, 'rack_servers', ['rack_uuid', 'config_uuid', 'u_height', 'enclosure_uuid']) as $row) {
            $placed[$row['config_uuid']] = $row;
        }
        $racks = [];
        foreach (self::rows($pdo, 'racks', ['rack_uuid', 'name', 'location_uuid', 'total_u']) as $row) {
            $racks[$row['rack_uuid']] = $row;
        }

        // Build rows against the units they name.
        $claimed = [];
        $parts = 0;
        foreach (self::rows($pdo, 'config_components',
            ['id', 'config_uuid', 'component_type', 'inventory_table', 'inventory_id', 'serial_number'], 'removed_at IS NULL') as $row) {
            $parts++;
            if ($row['inventory_id'] === null) {
                continue; // a virtual build reserves nothing
            }
            $unit = $units[$row['inventory_table']][(int)$row['inventory_id']] ?? null;
            $at = ['config_uuid' => $row['config_uuid'], 'build_row' => (int)$row['id']];
            if ($unit === null) {
                $found['missing_unit'][] = $at + ['text' => ucfirst($server($row['config_uuid']))
                    . " lists a {$row['component_type']} whose stock record {$row['inventory_id']} does not exist"];
                continue;
            }
            $key = $row['inventory_table'] . '#' . (int)$row['inventory_id'];
            if (isset($claimed[$key]) && $claimed[$key] !== $row['config_uuid']) {
                $found['two_servers'][] = $at + ['text' => ucfirst($unitName($unit)) . ' is listed in ' . $server($claimed[$key])
                    . ' and in ' . $server($row['config_uuid'])];
            }
            $claimed[$key] = $row['config_uuid'];
            if ((int)$unit['Status'] !== 2 || $unit['ServerUUID'] !== $row['config_uuid']) {
                $found['unit_elsewhere'][] = $at + ['text' => ucfirst($unitName($unit)) . ' is listed in ' . $server($row['config_uuid'])
                    . ', but its own record says ' . ((int)$unit['Status'] !== 2 ? 'it is not in use' : 'it is in ' . $server($unit['ServerUUID']))];
            }
            if (trim((string)$row['serial_number']) !== '' && !$same($row['serial_number'], $unit['SerialNumber'])
                && $row['inventory_table'] !== 'serverplatforminventory') {
                $found['serial_copy'][] = $at + ['text' => ucfirst($unitName($unit)) . ' in ' . $server($row['config_uuid'])
                    . ' has another serial in stock than in the build'];
            }
            if ($row['inventory_table'] === 'serverplatforminventory' && $row['component_type'] === 'chassis'
                && trim((string)$unit['SerialNumber']) !== '' && trim((string)($servers[$row['config_uuid']]['serial_number'] ?? '')) !== ''
                && !$same($unit['SerialNumber'], $servers[$row['config_uuid']]['serial_number'])) {
                $found['platform_serial'][] = $at + ['text' => ucfirst($server($row['config_uuid'])) . ' has serial '
                    . $servers[$row['config_uuid']]['serial_number'] . ', but its ' . $unitName($unit) . ' has ' . $unit['SerialNumber']];
            }
        }

        // Units against builds, racks and sites.
        $racked = [];
        foreach (self::rows($pdo, 'rack_network_devices', ['inventory_id']) as $row) {
            $racked[(int)$row['inventory_id']] = true;
        }
        $total = 0;
        foreach ($units as $table => $list) {
            foreach ($list as $id => $unit) {
                $total++;
                $at = $unit['ServerUUID'] ? ['config_uuid' => $unit['ServerUUID']] : [];
                $onboard = ($unit['SourceType'] ?? null) === 'onboard';
                $inUse = (int)$unit['Status'] === 2;
                if ($inUse && !isset($claimed["$table#$id"]) && !($unit['type'] === 'networkdevice' && isset($racked[$id]))) {
                    $found['in_use_nowhere'][] = $at + ['text' => ucfirst($unitName($unit)) . ' is in use, but no server or rack lists it'];
                }
                if (!$inUse && !empty($unit['ServerUUID'])) {
                    $found['free_but_bound'][] = $at + ['text' => ucfirst($unitName($unit)) . ' is not in use, but its record names ' . $server($unit['ServerUUID'])];
                }
                if ($onboard && (int)$unit['Status'] === 1) {
                    $found['loose_port'][] = ['text' => ucfirst($unitName($unit)) . ' is a built-in port with no board'];
                }
                $home = $servers[$unit['ServerUUID']]['location_uuid'] ?? null;
                if ($inUse && $home && !$onboard && $unit['location_uuid'] !== $home) {
                    $found['site'][] = $at + ['text' => ucfirst($unitName($unit)) . ' is at another site than ' . $server($unit['ServerUUID'])];
                }
            }
        }

        // Servers against racks.
        foreach ($placed as $uuid => $place) {
            if (!isset($servers[$uuid])) {
                continue;
            }
            $rack = $racks[$place['rack_uuid']] ?? null;
            $at = ['config_uuid' => $uuid];
            if ($rack !== null && !empty($rack['location_uuid']) && $rack['location_uuid'] !== $servers[$uuid]['location_uuid']) {
                $found['site'][] = $at + ['text' => ucfirst($server($uuid)) . " is at another site than its rack {$rack['name']}"];
            }
            if (empty($place['enclosure_uuid']) && !empty($servers[$uuid]['chassis_uuid'])) {
                $height = RackPlacement::chassisUHeight($servers[$uuid]['chassis_uuid']);
                if ($height !== null && $height !== max(1, (int)$place['u_height'])) {
                    $found['height'][] = $at + ['text' => ucfirst($server($uuid)) . " takes {$place['u_height']}U in the rack, but its chassis is {$height}U"];
                }
            }
        }
        foreach ($racks as $uuid => $rack) {
            $items = RackPlacement::occupancy($pdo, $uuid);
            usort($items, function ($a, $b) { return $a['start_u'] <=> $b['start_u']; });
            $top = null;
            foreach ($items as $item) {
                if ($top !== null && $item['start_u'] <= $top['end_u']) {
                    $found['overlap'][] = ['text' => "{$item['label']} and {$top['label']} share U{$item['start_u']} in rack {$rack['name']}"];
                }
                if ($item['end_u'] > (int)$rack['total_u']) {
                    $found['overlap'][] = ['text' => "{$item['label']} is above the top of rack {$rack['name']}"];
                }
                if ($top === null || $item['end_u'] > $top['end_u']) {
                    $top = $item;
                }
            }
        }

        $checks = [];
        foreach (self::checks() as $key => $about) {
            $checks[] = ['key' => $key, 'title' => $about[0], 'what_to_do' => $about[1],
                         'count' => count($found[$key]), 'items' => array_slice($found[$key], 0, self::SHOWN)];
        }
        return [
            'agree'   => !array_filter($found),
            'checked' => ['units' => $total, 'servers' => count($servers), 'installed_parts' => $parts, 'racks' => count($racks)],
            'checks'  => $checks,
        ];
    }

    private static function checks()
    {
        return [
            'missing_unit'    => ['A server lists a part that has no stock record', 'Look in the server, then remove the part from the build.'],
            'unit_elsewhere'  => ['A listed part says it is somewhere else', 'Find the part by its asset tag and correct the record that is wrong.'],
            'two_servers'     => ['One part is listed in two servers', 'Find the part and remove it from the other server.'],
            'in_use_nowhere'  => ['A unit is in use, but nothing lists it', 'Find the unit. If it is on the shelf, set it to Available.'],
            'free_but_bound'  => ['A unit is not in use, but names a server', 'Look in that server.'],
            'platform_serial' => ["A server's serial differs from its platform unit's", 'Read the serial on the box and correct the wrong record.'],
            'serial_copy'     => ["A build shows another serial than the part's own record", 'Read the serial on the part and save it on the unit.'],
            'height'          => ['A server takes a different height in the rack than its chassis', 'Check the space above it, then move it to its position again in Rack View.'],
            'overlap'         => ['Two things share a rack position', 'Look at the rack and move one of them.'],
            'site'            => ['A record names a different site than its server or rack', 'Move the server to its position again to refresh the address.'],
            'loose_port'      => ['A built-in port has no board', 'Nothing to do by hand. These are not counted as stock.'],
        ];
    }

    /** The columns that exist, the others as null; nothing when the table is not there yet. */
    private static function rows($pdo, $table, array $columns, $where = '1 = 1')
    {
        if (!SchemaHelper::hasTable($pdo, $table)) {
            return [];
        }
        $select = array_map(function ($column) use ($pdo, $table) {
            return SchemaHelper::hasColumn($pdo, $table, $column) ? "`$column`" : "NULL AS `$column`";
        }, $columns);
        return $pdo->query('SELECT ' . implode(', ', $select) . " FROM `$table` WHERE $where")->fetchAll(PDO::FETCH_ASSOC);
    }
}
