<?php
/**
 * ServerPlatformCatalog — server compute platforms, their versions, and what is in stock.
 *
 * A "platform" is a shipped server product (HPE ProLiant DL360 Gen9, Dell PowerEdge
 * R740). It is a PHYSICAL BOX WE STOCK, not a grouping over the motherboard catalog:
 * `serverplatforminventory` holds one row per box, exactly like every other component
 * type. The system board and the chassis live INSIDE that box — they are described in
 * the platform spec file and are NOT the loose `motherboard` / `chassis` spares of the
 * same model, which stay separately stocked for custom builds.
 *
 * A platform ships in VERSIONS: the same product built around a different chassis, and
 * therefore a different drive-bay layout (8 x 2.5" SFF vs 4 x 3.5" LFF). The version is
 * the stocked SKU — `serverplatforminventory.UUID` is a version UUID, never a platform
 * UUID. Stock is counted per version, and it is a version the user installs.
 *
 * A version is `selectable` only when everything it installs is on the shelf: the box
 * itself, and any included card that is SEPARATELY STOCKED. An included part flagged
 * `"embedded": true` is not separately stocked — it is mounted in the box and ships with
 * it, exactly like the system board and the chassis — so it is never stock-checked and
 * never makes a version unselectable (see isEmbedded()). A version that is not selectable
 * is still RETURNED, carrying `unavailable_reason` — a version that vanished would read
 * as "this platform has fewer versions", which is a different and wrong statement.
 *
 * Source of truth: ims-data/serverplatform/server-platform-level-3.json
 * (brand-group = platform, models[] entry = version; see ims-data/CLAUDE.md).
 */

require_once __DIR__ . '/../components/ComponentSpecPaths.php';
require_once __DIR__ . '/../components/ComponentDataService.php';
require_once __DIR__ . '/../../helpers/SchemaHelper.php';

class ServerPlatformCatalog
{
    private $pdo;

    /** Request-level caches — the spec file is read once per request at most. */
    private static $platforms = null;
    private static $unitCounts = [];

    public function __construct($pdo = null)
    {
        $this->pdo = $pdo;
    }

    /**
     * The box to install in this server, locked. Call inside the transaction, with the
     * server's row already locked.
     *
     * The named box, else the one with the server's own serial, else the only one that
     * fits. Several that fit are a question for the person at the shelf, not for the
     * lowest ID. A box and its server are one machine: same site, same serial.
     *
     * @param array    $server      the server_configurations row
     * @param int|null $inventoryId the box the caller named
     * @return array ['unit' => row] or ['error' => string, 'data' => array]
     */
    public function claimUnit(array $server, $versionUuid, $inventoryId = null)
    {
        $no = function ($message, array $data = []) use ($versionUuid) {
            return ['error' => $message, 'data' => $data + ['version_uuid' => $versionUuid]];
        };
        $stmt = $this->pdo->prepare(
            'SELECT * FROM serverplatforminventory WHERE UUID = ? AND Status = 1 ORDER BY ID FOR UPDATE'
        );
        $stmt->execute([$versionUuid]);
        $units = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (!$units) {
            return $no('No available unit of this platform version remains in stock');
        }

        $serverSerial = trim((string)($server['serial_number'] ?? ''));
        $sameSerial = function ($unit) use ($serverSerial) {
            return $serverSerial !== '' && strcasecmp(trim((string)$unit['SerialNumber']), $serverSerial) === 0;
        };
        $label = function ($unit) {
            return trim(($unit['AssetTag'] ?? '') . ($unit['SerialNumber'] ? ' (SN ' . $unit['SerialNumber'] . ')' : '')) ?: "#{$unit['ID']}";
        };

        if ($inventoryId !== null) {
            $units = array_values(array_filter($units, function ($unit) use ($inventoryId) {
                return (int)$unit['ID'] === (int)$inventoryId;
            }));
            if (!$units) {
                return $no('The chosen platform unit is not available any more. Choose another one.');
            }
        } elseif ($own = array_values(array_filter($units, $sameSerial))) {
            $units = $own;
        }

        if (SchemaHelper::hasColumn($this->pdo, 'serverplatforminventory', 'location_uuid')
            && SchemaHelper::hasColumn($this->pdo, 'server_configurations', 'location_uuid')) {
            $site = trim((string)($server['location_uuid'] ?? ''));
            if ($site === '') {
                return $no('This server has no site recorded, so there is no way to tell which unit is where the server is. '
                    . "Set the server's location first.");
            }
            $here = array_values(array_filter($units, function ($unit) use ($site) {
                return trim((string)$unit['location_uuid']) === $site;
            }));
            if (!$here) {
                $sites = array_unique(array_map(function ($unit) {
                    return trim((string)$unit['Location']) ?: 'an unrecorded site';
                }, $units));
                return $no((count($units) === 1 ? 'Platform unit ' . $label($units[0]) . ' is' : 'The available units of this version are')
                    . ' at ' . implode(', ', $sites) . ', not where this server is. Raise a Hardware Handover to move it here first.');
            }
            $units = $here;
        }

        if ($serverSerial !== '') {
            $fits = array_values(array_filter($units, function ($unit) use ($sameSerial) {
                return trim((string)$unit['SerialNumber']) === '' || $sameSerial($unit);
            }));
            if (!$fits) {
                return $no("This server's serial number is $serverSerial, but the platform unit on record is "
                    . implode(', ', array_map($label, array_slice($units, 0, 5)))
                    . '. Correct whichever serial is wrong, then install.');
            }
            $units = $fits;
        }

        if (count($units) > 1) {
            return $no(count($units) . ' units of this version are at this site. Choose the one that is in this server.', [
                'error_type' => 'choose_unit',
                'units' => array_map(function ($unit) {
                    return [
                        'inventory_id' => (int)$unit['ID'],
                        'asset_tag' => $unit['AssetTag'] ?? null,
                        'serial_number' => $unit['SerialNumber'],
                        'store_location' => $unit['StoreLocation'] ?? null,
                    ];
                }, $units),
            ]);
        }

        if ($serverSerial !== '' && trim((string)$units[0]['SerialNumber']) === '') {
            $stmt = $this->pdo->prepare('SELECT * FROM serverplatforminventory WHERE SerialNumber = ? LIMIT 1');
            $stmt->execute([$serverSerial]);
            if ($holder = $stmt->fetch(PDO::FETCH_ASSOC)) {
                return $no("Serial number $serverSerial of this server is recorded on platform unit " . $label($holder)
                    . ', which is not free to install here. Correct the records first.');
            }
        }
        return ['unit' => $units[0]];
    }

