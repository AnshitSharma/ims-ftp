<?php
/**
 * Rack module handler — physical racks and server placement (Rack View).
 * File: api/handlers/rack/rack_api.php
 *
 * Included by api/api.php after JWT auth + ACL gate. The concrete operation
 * is passed via $GLOBALS['operation'] (e.g. 'assign-server' for rack-assign-server).
 *
 * Data model (see seeders 2026_06_17_001 and 2026_09_03_003):
 *   racks           — one physical rack (name, location, total_u, numbering)
 *   rack_enclosures — a blade/modular chassis occupying a U range in a rack
 *   rack_servers    — placement of a server_configuration, either DIRECTLY at a
 *                     U-position or SLOTTED into a bay of an enclosure
 *
 * A directly-placed server's u_height is derived from its chassis u_size at
 * assignment time and stored as a snapshot. A sled's is mirrored from its
 * enclosure. U-range overlaps are enforced in PHP, over direct servers plus
 * enclosures — RackPlacement::occupancy() is the one definition.
 */

require_once __DIR__ . '/../../../core/config/app.php';
require_once __DIR__ . '/../../../core/helpers/BaseFunctions.php';
require_once __DIR__ . '/../../../core/models/chassis/ChassisManager.php';
require_once __DIR__ . '/../../../core/models/rack/RackPlacement.php';
require_once __DIR__ . '/../../../core/models/rack/RackEnclosure.php';
require_once __DIR__ . '/../../../core/models/rack/ServerRelocation.php';
require_once __DIR__ . '/../../../core/models/location/LocationResolver.php';
require_once __DIR__ . '/../../../core/helpers/SchemaHelper.php';

// Network devices (seeder 2026_09_29_001). A new file reaches production AFTER the
// file that references it, so this is never a hard require: until it arrives the
// device endpoints answer 503 and everything else here behaves as before.
$rackDeviceModel = __DIR__ . '/../../../core/models/rack/RackNetworkDevice.php';
if (is_readable($rackDeviceModel)) {
    require_once $rackDeviceModel;
}

header('Content-Type: application/json');

global $pdo, $user, $operation;

if (!$pdo) {
    send_json_response(0, 1, 500, "Database connection not available");
}

$action = $operation ?? '';

switch ($action) {
    case 'list':
        handleRackList($pdo, $user);
        break;
    case 'get':
        handleRackGet($pdo, $user);
        break;
    case 'create':
        handleRackCreate($pdo, $user);
        break;
    case 'update':
        handleRackUpdate($pdo, $user);
        break;
    case 'delete':
        handleRackDelete($pdo, $user);
        break;
    case 'assign-server':
        handleRackAssignServer($pdo, $user);
        break;
    case 'unassign-server':
        handleRackUnassignServer($pdo, $user);
        break;
    case 'unassigned-servers':
        handleRackUnassignedServers($pdo, $user);
        break;
    case 'placeable-servers':
        handleRackPlaceableServers($pdo, $user);
        break;
    case 'placement':
        handleRackPlacement($pdo, $user);
        break;
    case 'enclosure-models':
        handleRackEnclosureModels($pdo, $user);
        break;
    case 'enclosure-add':
        handleRackEnclosureAdd($pdo, $user);
        break;
    case 'enclosure-update':
        handleRackEnclosureUpdate($pdo, $user);
        break;
    case 'enclosure-remove':
        handleRackEnclosureRemove($pdo, $user);
        break;
    case 'device-assign':
        handleRackDeviceAssign($pdo, $user);
        break;
    case 'device-unassign':
        handleRackDeviceUnassign($pdo, $user);
        break;
    case 'placeable-devices':
        handleRackPlaceableDevices($pdo, $user);
        break;
    default:
        send_json_response(0, 1, 400, "Invalid rack operation: $action");
}

/* ============================================================
 * Helpers
 * ============================================================ */

/**
 * Human-readable label for a server configuration_status.
 */
function rackConfigStatusText($status) {
    $map = [0 => 'Draft', 1 => 'Validated', 2 => 'Building', 3 => 'Finalized'];
    return $map[(int)$status] ?? 'Unknown';
}

/**
 * Fetch a rack row by its uuid, or null.
 */