    /**
     * Every platform with its versions, each annotated with stock and selectability.
     *
     * $ignoreStock is for a Compatibility Bench build, which holds MODELS and reserves no
     * box: every version the catalog fully describes is selectable, whatever is on the
     * shelf. Stock is still reported, as information.
     *
     * @return array
     */
    public function listPlatforms($ignoreStock = false)
    {
        $platforms = $this->loadPlatforms();
        $platformUnits = $this->availableUnits('serverplatform');
        $nicUnits = $this->availableUnits('nic');
        $hbaUnits = $this->availableUnits('hbacard');

        $out = [];
        foreach ($platforms as $platform) {
            $versions = [];
            foreach ($platform['models'] ?? [] as $version) {
                $versions[] = $this->describeVersion($version, $platformUnits, $nicUnits, $hbaUnits, $ignoreStock);
            }

            $out[] = [
                'platform_uuid'   => $platform['platform_uuid'] ?? null,
                'brand'           => $platform['brand'] ?? null,
                'family'          => $platform['series'] ?? null,
                'platform'        => $platform['family'] ?? null,
                'generation'      => $platform['generation'] ?? null,
                'form_factor'     => $platform['form_factor'] ?? null,
                'versions'        => $versions,
                'version_count'   => count($versions),
                'available_units' => array_sum(array_column($versions, 'available_units')),
            ];
        }

        return $out;
    }

    /**
     * One version by its UUID, with the platform it belongs to.
     *
     * @return array|null ['platform' => raw platform group, 'version' => raw version]
     */
    public function getVersion($versionUuid)
    {
        if (empty($versionUuid)) {
            return null;
        }

        foreach ($this->loadPlatforms() as $platform) {
            foreach ($platform['models'] ?? [] as $version) {
                if (($version['uuid'] ?? null) === $versionUuid) {
                    return ['platform' => $platform, 'version' => $version];
                }
            }
        }

        return null;
    }