function rackFetchByUuid($pdo, $rackUuid) {
    // Inside a transaction this also holds the rack, so nothing is placed in it meanwhile.
    $stmt = $pdo->prepare("SELECT * FROM racks WHERE rack_uuid = ? LIMIT 1" . RackPlacement::lockClause($pdo));
    $stmt->execute([$rackUuid]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/**
 * Derive the U-height a server occupies from its chassis spec.
 * Falls back to 1U when no chassis is set or the spec can't be resolved.
 * Blades / fractional U round up to a minimum of 1U.
 *
 * Lives in RackPlacement so ServerBuilder can re-derive the same height when a
 * chassis is added to an already-racked server.
 */
function rackDeriveUHeight($chassisUuid) {
    return RackPlacement::deriveUHeight($chassisUuid);
}

/**
 * Resolve a chassis display name for a server (best effort, for labels).
 */
function rackChassisName($chassisUuid) {
    return RackPlacement::chassisName($chassisUuid);
}

/**
 * A chassis form factor ("1U", "Half-width Node"), or null. Lets the placement
 * dialog tell a sled apart from a rack server before the user picks anywhere.
 */
function rackChassisFormFactor($chassisUuid) {
    if (empty($chassisUuid)) {
        return null;
    }
    try {
        $manager = new ChassisManager();
        $specs = $manager->loadChassisSpecsByUUID($chassisUuid);
        if (!empty($specs['found']) && isset($specs['specifications']['form_factor'])) {
            return $specs['specifications']['form_factor'];
        }
    } catch (Throwable $e) {
        // best effort only -- a label must never fail a request
    }
    return null;
}

/**
 * A rack's location_uuid, or null while seeder 2026_08_26_003 has not been run.
 *
 * Wrapped rather than read inline because a rack row is `SELECT *` and the
 * column is simply absent pre-migration -- touching $rack['location_uuid']
 * directly would emit a notice on every rack, on every request.
 */
function rackLocationUuid($pdo, array $rack) {
    if (!SchemaHelper::hasColumn($pdo, 'racks', 'location_uuid')) {
        return null;
    }
    return !empty($rack['location_uuid']) ? $rack['location_uuid'] : null;
}

/* ============================================================
 * Handlers
 * ============================================================ */

/**
 * List all racks with occupancy summary.
 */
function handleRackList($pdo, $user) {
    try {
        $racks = $pdo->query("SELECT * FROM racks ORDER BY name ASC")->fetchAll(PDO::FETCH_ASSOC);

        // Server count per rack in a single grouped query. Sleds are counted --
        // four FC630s in an FX2s really are four servers in this rack.
        $occ = [];
        $occStmt = $pdo->query("
            SELECT rack_uuid, COUNT(*) AS server_count
            FROM rack_servers GROUP BY rack_uuid
        ");
        foreach ($occStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $occ[$row['rack_uuid']] = $row;
        }

        // Network devices per rack, in one grouped query. Absent until the seeder.
        $deviceCounts = [];
        if (SchemaHelper::hasTable($pdo, 'rack_network_devices')) {
            foreach ($pdo->query("SELECT rack_uuid, COUNT(*) AS c FROM rack_network_devices GROUP BY rack_uuid")
                         ->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $deviceCounts[$row['rack_uuid']] = (int)$row['c'];
            }
        }

        // USED U IS NOT SUM(u_height). A sled mirrors its enclosure's U range,
        // so summing would report an FX2s holding four blades as 8U of a 48U
        // rack. RackPlacement::usedU counts DISTINCT occupied U instead, over
        // direct servers plus enclosures.
        // free_u is likewise not enough on its own to choose a destination: 12U
        // free in six 2U gaps takes no 4U server. The picker needs the openings.
        $usedByRack = [];
        $gapsByRack = [];
        foreach ($racks as $r) {
            $occupancy = RackPlacement::occupancy($pdo, $r['rack_uuid']);
            $usedByRack[$r['rack_uuid']] = RackPlacement::usedU($pdo, $r['rack_uuid'], $occupancy);
            $gapsByRack[$r['rack_uuid']] = RackPlacement::freeIntervals($pdo, $r['rack_uuid'], (int)$r['total_u'], $occupancy);
        }

        // location_uuid / floor arrive with seeder 2026_08_26_003 and the
        // locations table with _001. Both are probed rather than assumed: the
        // code deploys ~20s after save and the seeders are run by hand, so this
        // list has to keep working with neither of them present.
        $hasLocationUuid = SchemaHelper::hasColumn($pdo, 'racks', 'location_uuid');
        $hasFloor        = SchemaHelper::hasColumn($pdo, 'racks', 'floor');

        $result = array_map(function ($r) use ($occ, $usedByRack, $gapsByRack, $pdo, $hasLocationUuid, $hasFloor, $deviceCounts) {
            $o = $occ[$r['rack_uuid']] ?? ['server_count' => 0];
            $usedU = $usedByRack[$r['rack_uuid']] ?? 0;
            $gaps  = $gapsByRack[$r['rack_uuid']] ?? [];
            $largestFree = 0;
            foreach ($gaps as $gap) {
                if ($gap['u'] > $largestFree) {
                    $largestFree = $gap['u'];
                }
            }
            $locationUuid = $hasLocationUuid ? ($r['location_uuid'] ?: null) : null;

            return [
                'rack_uuid' => $r['rack_uuid'],
                'name' => $r['name'],
                'location' => $r['location'],
                'location_uuid' => $locationUuid,
                // Resolved from `locations`, falling back to the legacy text so
                // a rack that has not been linked yet still shows a place.
                'location_name' => LocationResolver::locationName($pdo, $locationUuid) ?: $r['location'],
                'floor' => $hasFloor ? $r['floor'] : null,
                'total_u' => (int)$r['total_u'],
                'numbering_top_down' => (int)$r['numbering_top_down'],
                'notes' => $r['notes'],
                'server_count' => (int)$o['server_count'],
                'device_count' => $deviceCounts[$r['rack_uuid']] ?? 0,
                'used_u' => $usedU,
                'free_u' => max(0, (int)$r['total_u'] - $usedU),
                'largest_free_u' => $largestFree,
                'free_intervals' => $gaps,
                'created_at' => $r['created_at'],
                'updated_at' => $r['updated_at'],
            ];
        }, $racks);

        send_json_response(1, 1, 200, "Racks retrieved successfully", ['racks' => $result]);
    } catch (Throwable $e) {
        error_log("handleRackList error: " . $e->getMessage());
        send_json_response(0, 1, 500, "Failed to list racks");
    }
}

/**
 * Get a single rack with its placed servers.
 */
function handleRackGet($pdo, $user) {
    $rackUuid = $_GET['rack_uuid'] ?? $_POST['rack_uuid'] ?? '';
    if (empty($rackUuid)) {
        send_json_response(0, 1, 400, "rack_uuid is required");
    }

    try {
        $rack = rackFetchByUuid($pdo, $rackUuid);
        if (!$rack) {
            send_json_response(0, 1, 404, "Rack not found");
        }

        // `servers` carries DIRECT placements only. A sled is returned inside
        // its enclosure's `slots`, where the elevation draws it -- listing it
        // here too would paint a full-width faceplate over the box it lives in.
        $directOnly = RackPlacement::enclosuresAvailable($pdo)
            ? " AND rs.enclosure_uuid IS NULL" : "";

        $stmt = $pdo->prepare("
            SELECT rs.config_uuid, rs.start_u, rs.u_height,
                   sc.server_name, sc.configuration_status, sc.chassis_uuid, sc.location
            FROM rack_servers rs
            LEFT JOIN server_configurations sc ON sc.config_uuid = rs.config_uuid
            WHERE rs.rack_uuid = ?{$directOnly}
            ORDER BY rs.start_u ASC
        ");
        $stmt->execute([$rackUuid]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $servers = array_map(function ($s) {
            $startU = (int)$s['start_u'];
            $height = max(1, (int)$s['u_height']);
            return [
                'config_uuid' => $s['config_uuid'],
                'server_name' => $s['server_name'] ?? '(deleted server)',
                'configuration_status' => isset($s['configuration_status']) ? (int)$s['configuration_status'] : null,
                'status_text' => isset($s['configuration_status']) ? rackConfigStatusText($s['configuration_status']) : 'Unknown',
                'start_u' => $startU,
                'u_height' => $height,
                'end_u' => $startU + $height - 1,
                'chassis_name' => rackChassisName($s['chassis_uuid'] ?? null),
                'orphaned' => $s['server_name'] === null,
            ];
        }, $rows);

        $enclosures = RackEnclosure::listForRack($pdo, $rackUuid);

        // Routers, switches and MUXes. Empty until the seeder has run.
        $networkDevices = [];
        if (class_exists('RackNetworkDevice', false)) {
            try {
                $networkDevices = RackNetworkDevice::listForRack($pdo, $rackUuid);
            } catch (Throwable $devError) {
                // The servers and enclosures must still render.
                error_log("handleRackGet network devices error: " . $devError->getMessage());
            }
        }

        // Distinct occupied U, not a sum of heights -- see handleRackList.
        $usedU = RackPlacement::usedU($pdo, $rackUuid);

        $sledCount = 0;
        foreach ($enclosures as $e) {
            $sledCount += $e['slots_used'];
        }

        send_json_response(1, 1, 200, "Rack retrieved successfully", [
            'rack' => [
                'rack_uuid' => $rack['rack_uuid'],
                'name' => $rack['name'],
                'location' => $rack['location'],
                'location_uuid' => rackLocationUuid($pdo, $rack),
                'location_name' => LocationResolver::locationName($pdo, rackLocationUuid($pdo, $rack)) ?: $rack['location'],
                'floor' => SchemaHelper::hasColumn($pdo, 'racks', 'floor') ? $rack['floor'] : null,
                'total_u' => (int)$rack['total_u'],
                'numbering_top_down' => (int)$rack['numbering_top_down'],
                'notes' => $rack['notes'],
                'used_u' => $usedU,
                'free_u' => max(0, (int)$rack['total_u'] - $usedU),
                'server_count' => count($servers) + $sledCount,
                'device_count' => count($networkDevices),
                'created_at' => $rack['created_at'],
                'updated_at' => $rack['updated_at'],
            ],
            'servers' => $servers,
            'enclosures' => $enclosures,
            'network_devices' => $networkDevices,
        ]);
    } catch (Throwable $e) {
        error_log("handleRackGet error: " . $e->getMessage());
        send_json_response(0, 1, 500, "Failed to retrieve rack");
    }
}

/**
 * Create a new rack.
 */
function handleRackCreate($pdo, $user) {
    $name = trim($_POST['name'] ?? '');
    $location = trim($_POST['location'] ?? '');
    $totalU = (int)($_POST['total_u'] ?? 42);
    $numberingTopDown = filter_var($_POST['numbering_top_down'] ?? false, FILTER_VALIDATE_BOOLEAN) ? 1 : 0;
    $notes = trim($_POST['notes'] ?? '');

    if ($name === '') {
        send_json_response(0, 1, 400, "Rack name is required");
    }
    if ($totalU < 1 || $totalU > 100) {
        send_json_response(0, 1, 400, "Rack height (total_u) must be between 1 and 100");
    }

    // A rack now belongs to a LOCATION, and the free-text location is derived
    // from it. The text column stays because a lot of existing code reads it,
    // but once a location_uuid is given it is the location's name that is
    // written there -- a rack cannot claim a site its location does not name.
    $locationUuid = trim($_POST['location_uuid'] ?? '');
    $floor = trim($_POST['floor'] ?? '');

    if ($locationUuid !== '') {
        $problem = LocationResolver::siteProblem($pdo, $locationUuid);
        if ($problem !== null) {
            send_json_response(0, 1, $problem['code'], $problem['message']);
        }
        $location = LocationResolver::locationName($pdo, $locationUuid);
    }

    try {
        $rackUuid = generateUUID();

        $cols = ['rack_uuid', 'name', 'location', 'total_u', 'numbering_top_down', 'notes', 'created_by'];
        $vals = [
            $rackUuid,
            $name,
            $location !== '' ? $location : null,
            $totalU,
            $numberingTopDown,
            $notes !== '' ? $notes : null,
            $user['id'],
        ];

        if (SchemaHelper::hasColumn($pdo, 'racks', 'location_uuid')) {
            $cols[] = 'location_uuid';
            $vals[] = $locationUuid !== '' ? $locationUuid : null;
        }
        if (SchemaHelper::hasColumn($pdo, 'racks', 'floor')) {
            $cols[] = 'floor';
            $vals[] = $floor !== '' ? $floor : null;
        }

        $placeholders = implode(', ', array_fill(0, count($cols), '?'));
        $stmt = $pdo->prepare("INSERT INTO racks (" . implode(', ', $cols)
            . ", created_at, updated_at) VALUES ({$placeholders}, NOW(), NOW())");
        $stmt->execute($vals);

        logActivity($pdo, $user['id'], 'Rack created', 'rack', null,
            "Created rack: $name ($totalU U)" . ($location !== '' ? " at $location" : ''));

        send_json_response(1, 1, 200, "Rack created successfully", [
            'rack_uuid' => $rackUuid,
            'name' => $name,
            'location' => $location,
            'location_uuid' => $locationUuid !== '' ? $locationUuid : null,
            'floor' => $floor !== '' ? $floor : null,
            'total_u' => $totalU,
            'numbering_top_down' => $numberingTopDown,
            'notes' => $notes,
        ]);
    } catch (Throwable $e) {
        error_log("handleRackCreate error: " . $e->getMessage());
        send_json_response(0, 1, 500, "Failed to create rack");
    }
}

/**
 * Update an existing rack. Shrinking total_u below an occupied U is rejected.
 */
function handleRackUpdate($pdo, $user) {
    $rackUuid = $_POST['rack_uuid'] ?? '';
    if (empty($rackUuid)) {
        send_json_response(0, 1, 400, "rack_uuid is required");
    }

    $refuse = function ($code, $message) use ($pdo) {
        $pdo->rollBack();
        send_json_response(0, 1, $code, $message);
    };

    try {
        $pdo->beginTransaction();
        $rack = rackFetchByUuid($pdo, $rackUuid);
        if (!$rack) {
            $refuse(404, "Rack not found");
        }

        $fields = [];
        $values = [];

        if (isset($_POST['name'])) {
            $name = trim($_POST['name']);
            if ($name === '') {
                $refuse(400, "Rack name cannot be empty");
            }
            $fields[] = "name = ?";
            $values[] = $name;
        }
        // Whether the rack changed site or floor. Either one changes the answer
        // to "where is this component", for every component in every server in
        // this rack -- so the propagation below is not optional.
        $addressChanged = false;

        if (isset($_POST['location_uuid']) && SchemaHelper::hasColumn($pdo, 'racks', 'location_uuid')) {
            $locationUuid = trim($_POST['location_uuid']);

            if ($locationUuid === '') {
                $fields[] = "location_uuid = ?";
                $values[] = null;
            } else {
                // A rack already at a retired site may keep it.
                $problem = $locationUuid === rackLocationUuid($pdo, $rack)
                    ? null : LocationResolver::siteProblem($pdo, $locationUuid);
                if ($problem !== null) {
                    $refuse($problem['code'], $problem['message']);
                }
                $resolvedName = LocationResolver::locationName($pdo, $locationUuid) ?? $rack['location'];
                $fields[] = "location_uuid = ?";
                $values[] = $locationUuid;
                // Keep the legacy text agreeing with the link, rather than
                // letting the two describe different places.
                $fields[] = "location = ?";
                $values[] = $resolvedName;
            }
            $addressChanged = $addressChanged || (rackLocationUuid($pdo, $rack) !== ($locationUuid !== '' ? $locationUuid : null));
        } elseif (isset($_POST['location'])) {
            // Pre-migration path, and the Rack View form until it is updated.
            $loc = trim($_POST['location']);
            $fields[] = "location = ?";
            $values[] = $loc !== '' ? $loc : null;
            $addressChanged = true;
        }

        if (isset($_POST['floor']) && SchemaHelper::hasColumn($pdo, 'racks', 'floor')) {
            $floor = trim($_POST['floor']);
            $fields[] = "floor = ?";
            $values[] = $floor !== '' ? $floor : null;
            $addressChanged = $addressChanged || (($rack['floor'] ?? null) !== ($floor !== '' ? $floor : null));
        }
        if (isset($_POST['notes'])) {
            $notes = trim($_POST['notes']);
            $fields[] = "notes = ?";
            $values[] = $notes !== '' ? $notes : null;
        }
        if (isset($_POST['numbering_top_down'])) {
            $fields[] = "numbering_top_down = ?";
            $values[] = filter_var($_POST['numbering_top_down'], FILTER_VALIDATE_BOOLEAN) ? 1 : 0;
        }
        if (isset($_POST['total_u'])) {
            $totalU = (int)$_POST['total_u'];
            if ($totalU < 1 || $totalU > 100) {
                $refuse(400, "Rack height (total_u) must be between 1 and 100");
            }
            // Don't let the rack shrink below the highest occupied U. Read from
            // the shared occupancy so an EMPTY enclosure high in the rack still
            // blocks the shrink -- it holds no sleds, so rack_servers alone
            // would not know it is there.
            $topU = 0;
            $topLabel = null;
            foreach (RackPlacement::occupancy($pdo, $rackUuid) as $item) {
                if ($item['end_u'] > $topU) {
                    $topU = $item['end_u'];
                    $topLabel = $item['label'];
                }
            }
            if ($totalU < $topU) {
                $refuse(400, "Cannot shrink rack to {$totalU}U — {$topLabel} occupies up to U{$topU}. Move it first.");
            }
            $fields[] = "total_u = ?";
            $values[] = $totalU;
        }

        if (empty($fields)) {
            $pdo->rollBack();
            send_json_response(1, 1, 200, "No changes provided", ['rack_uuid' => $rackUuid]);
        }

        $values[] = $rackUuid;
        $stmt = $pdo->prepare("UPDATE racks SET " . implode(', ', $fields) . ", updated_at = NOW() WHERE rack_uuid = ?");
        $stmt->execute($values);

        // The racks did not move, but the answer to "where is this" did. Without
        // this, changing a rack's site would leave every server and every
        // component inside it still naming the old one.
        $resynced = ['configs' => 0, 'components' => 0];
        if ($addressChanged) {
            $resynced = LocationResolver::syncRack($pdo, $rackUuid);
        }
        $pdo->commit();

        logActivity($pdo, $user['id'], 'Rack updated', 'rack', null,
            "Updated rack: " . $rack['name']
            . ($addressChanged ? " (re-stamped {$resynced['configs']} server(s), {$resynced['components']} component(s))" : ''));

        send_json_response(1, 1, 200, "Rack updated successfully", [
            'rack' => rackFetchByUuid($pdo, $rackUuid),
            'resynced' => $resynced,
        ]);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log("handleRackUpdate error: " . $e->getMessage());
        send_json_response(0, 1, 500, "Failed to update rack");
    }
}

/**
 * Delete a rack. Rejected while it still holds servers.
 */
function handleRackDelete($pdo, $user) {
    $rackUuid = $_POST['rack_uuid'] ?? '';
    if (empty($rackUuid)) {
        send_json_response(0, 1, 400, "rack_uuid is required");
    }

    $refuse = function ($code, $message) use ($pdo) {
        $pdo->rollBack();
        send_json_response(0, 1, $code, $message);
    };

    try {
        $pdo->beginTransaction();
        $rack = rackFetchByUuid($pdo, $rackUuid);
        if (!$rack) {
            $refuse(404, "Rack not found");
        }

        $cntStmt = $pdo->prepare("SELECT COUNT(*) AS c FROM rack_servers WHERE rack_uuid = ?");
        $cntStmt->execute([$rackUuid]);
        $count = (int)($cntStmt->fetch(PDO::FETCH_ASSOC)['c'] ?? 0);
        if ($count > 0) {
            $refuse(400, "Cannot delete rack — it still has $count server(s) installed. Remove them first.");
        }

        // An empty enclosure holds no servers and so passes the check above, but
        // deleting the rack around it would strand a row pointing at a rack that
        // no longer exists.
        if (RackPlacement::enclosuresAvailable($pdo)) {
            $encStmt = $pdo->prepare("SELECT COUNT(*) AS c FROM rack_enclosures WHERE rack_uuid = ?");
            $encStmt->execute([$rackUuid]);
            $encCount = (int)($encStmt->fetch(PDO::FETCH_ASSOC)['c'] ?? 0);
            if ($encCount > 0) {
                $refuse(400, "Cannot delete rack — it still has $encCount enclosure(s) installed. Remove them first.");
            }
        }

        // Same reasoning for network devices: their placement row would be left
        // holding U space in a rack that no longer exists. A read failure here
        // refuses the delete rather than assuming the rack is empty.
        if (SchemaHelper::hasTable($pdo, 'rack_network_devices')) {
            $devStmt = $pdo->prepare("SELECT COUNT(*) AS c FROM rack_network_devices WHERE rack_uuid = ?");
            $devStmt->execute([$rackUuid]);
            $devCount = (int)($devStmt->fetch(PDO::FETCH_ASSOC)['c'] ?? 0);
            if ($devCount > 0) {
                $refuse(400, "Cannot delete rack — it still has $devCount network device(s) installed. Remove them first.");
            }
        }

        $stmt = $pdo->prepare("DELETE FROM racks WHERE rack_uuid = ?");
        $stmt->execute([$rackUuid]);
        $pdo->commit();

        logActivity($pdo, $user['id'], 'Rack deleted', 'rack', null, "Deleted rack: " . ($rack['name']));

        send_json_response(1, 1, 200, "Rack deleted successfully", ['rack_uuid' => $rackUuid]);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log("handleRackDelete error: " . $e->getMessage());
        send_json_response(0, 1, 500, "Failed to delete rack");
    }
}

/**
 * Place (or move) a server into a rack at a given start U.
 *
 * WHO MAY: anyone with rack.assign, for any server. Racking is a technician's job and the
 * builds are usually someone else's, so ownership is not checked here (IMS-AUTH-010).
 *
 * Every check and every write now lives in ServerRelocation::move(). This
 * handler is HTTP plumbing only, on purpose: Rack View's place control, the
 * "Move server" dialog on the server card and an approved Move Server request
 * all arrive here or at that same class, and each having its own copy of the
 * bounds/overlap/propagation logic is precisely how the components came to be
 * left behind on a move.
 *
 * `location_uuid` is optional and only ever a CROSS-CHECK: the rack already
 * determines the site. Sending one that disagrees with the rack is refused
 * rather than silently resolved, so the response can never describe a place the
 * caller did not choose.
 *
 * u_height is only ever a PRE-BUILD RESERVATION now (F-11). Once a chassis is
 * installed, the chassis spec decides the height and a disagreeing u_height is
 * refused rather than honoured — a value smaller than the hardware is how a
 * server gets placed in a gap it does not fit, with the collision check none
 * the wiser. Omitted, it is derived from the chassis as before.
 *
 * TWO DESTINATIONS. Send `enclosure_uuid` + `slot_index` to install the server
 * in a bay — the enclosure supplies the rack and the U range, so rack_uuid and
 * start_u are not required and are ignored if sent. Send `rack_uuid` +
 * `start_u` for the direct placement this action has always done; that also
 * takes a server OUT of a bay, because a server is in one place.
 */
/**
 * A whole-number POST field, or null when absent/blank. Anything else is a 400:
 * (int)"12abc" is 12 and (int)"1.9" is 1, which placed servers at positions
 * nobody typed. [IMS-26]
 */
function rackIntParam($key) {
    if (!isset($_POST[$key])) {
        return null;
    }
    $raw = trim((string)$_POST[$key]);
    if ($raw === '') {
        return null;
    }
    if (!ctype_digit($raw)) {
        send_json_response(0, 1, 400, "$key must be a whole number");
    }
    return (int)$raw;
}

function handleRackAssignServer($pdo, $user) {
    $rackUuid      = $_POST['rack_uuid'] ?? '';
    $configUuid    = $_POST['config_uuid'] ?? '';
    $enclosureUuid = trim($_POST['enclosure_uuid'] ?? '');
    $slotIndex     = rackIntParam('slot_index');
    $startU        = rackIntParam('start_u') ?? 0;
    $uHeight       = rackIntParam('u_height');

    if (empty($configUuid)) {
        send_json_response(0, 1, 400, "config_uuid is required");
    }

    if ($enclosureUuid !== '') {
        if ($slotIndex === null || $slotIndex < 1) {
            send_json_response(0, 1, 400, "slot_index must be 1 or greater when placing a server in an enclosure");
        }
    } else {
        if (empty($rackUuid)) {
            send_json_response(0, 1, 400, "rack_uuid and config_uuid are required");
        }
        if ($startU < 1) {
            send_json_response(0, 1, 400, "start_u must be 1 or greater");
        }
    }

    $locationUuid = trim($_POST['location_uuid'] ?? '');

    $result = ServerRelocation::move($pdo, $configUuid, [
        'rack_uuid'      => $rackUuid !== '' ? $rackUuid : null,
        'enclosure_uuid' => $enclosureUuid !== '' ? $enclosureUuid : null,
        'slot_index'     => $slotIndex,
        'location_uuid'  => $locationUuid !== '' ? $locationUuid : null,
        'start_u'        => $startU > 0 ? $startU : null,
        'u_height'       => $uHeight,
    ], [
        'user_id' => $user['id'],
        'reason'  => trim($_POST['reason'] ?? ''),
    ]);

    if (!$result['success']) {
        send_json_response(0, 1, $result['code'], $result['message']);
    }

    $to = $result['data']['to'];

    send_json_response(1, 1, 200, $result['message'], [
        // Shape preserved from before this refactor: the Rack View and the
        // server card both read data.placement.*, and they still can.
        'placement' => [
            'rack_uuid'      => $to['rack_uuid'],
            'config_uuid'    => $configUuid,
            'server_name'    => $to['server_name'],
            'start_u'        => $to['start_u'],
            'u_height'       => $to['u_height'],
            'end_u'          => $to['end_u'],
            'rack_name'      => $to['rack_name'],
            'floor'          => $to['floor'],
            'location_uuid'  => $to['location_uuid'],
            'location_name'  => $to['location_name'],
            // Null for a direct placement, which is what every existing caller
            // reads and continues to get.
            'enclosure_uuid' => $to['enclosure_uuid'] ?? null,
            'enclosure_name' => $to['enclosure_name'] ?? null,
            'slot_index'     => $to['slot_index'] ?? null,
        ],
        'moved'              => $result['data']['moved'],
        'components_updated' => $result['data']['components_updated'],
        'from'               => $result['data']['from'],
        'to'                 => $to,
    ]);
}

/**
 * Remove a server from whatever rack it currently occupies.
 *
 * Delegates to ServerRelocation::unrack(), which clears the U position from
 * every component in the build as well as from the server. Before that this
 * handler deleted the placement row and left 14 components claiming a U in a
 * rack they were no longer in.
 *
 * The server keeps its location: it is out of the rack, not off the site.
 */
function handleRackUnassignServer($pdo, $user) {
    $configUuid = $_POST['config_uuid'] ?? '';
    if (empty($configUuid)) {
        send_json_response(0, 1, 400, "config_uuid is required");
    }

    $result = ServerRelocation::unrack($pdo, $configUuid, [
        'user_id' => $user['id'],
        'reason'  => trim($_POST['reason'] ?? ''),
    ]);

    if (!$result['success']) {
        send_json_response(0, 1, $result['code'], $result['message']);
    }

    send_json_response(1, 1, 200, $result['message'], $result['data']);
}

/**
 * List real servers that are not yet placed in any rack — used to populate
 * the placement picker. Includes a derived u_height per server.
 */
function handleRackUnassignedServers($pdo, $user) {
    try {
        $stmt = $pdo->query("
            SELECT sc.config_uuid, sc.server_name, sc.configuration_status, sc.chassis_uuid, sc.location
            FROM server_configurations sc
            WHERE sc.is_virtual = 0
              AND sc.config_uuid NOT IN (SELECT config_uuid FROM rack_servers)
            ORDER BY sc.server_name ASC
        ");
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $servers = array_map(function ($s) {
            return [
                'config_uuid' => $s['config_uuid'],
                'server_name' => $s['server_name'],
                'configuration_status' => (int)$s['configuration_status'],
                'status_text' => rackConfigStatusText($s['configuration_status']),
                'location' => $s['location'],
                'u_height' => rackDeriveUHeight($s['chassis_uuid'] ?? null),
                'chassis_name' => rackChassisName($s['chassis_uuid'] ?? null),
            ];
        }, $rows);

        send_json_response(1, 1, 200, "Unassigned servers retrieved successfully", ['servers' => $servers]);
    } catch (Throwable $e) {
        error_log("handleRackUnassignedServers error: " . $e->getMessage());
        send_json_response(0, 1, 500, "Failed to list unassigned servers");
    }
}

/**
 * Current rack placement of one server configuration, plus the U-height it needs.
 *
 * Read side of "move this server": the servers list only carries the derived
 * rack_position text, so the placement dialog asks here for the authoritative
 * rack_uuid / start_u AND for the height the server occupies today (re-derived from
 * its chassis, which may have been added after it was racked). The position picker
 * offers only start-U values where that height actually fits.
 */
function handleRackPlacement($pdo, $user) {
    $configUuid = $_POST['config_uuid'] ?? $_GET['config_uuid'] ?? '';
    if (empty($configUuid)) {
        send_json_response(0, 1, 400, "config_uuid is required");
    }

    try {
        $stmt = $pdo->prepare("SELECT config_uuid, server_name, is_virtual, chassis_uuid FROM server_configurations WHERE config_uuid = ? LIMIT 1");
        $stmt->execute([$configUuid]);
        $server = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$server) {
            send_json_response(0, 1, 404, "Server configuration not found");
        }

        $placement = null;
        $row = RackPlacement::getPlacement($pdo, $configUuid);
        if ($row) {
            $startU = (int)$row['start_u'];
            $height = max(1, (int)$row['u_height']);
            $rack = rackFetchByUuid($pdo, $row['rack_uuid']);
            $rackLocationUuid = $rack ? rackLocationUuid($pdo, $rack) : null;
            $enclosure = !empty($row['enclosure_uuid'])
                ? RackEnclosure::get($pdo, $row['enclosure_uuid']) : null;

            $placement = [
                'rack_uuid' => $row['rack_uuid'],
                'rack_name' => $rack['name'] ?? null,
                'total_u' => isset($rack['total_u']) ? (int)$rack['total_u'] : null,
                'start_u' => $startU,
                'u_height' => $height,
                'end_u' => $startU + $height - 1,
                // Set only for a sled. The Move dialog uses these to open on the
                // bay the server is in rather than on a U it does not choose.
                'enclosure_uuid' => $enclosure ? $enclosure['enclosure_uuid'] : null,
                'enclosure_name' => $enclosure ? $enclosure['name'] : null,
                'slot_index' => $row['slot_index'] !== null ? (int)$row['slot_index'] : null,
                // The Move dialog preselects the Location dropdown from these,
                // so it opens on where the server actually is rather than on the
                // first site in the list.
                'location_uuid' => $rackLocationUuid,
                'location_name' => LocationResolver::locationName($pdo, $rackLocationUuid)
                                   ?: ($rack['location'] ?? null),
                'floor' => ($rack && SchemaHelper::hasColumn($pdo, 'racks', 'floor')) ? $rack['floor'] : null,
            ];
        }

        // The full resolved address, including the unracked case where the
        // location comes from the config itself.
        $address = LocationResolver::resolveForConfig($pdo, $configUuid);

        send_json_response(1, 1, 200, "Placement retrieved successfully", [
            'config_uuid' => $configUuid,
            'server_name' => $server['server_name'],
            'is_virtual' => (int)$server['is_virtual'] === 1,
            'placement' => $placement,
            'required_u_height' => rackDeriveUHeight($server['chassis_uuid'] ?? null),
            'chassis_name' => rackChassisName($server['chassis_uuid'] ?? null),
            // A half-width node is meant for a bay. Told to the mover so the
            // dialog can lead with enclosures rather than with a U it will
            // occupy badly.
            'chassis_form_factor' => rackChassisFormFactor($server['chassis_uuid'] ?? null),
            // Where it is now, and where it is if it is not in a rack at all.
            'address' => $address,
            'address_text' => $address ? LocationResolver::formatAddress($address) : null,
            'location_uuid' => $address ? $address['location_uuid'] : null,
            // Told to the mover BEFORE they commit: this is the number of
            // inventory rows the move will re-stamp, and the thing they cannot
            // see for themselves.
            'component_count' => LocationResolver::countComponents($pdo, $configUuid),
        ]);
    } catch (Throwable $e) {
        error_log("handleRackPlacement error: " . $e->getMessage());
        send_json_response(0, 1, 500, "Failed to retrieve rack placement");
    }
}

/* ============================================================
 * Enclosures
 *
 * HTTP plumbing only; every check and every write is in RackEnclosure, for the
 * same reason handleRackAssignServer delegates to ServerRelocation -- a second
 * copy of the bounds and overlap rules is how a rack and the things in it come
 * to disagree.
 *
 * ACL: these three map onto the EXISTING rack.edit permission in
 * api/permission_map.php. An enclosure is rack furniture; installing one is the
 * same authority as editing the rack it goes in. No new permission rows.
 * ============================================================ */

/**
 * Chassis models that can be used as an enclosure — everything in the catalog
 * declaring an `enclosure` block.
 *
 * Returns an empty list, not an error, when ims-data has not been uploaded with
 * an enclosure model in it: "you have no enclosure models" is a true statement
 * and the picker can say so, where a 500 would just look broken.
 */
function handleRackEnclosureModels($pdo, $user) {
    try {
        $models = RackEnclosure::availableModels();
        send_json_response(1, 1, 200, "Enclosure models retrieved successfully", [
            'models' => $models,
            'supported' => RackPlacement::enclosuresAvailable($pdo),
        ]);
    } catch (Throwable $e) {
        error_log("handleRackEnclosureModels error: " . $e->getMessage());
        send_json_response(0, 1, 500, "Failed to list enclosure models");
    }
}

/**
 * Install an enclosure in a rack at a U position.
 */
function handleRackEnclosureAdd($pdo, $user) {
    $rackUuid = trim($_POST['rack_uuid'] ?? '');
    if ($rackUuid === '') {
        send_json_response(0, 1, 400, "rack_uuid is required");
    }

    $result = RackEnclosure::create($pdo, $rackUuid, [
        'name'          => $_POST['name'] ?? '',
        'chassis_uuid'  => $_POST['chassis_uuid'] ?? '',
        'start_u'       => $_POST['start_u'] ?? '',
        'serial_number' => $_POST['serial_number'] ?? '',
        'notes'         => $_POST['notes'] ?? '',
    ], $user['id']);

    if (!$result['success']) {
        send_json_response(0, 1, $result['code'], $result['message']);
    }

    $enclosure = $result['data']['enclosure'];
    logActivity($pdo, $user['id'], 'Enclosure installed', 'rack', null,
        "Installed enclosure {$enclosure['name']} ({$enclosure['model']}) at U{$enclosure['start_u']}");

    send_json_response(1, 1, 200, $result['message'], $result['data']);
}

/**
 * Rename, re-tag or move an enclosure. A move carries its sleds with it.
 */
function handleRackEnclosureUpdate($pdo, $user) {
    $enclosureUuid = trim($_POST['enclosure_uuid'] ?? '');
    if ($enclosureUuid === '') {
        send_json_response(0, 1, 400, "enclosure_uuid is required");
    }

    // Only forward the fields actually sent: RackEnclosure::update() uses
    // array_key_exists to tell "clear this" from "leave it alone", so passing
    // every key would blank the serial and notes on a rename.
    $data = [];
    foreach (['name', 'serial_number', 'notes', 'start_u'] as $field) {
        if (isset($_POST[$field])) {
            $data[$field] = $_POST[$field];
        }
    }

    $result = RackEnclosure::update($pdo, $enclosureUuid, $data, $user['id']);
    if (!$result['success']) {
        send_json_response(0, 1, $result['code'], $result['message']);
    }

    $enclosure = $result['data']['enclosure'];
    logActivity($pdo, $user['id'], 'Enclosure updated', 'rack', null,
        "Updated enclosure {$enclosure['name']}"
        . ($result['data']['sleds_restamped'] > 0
            ? " (moved with {$result['data']['sleds_restamped']} server(s))" : ''));

    send_json_response(1, 1, 200, $result['message'], $result['data']);
}

/**
 * Remove an enclosure from its rack. Refused while it still holds servers.
 */
function handleRackEnclosureRemove($pdo, $user) {
    $enclosureUuid = trim($_POST['enclosure_uuid'] ?? '');
    if ($enclosureUuid === '') {
        send_json_response(0, 1, 400, "enclosure_uuid is required");
    }

    $enclosure = RackEnclosure::get($pdo, $enclosureUuid);

    $result = RackEnclosure::remove($pdo, $enclosureUuid);
    if (!$result['success']) {
        send_json_response(0, 1, $result['code'], $result['message']);
    }

    logActivity($pdo, $user['id'], 'Enclosure removed', 'rack', null,
        "Removed enclosure " . ($enclosure['name'] ?? $enclosureUuid));

    send_json_response(1, 1, 200, $result['message'], $result['data']);
}

/**
 * Every physical server that could be installed in an enclosure bay — racked or
 * not — each carrying where it is right now.
 *
 * SEPARATE FROM rack-unassigned-servers ON PURPOSE. That action answers "what
 * has no home yet" and drives the direct Place-server dialog, which must keep
 * offering exactly that. A BAY is different: moving a server out of U8 and into
 * an FX2s bay is an ordinary move that ServerRelocation::move() already
 * validates and performs, so restricting the bay picker to unracked servers
 * only made a legal operation unreachable. With every server in an estate
 * already racked, it made the bays unfillable.
 *
 * `current_position` is the whole point of the extra columns: the picker has to
 * be able to say "this one is at Rack 1 U8 and will be MOVED here", never move
 * something silently.
 *
 * `exclude_config_uuid` drops the server being moved from its own target list.
 */
function handleRackPlaceableServers($pdo, $user) {
    $exclude = trim($_POST['exclude_config_uuid'] ?? $_GET['exclude_config_uuid'] ?? '');

    try {
        $hasEnclosures = RackPlacement::enclosuresAvailable($pdo);

        // Built up because the enclosure columns exist only after seeder
        // 2026_09_03_003; the same probe pattern as everywhere else here.
        $enclSel  = $hasEnclosures
            ? 'rs.enclosure_uuid, rs.slot_index, e.name AS enclosure_name'
            : 'NULL AS enclosure_uuid, NULL AS slot_index, NULL AS enclosure_name';
        $enclJoin = $hasEnclosures
            ? 'LEFT JOIN rack_enclosures e ON e.enclosure_uuid = rs.enclosure_uuid' : '';

        $sql = "SELECT sc.config_uuid, sc.server_name, sc.configuration_status,
                       sc.chassis_uuid, sc.location,
                       rs.rack_uuid, rs.start_u, rs.u_height,
                       r.name AS rack_name, {$enclSel}
                  FROM server_configurations sc
                  LEFT JOIN rack_servers rs ON rs.config_uuid = sc.config_uuid
                  LEFT JOIN racks r         ON r.rack_uuid    = rs.rack_uuid
                  {$enclJoin}
                 WHERE sc.is_virtual = 0";
        $params = [];
        if ($exclude !== '') {
            $sql .= " AND sc.config_uuid <> ?";
            $params[] = $exclude;
        }
        $sql .= " ORDER BY sc.server_name ASC";

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $servers = array_map(function ($s) {
            $isRacked = !empty($s['rack_uuid']);

            $position = null;
            if ($isRacked) {
                $slot = ($s['slot_index'] !== null) ? (int)$s['slot_index'] : null;
                $position = ($s['rack_name'] ?: 'a rack') . ' '
                    . RackPlacement::positionText($s['start_u'], $s['u_height'], $slot);
                if (!empty($s['enclosure_name'])) {
                    $position .= ' (' . $s['enclosure_name'] . " bay {$slot})";
                }
            }

            return [
                'config_uuid' => $s['config_uuid'],
                'server_name' => $s['server_name'],
                'configuration_status' => (int)$s['configuration_status'],
                'status_text' => rackConfigStatusText($s['configuration_status']),
                'location' => $s['location'],
                'u_height' => rackDeriveUHeight($s['chassis_uuid'] ?? null),
                'chassis_name' => rackChassisName($s['chassis_uuid'] ?? null),
                'is_racked' => $isRacked,
                'rack_uuid' => $isRacked ? $s['rack_uuid'] : null,
                'rack_name' => $isRacked ? $s['rack_name'] : null,
                'enclosure_uuid' => !empty($s['enclosure_uuid']) ? $s['enclosure_uuid'] : null,
                'slot_index' => ($s['slot_index'] !== null) ? (int)$s['slot_index'] : null,
                // "Rack 1 U8" / "Rack 1 U30-U31/S2 (FX2s bay 2)" / null when free.
                'current_position' => $position,
            ];
        }, $rows);

        send_json_response(1, 1, 200, "Placeable servers retrieved successfully", [
            'servers' => $servers,
            'unracked_count' => count(array_filter($servers, fn($s) => !$s['is_racked'])),
        ]);
    } catch (Throwable $e) {
        error_log("handleRackPlaceableServers error: " . $e->getMessage());
        send_json_response(0, 1, 500, "Failed to list placeable servers");
    }
}

/* ============================================================
 * Network devices (routers, switches, MUXes)
 *
 * HTTP plumbing only. Every check and write lives in RackNetworkDevice, which the
 * two Request actions (inventory.device.rack / .unrack) call as well, so a device
 * cannot be placed by an approval in a way this path would have refused.
 * ============================================================ */

/**
 * The class arrives with a new file, after this one, and its tables with a hand-run
 * seeder. Say so plainly instead of fataling on a missing class.
 */
function rackDeviceModelReady() {
    if (!class_exists('RackNetworkDevice', false)) {
        send_json_response(0, 1, 503, "Network device placement is not available yet.");
    }
}

/**
 * Rack a network device, or move one that is already racked.
 * Sending a rack_uuid/start_u for a racked device is a move.
 */
function handleRackDeviceAssign($pdo, $user) {
    rackDeviceModelReady();

    $inventoryId = (int)($_POST['inventory_id'] ?? 0);
    $rackUuid    = trim($_POST['rack_uuid'] ?? '');
    $startU      = (int)($_POST['start_u'] ?? 0);

    if ($inventoryId < 1) {
        send_json_response(0, 1, 400, "inventory_id is required");
    }
    if ($rackUuid === '') {
        send_json_response(0, 1, 400, "rack_uuid is required");
    }
    if ($startU < 1) {
        send_json_response(0, 1, 400, "start_u must be 1 or greater");
    }

    $result = RackNetworkDevice::place($pdo, $inventoryId, $rackUuid, $startU, [
        'user_id' => $user['id'],
        'reason'  => trim($_POST['reason'] ?? ''),
    ]);

    if (!$result['success']) {
        send_json_response(0, 1, $result['code'], $result['message']);
    }

    send_json_response(1, 1, 200, $result['message'], $result['data']);
}

/**
 * Take a network device out of its rack. It stays at the site, back in stock.
 */
function handleRackDeviceUnassign($pdo, $user) {
    rackDeviceModelReady();

    $inventoryId = (int)($_POST['inventory_id'] ?? 0);
    if ($inventoryId < 1) {
        send_json_response(0, 1, 400, "inventory_id is required");
    }

    $ctx = [
        'user_id' => $user['id'],
        'reason'  => trim($_POST['reason'] ?? ''),
    ];
    if (array_key_exists('store_location', $_POST)) {
        $ctx['store_location'] = $_POST['store_location'];
    }

    $result = RackNetworkDevice::unrack($pdo, $inventoryId, $ctx);

    if (!$result['success']) {
        send_json_response(0, 1, $result['code'], $result['message']);
    }

    send_json_response(1, 1, 200, $result['message'], $result['data']);
}

/**
 * Network devices that can be racked: available stock at any site. When rack_uuid
 * is given, units already at that rack's site are flagged and listed first.
 * `scope` widens the list -- 'racked' (units in a rack) or 'all' (both) -- for the
 * Request forms, where placing an already-racked unit is a move.
 */
function handleRackPlaceableDevices($pdo, $user) {
    rackDeviceModelReady();

    $rackUuid = trim($_GET['rack_uuid'] ?? $_POST['rack_uuid'] ?? '');
    $scope    = trim($_GET['scope'] ?? $_POST['scope'] ?? 'available');

    try {
        $devices = RackNetworkDevice::placeableUnits($pdo, $rackUuid !== '' ? $rackUuid : null, $scope);
        send_json_response(1, 1, 200, "Placeable network devices retrieved successfully", [
            'devices' => $devices,
        ]);
    } catch (Throwable $e) {
        error_log("handleRackPlaceableDevices error: " . $e->getMessage());
        send_json_response(0, 1, 500, "Failed to list placeable network devices");
    }
}