    /**
     * The same shape listPlatforms() reports, for a single version.
     *
     * The install handler needs `selectable` and `unavailable_reason` computed the same
     * way the picker computed them — a second, subtly different rule here is how a
     * greyed-out version becomes installable through a hand-crafted request.
     *
     * @return array|null
     */
    public function describeVersionByUuid($versionUuid, $ignoreStock = false)
    {
        $found = $this->getVersion($versionUuid);
        if ($found === null) {
            return null;
        }

        return $this->describeVersion(
            $found['version'],
            $this->availableUnits('serverplatform'),
            $this->availableUnits('nic'),
            $this->availableUnits('hbacard'),
            $ignoreStock
        );
    }

    /** "HPE ProLiant DL360 Gen9 - 8SFF", the label stamped on a configuration. */
    public function displayName(array $platform, array $version)
    {
        $parts = array_filter([
            $platform['brand'] ?? null,
            $platform['family'] ?? null,
        ]);
        $name = implode(' ', $parts);

        $versionName = $version['version_name'] ?? null;
        return $versionName ? trim($name . ' - ' . $versionName) : $name;
    }

    /** The board spec a version carries, as the compatibility engine will see it. */
    public function boardSpec(array $version)
    {
        return $version['system_board'] ?? null;
    }

    /**
     * Does this included part come mounted in the box?
     *
     * `"embedded": true` in the platform spec is the whole rule, and it is asked in
     * exactly two places: here, where it decides whether a version is stock-checked
     * against the part, and in handleSetPlatform(), where it decides whether the part
     * is drawn from inventory or mirrored in against the platform unit. An included
     * part WITHOUT the flag is a separately stocked card that happens to ship with the
     * product -- it is bought, stocked and consumed like any other unit.
     *
     * @param array|null $includedSpec `included_nic` / `included_storage_controller`
     * @return bool
     */
    public static function isEmbedded($includedSpec)
    {
        return is_array($includedSpec) && !empty($includedSpec['embedded']);
    }

    // ---------------------------------------------------------------- internals

    /**
     * One `included_*` entry flattened for the API.
     *
     * `available_units` is the stock of that model and is meaningless for an embedded
     * part -- it is inside a box, never on a shelf of its own -- so it is reported as
     * null there rather than as a 0 that reads like "none left".
     *
     * @return array|null null when the version includes no such part
     */
    private function describeIncludedPart($includedSpec, array $unitCounts, $defaultType)
    {
        if (!is_array($includedSpec) || empty($includedSpec['uuid'])) {
            return null;
        }

        $embedded = self::isEmbedded($includedSpec);

        return [
            'uuid'            => $includedSpec['uuid'],
            'model'           => $includedSpec['model'] ?? null,
            'component_type'  => $includedSpec['component_type'] ?? $defaultType,
            'position'        => $includedSpec['position'] ?? null,
            'embedded'        => $embedded,
            'available_units' => $embedded ? null : (int)($unitCounts[$includedSpec['uuid']] ?? 0),
        ];
    }

    /**
     * Flatten one version for the API: what it is, what it installs, whether it can be.
     */
    private function describeVersion(array $version, array $platformUnits, array $nicUnits, array $hbaUnits = [], $ignoreStock = false)
    {
        $versionUuid = $version['uuid'] ?? null;
        $board = $version['system_board'] ?? [];
        $chassis = $version['chassis'] ?? [];
        $includedNic = $version['included_nic'] ?? null;
        $includedController = $version['included_storage_controller'] ?? null;

        $availableUnits = $versionUuid ? (int)($platformUnits[$versionUuid] ?? 0) : 0;

        $nic = $this->describeIncludedPart($includedNic, $nicUnits, 'nic');

        // An embedded storage controller (a Dell front PERC, say) is not an optional
        // card and is not a separately stocked one either: it is mounted in the box and
        // comes with it, like the system board and the chassis. describeIncludedPart()
        // reports that as `embedded`, and the selectability rule below leaves it alone.
        $controller = $this->describeIncludedPart($includedController, $hbaUnits, 'hbacard');

        // Everything the box brings SEPARATELY must be on the shelf, or the install
        // would half succeed and leave a build that matches no catalogued product. An
        // embedded part brings itself: there is no stock to be out of, and asking would
        // grey out a version over a unit nobody can ever add to inventory.
        $selectable = true;
        $reason = null;
        if ($versionUuid === null) {
            $selectable = false;
            $reason = 'This version has no UUID in the catalog';
        } elseif ($ignoreStock) {
            // A bench build installs the catalog entry, not a box, so stock is not
            // asked about -- but the entry must still carry what gets installed.
            if (empty($board['uuid']) || empty($chassis['uuid'])) {
                $selectable = false;
                $reason = 'This version is missing its system board or chassis specification';
            }
        } elseif ($availableUnits < 1) {
            $selectable = false;
            $reason = 'Out of stock';
        } elseif ($nic !== null && !$nic['embedded'] && $nic['available_units'] < 1) {
            $selectable = false;
            $reason = 'Included network card is out of stock';
        } elseif ($controller !== null && !$controller['embedded'] && $controller['available_units'] < 1) {
            $selectable = false;
            $reason = 'Included storage controller is out of stock';
        }

        return [
            'version_uuid'       => $versionUuid,
            'version_name'       => $version['version_name'] ?? null,
            'model'              => $version['model'] ?? null,
            'part_number'        => $version['part_number'] ?? null,
            'bay_summary'        => $version['bay_summary'] ?? $this->baySummary($chassis),
            'available_units'    => $availableUnits,
            'selectable'         => $selectable,
            'unavailable_reason' => $reason,
            'board' => [
                'uuid'         => $board['uuid'] ?? null,
                'model'        => $board['model'] ?? null,
                'socket_type'  => $board['socket']['type'] ?? null,
                'socket_count' => $board['socket']['count'] ?? null,
                'memory_type'  => $board['memory']['type'] ?? null,
                'memory_slots' => $board['memory']['slots'] ?? null,
                'chipset'      => $board['chipset'] ?? null,
                'onboard_nics' => count($board['networking']['onboard_nics'] ?? []),
            ],
            'chassis' => [
                'uuid'        => $chassis['uuid'] ?? null,
                'model'       => $chassis['model'] ?? null,
                'form_factor' => $chassis['form_factor'] ?? null,
                'total_bays'  => $chassis['drive_bays']['total_bays'] ?? null,
            ],
            'included_nic' => $nic,
            'included_storage_controller' => $controller,
        ];
    }

    /** '8 x 2.5"' — the fallback when a version carries no precomputed bay_summary. */
    private function baySummary(array $chassis)
    {
        $labels = ['2.5_inch' => '2.5"', '3.5_inch' => '3.5"'];
        $parts = [];

        foreach ($chassis['drive_bays']['bay_configuration'] ?? [] as $bay) {
            $count = $bay['count'] ?? null;
            if (!$count) {
                continue;
            }
            $type = $bay['bay_type'] ?? '';
            $parts[] = $count . ' x ' . ($labels[$type] ?? $type);
        }

        return implode(' + ', $parts);
    }

    /**
     * uuid => available unit count, one grouped query per type, cached per request.
     *
     * The table name is interpolated, so $componentType must come from this class's own
     * fixed call sites — never from the spec file or a request parameter.
     *
     * A type whose inventory table has not been created yet reports zeros rather than
     * throwing: code deploys ~20s after a save while seeders are applied by hand, so
     * serverplatforminventory is legitimately absent for a while.
     */
    private function availableUnits($componentType)
    {
        if (isset(self::$unitCounts[$componentType])) {
            return self::$unitCounts[$componentType];
        }

        $counts = [];
        if ($this->pdo !== null) {
            try {
                $stmt = $this->pdo->query(
                    "SELECT UUID, COUNT(*) AS unit_count
                       FROM {$componentType}inventory
                      WHERE Status = 1
                   GROUP BY UUID"
                );
                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    $counts[$row['UUID']] = (int)$row['unit_count'];
                }
            } catch (\Throwable $e) {
                error_log("ServerPlatformCatalog: stock lookup failed for {$componentType}: " . $e->getMessage());
            }
        }

        self::$unitCounts[$componentType] = $counts;
        return $counts;
    }

    /**
     * The raw platform catalog.
     *
     * Read through ComponentDataService so it shares the request cache and the spec
     * cache with every other component type — the platform file is a normal spec file
     * now, registered in ComponentSpecPaths::PATHS.
     */
    private function loadPlatforms()
    {
        if (self::$platforms !== null) {
            return self::$platforms;
        }

        try {
            $data = ComponentDataService::getInstance()->loadJsonData('serverplatform');
            self::$platforms = is_array($data) ? $data : [];
        } catch (\Throwable $e) {
            error_log('ServerPlatformCatalog: failed to load platform catalog: ' . $e->getMessage());
            self::$platforms = [];
        }

        return self::$platforms;
    }
}
