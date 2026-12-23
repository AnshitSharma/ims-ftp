<?php
/**
 * RequestActionExecutor.php — performs the work an approved Request asked for.
 *
 * THE MODEL THIS REPLACES
 * ----------------------
 * Until 2026-08-23 an approval GRANTED the requester a permission for 24 hours
 * and let them do the job themselves. Every phase of that design was spent
 * fencing the grant: per-configuration scoping, a blocked delete, a permission
 * split to stop a hardware grant renaming a build. Handing out authority is not
 * the same as doing the job, and the fences kept leaking.
 *
 * Now the approval does the job. The requester never gains a permission — not
 * for 24 hours, not for a second. There is nothing to scope, nothing to expire
 * and nothing to revoke, because no authority ever moves.
 *
 * WHERE IT RUNS
 * -------------
 * From PipelineManager::applyStageEffect(), which is called INSIDE
 * completeStage()'s open transaction. That placement is the whole failure
 * story: BaseCommand::execute() joins an open transaction rather than nesting,
 * and when it does not own that transaction it throws CommandFailed WITHOUT
 * rolling back — leaving the decision to us. So a failed action returns
 * success=false, completeStage() rolls the approval back with it, and the
 * request stays open showing the engine's own error. An approval can never read
 * "done" while the work it promised did not happen.
 *
 * WHAT IT DOES NOT DO
 * -------------------
 * No deletes, of any kind. That is the existing policy, and it is not merely
 * inherited: BaseFunctions::deleteComponent() is still a bare DELETE with no
 * in-use or configuration-reference guard, so it can destroy an inventory row a
 * live server depends on. Automating that would be worse than granting it.
 *
 * @package BDC_IMS
 * @subpackage Pipelines
 */

require_once(__DIR__ . '/../commands/AddComponentCommand.php');
require_once(__DIR__ . '/../commands/RemoveComponentCommand.php');
require_once(__DIR__ . '/../commands/ReplaceComponentCommand.php');
require_once(__DIR__ . '/../commands/TransitionStatusCommand.php');
require_once(__DIR__ . '/../state/StatusMap.php');
require_once(__DIR__ . '/../../config/WorkflowConfig.php');
require_once(__DIR__ . '/../rack/ServerRelocation.php');
require_once(__DIR__ . '/../location/LocationResolver.php');
require_once(__DIR__ . '/../location/ComponentRelocation.php');
// isCataloguedModel() asks it whether a model exists in ims-data at all.
require_once(__DIR__ . '/../components/ComponentDataService.php');
// RackNetworkDevice is a NEWER file than this one, so it reaches production after it.
// Never a hard require: until it arrives the two device actions fail closed with a
// message, and every other action here is unaffected.
$rackNetworkDeviceFile = __DIR__ . '/../rack/RackNetworkDevice.php';
if (is_readable($rackNetworkDeviceFile)) {
    require_once($rackNetworkDeviceFile);
}
unset($rackNetworkDeviceFile);

class RequestActionExecutor
{
    /** @var PDO */
    private $pdo;

    /**
     * The registry. An action_type absent from this map cannot be authored,
     * cannot be stored and cannot be run — see validateShape().
     *
     * 'scope' is which half of the product the action belongs to; the Request
     * Types editor groups the ceiling checkboxes by it.
     */
    const ACTION_TYPES = [
        'server.component.add' => [
            'label'    => 'Add a component to a server',
            'scope'    => 'server',
            'required' => ['config_uuid', 'component_type', 'component_uuid'],
            // inventory_id (2026-12-18) names the exact stock unit going in.
            'optional' => ['serial_number', 'inventory_id', 'slot_position', 'parent_nic_uuid', 'port_index', 'notes'],
        ],
        'server.component.remove' => [
            'label'    => 'Remove a component from a server',
            'scope'    => 'server',
            'required' => ['config_uuid', 'component_type', 'component_uuid'],
            // inventory_id (2026-12-18) names the exact installed unit coming
            // out; without it (or a serial) an ambiguous match is refused.
            // condition is 'available' (default) or 'failed'; reason goes in the log.
            'optional' => ['serial_number', 'inventory_id', 'cascade', 'condition', 'reason'],
        ],
        'server.component.replace' => [
            'label'    => 'Replace a component in a server',
            'scope'    => 'server',
            'required' => ['config_uuid', 'component_type', 'old_component_uuid', 'new_component_uuid'],
            // old_inventory_id (2026-08-26) names the exact unit coming out.
            // old_component_uuid names a MODEL, and a build with four identical
            // DIMMs -- none of which carries a serial number -- gave the request
            // form four choices that produced one identical payload. The
            // inventory row id is the only thing that separates them. Optional,
            // never required: it cannot be known for a configuration whose state
            // comes from the legacy JSON columns, where it is always NULL.
            // new_inventory_id is old_inventory_id's mirror for the part going IN
            // [M-11]: same argument, same reason it cannot be required.
            // serial_number, when given, also names the incoming unit.
            'optional' => ['old_serial_number', 'old_inventory_id', 'new_inventory_id',
                           'serial_number', 'slot_position', 'notes', 'condition', 'reason'],
        ],
        'server.config.create' => [
            'label'    => 'Create a new server configuration',
            'scope'    => 'server',
            'required' => ['server_name'],
            // A PHYSICAL build must name its site, its destination and its
            // serial, exactly as the Create Server form must (F-01/F-03/F-04).
            // They are 'optional' HERE only because a VIRTUAL build legitimately
            // has none of them; ServerCreationService is what actually decides,
            // so the two routes cannot drift apart again.
            //
            // rack_position is still NOT accepted (removed 2026-09-13): it was
            // forwarded with no occupancy check behind it, writing a placement
            // string no rack agreed with. A real destination is rack_uuid +
            // start_u, or enclosure_uuid + slot_index, and it is checked.
            // u_height is the U the server reserves until its chassis is
            // installed -- the Create Server form sends it, so a request raised
            // from that form must be able to carry it too.
            'optional' => ['description', 'location', 'is_virtual', 'is_sandbox',
                           'serial_number', 'location_uuid',
                           'rack_uuid', 'start_u', 'u_height', 'enclosure_uuid', 'slot_index',
                           'location_name', 'rack_name', 'enclosure_name'],
        ],
        'server.config.update' => [
            'label'    => 'Update a server\'s details',
            'scope'    => 'server',
            'required' => ['config_uuid', 'fields'],
            'optional' => [],
        ],
        'server.config.transition' => [
            'label'    => 'Change a server\'s status',
            'scope'    => 'server',
            'required' => ['config_uuid', 'to_status'],
            'optional' => ['notes'],
        ],
        // 2026-08-26. Moving a server is admin work -- api.php role-gates the
        // whole rack module -- so this is the only route for anyone else. The
        // requester never gains rack.assign; the approval performs the move.
        //
        // rack_uuid + start_u are OPTIONAL because "put it at this site but not
        // in a rack yet" is a real request. Given a rack, the U is required and
        // is checked against the rack's real occupancy at approval time.
        'server.relocate' => [
            'label'    => 'Move a server to another location / rack / U',
            'scope'    => 'server',
            'required' => ['config_uuid', 'location_uuid'],
            // location_name / rack_name are DISPLAY-ONLY snapshots the client
            // sends so the request list and the approver's confirmation can read
            // "move to Jaipur Office - RACK 12 - U8" without a join. They are
            // never read when performing the move -- the uuids are -- so a stale
            // or forged name misleads nobody about what actually happens.
            //
            // TWO DESTINATION SHAPES, matching rack-assign-server (F-12).
            // `rack_uuid` + `start_u` is a direct placement. `enclosure_uuid` +
            // `slot_index` installs the server in a BAY, where the enclosure
            // supplies the rack and the U range. Before these two keys existed
            // here, a request to move a sled into an FX2s could not be
            // expressed at all -- validateShape() rejects undeclared keys -- so
            // the only way to do it was the admin-only rack module, which is
            // precisely the route this action exists to avoid.
            'optional' => ['rack_uuid', 'start_u', 'enclosure_uuid', 'slot_index',
                           'reason', 'location_name', 'rack_name', 'enclosure_name'],
        ],
        'inventory.component.add' => [
            'label'    => 'Add a component to inventory',
            'scope'    => 'inventory',
            'required' => ['component_type', 'data'],
            'optional' => [],
        ],
        'inventory.component.edit' => [
            'label'    => 'Update an inventory record',
            'scope'    => 'inventory',
            'required' => ['component_type', 'inventory_id', 'data'],
            'optional' => [],
        ],
        // 2026-08-26. The Hardware Handover action: get a loose part from the
        // site it is at to the site it is needed at.
        //
        // Scope is 'inventory' rather than 'server' because it moves STOCK, not
        // a machine -- and because the Request Types editor renders exactly the
        // two groups, so an action belonging to neither would never appear as a
        // tickable ceiling.
        //
        // inventory_id, NOT component_uuid: a UUID names a MODEL, and the whole
        // problem is that two units of one model can be at two different sites.
        // Only an inventory row identifies the object somebody has to carry.
        //
        // handover_user_id names the person who will carry it. It is RECORDED,
        // and PipelineManager uses it to OWN the confirmation step -- it is
        // never an authorization input. Guard 2 stands: the work is performed on
        // behalf of tickets.created_by, never anyone named in a payload.
        //
        // The *_name keys are display-only snapshots the client sends so the
        // request list reads "Noida Yotta -> Jaipur Office" without a join,
        // exactly as server.relocate's location_name does. They are never read
        // when performing the move.
        'inventory.component.relocate' => [
            'label'    => 'Move a component to another location',
            'scope'    => 'inventory',
            'required' => ['component_type', 'inventory_id', 'location_uuid'],
            'optional' => ['store_location', 'reason', 'handover_user_id',
                           'component_name', 'serial_number',
                           'from_location_name', 'to_location_name'],
        ],
        // 2026-09-29. Network devices (routers, switches, MUXes) are racked beside
        // servers, and rack.assign is not something every requester holds -- so,
        // like server.relocate, these are the route for everyone else. The
        // requester never gains rack.assign; the approval performs the placement.
        //
        // Scope is 'inventory' because the unit is stock, not a build, and the
        // Request Types editor renders only the 'server' and 'inventory' groups.
        //
        // inventory_id, NOT a model uuid: two units of one model are two different
        // boxes, and only the row says which one somebody is racking. Placing an
        // already-racked device is a MOVE (to another U, rack or site).
        //
        // device_name / serial_number / location_name / rack_name are DISPLAY-ONLY
        // snapshots so the request list reads a device and its destination without
        // a join. They are never read when the placement is performed -- the ids are.
        'inventory.device.rack' => [
            'label'    => 'Rack a network device (or move it)',
            'scope'    => 'inventory',
            'required' => ['inventory_id', 'rack_uuid', 'start_u'],
            'optional' => ['reason', 'device_name', 'serial_number', 'location_name', 'rack_name'],
        ],
        'inventory.device.unrack' => [
            'label'    => 'Remove a network device from its rack',
            'scope'    => 'inventory',
            'required' => ['inventory_id'],
            'optional' => ['store_location', 'reason', 'device_name', 'serial_number', 'rack_name'],
        ],
    ];

    /**
     * server.config.update writes these and only these.
     *
     * configuration_status is DELIBERATELY ABSENT. Finalizing runs comprehensive
     * validation and refuses virtual configs in server-finalize-config, and every
     * other lifecycle move is TransitionStatusCommand's job — which is why
     * server.config.transition exists as a separate action. One door per state
     * change, the same rule handleUpdateConfiguration() enforces at
     * server_api.php:216.
     *
     * rack_position was REMOVED on 2026-08-26. It is derived from the real
     * rack_servers placement (RackPlacement.php:9-13), so a value typed into a
     * request survived only until the next sync -- long enough for an approver to
     * believe it, not long enough to be true. Moving a server is what
     * `server.relocate` is for, and it moves the components too.
     */
    const UPDATABLE_CONFIG_FIELDS = ['server_name', 'description', 'location', 'notes'];

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    /** @return string[] every action type, for validation and the editor UI. */
    public static function actionTypes()
    {
        return array_keys(self::ACTION_TYPES);
    }

    /** @return array|null label/scope/payload-shape for one action type. */
    public static function describe($actionType)
    {
        return isset(self::ACTION_TYPES[$actionType]) ? self::ACTION_TYPES[$actionType] : null;
    }

    /**
     * A one-line, human-readable rendering of a stored action, for the request
     * list and the approver's confirmation. Display only — never an input to
     * any authorization decision.
     */
    public static function summarise($actionType, array $payload)
    {
        $spec = self::describe($actionType);
        if ($spec === null) {
            return 'Unknown action';
        }

        $type = isset($payload['component_type']) ? $payload['component_type'] : '?';
        $where = self::shortUuid(isset($payload['config_uuid']) ? $payload['config_uuid'] : '');

        switch ($actionType) {
            case 'server.component.add':
                return "Add {$type} to server {$where}";
            case 'server.component.remove':
                return "Remove {$type} from server {$where}";
            case 'server.component.replace':
                return "Replace {$type} in server {$where}";
            case 'server.config.create':
                $label = 'Create server "' . (isset($payload['server_name']) ? $payload['server_name'] : '?') . '"';
                if (!empty($payload['is_virtual'])) {
                    return $label . ' (template)';
                }
                // The serial and the destination, so an approver can check them
                // against the machine before it is created.
                if (!empty($payload['serial_number'])) {
                    $label .= ', SN ' . $payload['serial_number'];
                }
                if (!empty($payload['location_uuid']) || !empty($payload['rack_uuid'])) {
                    $label .= ' at ' . self::relocateTargetLabel($payload);
                }
                if (!empty($payload['slot_index'])) {
                    $label .= " \u{00B7} " . (!empty($payload['enclosure_name']) ? $payload['enclosure_name'] . ' ' : '')
                        . 'bay ' . (int)$payload['slot_index'];
                } elseif (!empty($payload['u_height'])) {
                    $label .= ' (' . (int)$payload['u_height'] . 'U)';
                }
                return $label;
            case 'server.config.update':
                // The fields, and where a location change takes it: that one moves the server.
                $fields = isset($payload['fields']) && is_array($payload['fields']) ? $payload['fields'] : [];
                $names = array_map(function ($field) use ($fields) {
                    return $field === 'location' && is_scalar($fields[$field])
                        ? "location to {$fields[$field]}" : str_replace('_', ' ', $field);
                }, array_keys($fields));
                return "Update details of server {$where}" . ($names ? ' — ' . implode(', ', $names) : '');
            case 'server.config.transition':
                return "Set server {$where} to " . (isset($payload['to_status']) ? $payload['to_status'] : '?');
            case 'server.relocate':
                // Named, not uuid'd: an approver reading "move to Jaipur Office"
                // can sanity-check it; "move to a1b2c3d4" tells them nothing.
                return "Move server {$where} to " . self::relocateTargetLabel($payload);
            case 'inventory.component.add':
                return "Add a {$type} to inventory";
            case 'inventory.component.edit':
                // The FIELDS, not just the row. A request carries only what the
                // requester actually changed, and an approver reading "Status,
                // Location" can sanity-check it; "record #412" tells them only
                // that something, somewhere in the row, is about to move.
                $fields = (isset($payload['data']) && is_array($payload['data']))
                    ? array_keys($payload['data'])
                    : [];
                return "Update {$type} inventory record #"
                    . (isset($payload['inventory_id']) ? $payload['inventory_id'] : '?')
                    . (empty($fields) ? '' : ' — ' . implode(', ', $fields));
            case 'inventory.component.relocate':
                // Named, not uuid'd, for the same reason server.relocate is: an
                // approver reading "Noida Yotta -> Jaipur Office" can sanity-check
                // it; a pair of short uuids tells them nothing.
                return self::handoverLabel($type, $payload);
            case 'inventory.device.rack':
                return 'Rack ' . self::deviceLabel($payload) . ' at ' . self::relocateTargetLabel($payload);
            case 'inventory.device.unrack':
                return 'Remove ' . self::deviceLabel($payload) . ' from '
                    . (!empty($payload['rack_name']) ? $payload['rack_name'] : 'its rack');
        }
        return $spec['label'];
    }

    /**
     * The exact units and the new values an action carries, for the approver. Read from the
     * database, never from names in the payload. Display only.
     *
     * @param array $payload
     * @param bool  $pending also show where the unit is now, and the values being replaced;
     *                       after the work has run those describe a later state
     * @param int   $ticketId the request the action belongs to
     * @return array list of ['label' => string, 'value' => string]
     */
    public function details($actionType, array $payload, $pending, $ticketId)
    {
        $rows = [];
        $add = function ($label, $value) use (&$rows) {
            $value = trim((string)$value);
            if ($value !== '') {
                $rows[] = ['label' => $label, 'value' => mb_strlen($value) > 300 ? mb_substr($value, 0, 300) . '…' : $value];
            }
        };
        $type = (string)($payload['component_type'] ?? '');
        $unit = function ($label, $type, $id, $serial = null) use ($add, $pending, $ticketId) {
            $add($label, !empty($id) ? $this->unitText($type, (int)$id, $pending, $ticketId)
                : (!empty($serial) ? "SN $serial" : ''));
        };
        $change = function ($label, $old, $new) use ($add, $pending) {
            $new = is_scalar($new) && trim((string)$new) !== '' ? (string)$new : '(empty)';
            $old = is_scalar($old) && trim((string)$old) !== '' ? (string)$old : '(empty)';
            $add($label, $pending ? "$old → $new" : $new);
        };
        $goesTo = isset($payload['condition']) ? ($payload['condition'] === 'failed' ? 'Failed' : 'Stock') : '';

        try {
            switch ($actionType) {
                case 'server.component.add':
                    $unit('Unit', $type, $payload['inventory_id'] ?? null, $payload['serial_number'] ?? null);
                    $add('Slot', $payload['slot_position'] ?? '');
                    break;
                case 'server.component.remove':
                    $unit('Coming out', $type, $payload['inventory_id'] ?? null, $payload['serial_number'] ?? null);
                    $add('Goes to', $goesTo);
                    break;
                case 'server.component.replace':
                    $old = ActionComponentSpec::describe($type, (string)($payload['old_component_uuid'] ?? ''));
                    $add('Model coming out', $old['name'] ?? '');
                    $unit('Coming out', $type, $payload['old_inventory_id'] ?? null, $payload['old_serial_number'] ?? null);
                    $add('Goes to', $goesTo);
                    $unit('Going in', $type, $payload['new_inventory_id'] ?? null, $payload['serial_number'] ?? null);
                    $add('Slot', $payload['slot_position'] ?? '');
                    break;
                case 'inventory.component.relocate':
                    $unit('Unit', $type, $payload['inventory_id'] ?? null);
                    $add('Shelf', $payload['store_location'] ?? '');
                    break;
                case 'inventory.device.rack':
                case 'inventory.device.unrack':
                    $unit('Unit', 'networkdevice', $payload['inventory_id'] ?? null);
                    $add('Shelf', $payload['store_location'] ?? '');
                    break;
                case 'inventory.component.edit':
                    $unit('Unit', $type, $payload['inventory_id'] ?? null);
                    $now = $this->unitRow($type, (int)($payload['inventory_id'] ?? 0)) ?: [];
                    $status = ['0' => 'Failed', '1' => 'Available', '2' => 'In use'];
                    foreach ((array)($payload['data'] ?? []) as $field => $value) {
                        $old = $now[$field] ?? null;
                        if ($field === 'Status') {
                            $old = $status[(string)$old] ?? $old;
                            $value = is_scalar($value) ? ($status[(string)$value] ?? $value) : $value;
                        }
                        $change(trim(preg_replace('/(?<=[a-z])(?=[A-Z])|_/', ' ', (string)$field)), $old, $value);
                    }
                    break;
                case 'server.config.update':
                    $stmt = $this->pdo->prepare('SELECT * FROM server_configurations WHERE config_uuid = ? LIMIT 1');
                    $stmt->execute([$payload['config_uuid'] ?? '']);
                    $now = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
                    foreach ((array)($payload['fields'] ?? []) as $field => $value) {
                        $change(ucfirst(str_replace('_', ' ', (string)$field)), $now[$field] ?? null, $value);
                    }
                    break;
                case 'server.config.create':
                    $add('Description', $payload['description'] ?? '');
                    break;
            }
            $add('Reason', $payload['reason'] ?? '');
            $add('Note', $payload['notes'] ?? '');
        } catch (Throwable $e) {
            error_log('RequestActionExecutor::details error: ' . $e->getMessage());
        }
        return $rows;
    }

    /** One stock row, or null. The type is checked, because it becomes a table name. */
    private function unitRow($type, $id)
    {
        if ($id <= 0 || !in_array($type, WorkflowConfig::getValidComponentTypes(), true)) {
            return null;
        }
        $stmt = $this->pdo->prepare("SELECT * FROM `{$type}inventory` WHERE ID = ? LIMIT 1");
        $stmt->execute([$id]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private function unitText($type, $id, $pending, $ticketId)
    {
        $unit = $this->unitRow($type, $id);
        if ($unit === null) {
            return "record #$id" . ($pending ? ', which no longer exists' : '');
        }
        $bits = [!empty($unit['AssetTag']) ? $unit['AssetTag'] : "record #$id",
                 !empty($unit['SerialNumber']) ? "SN {$unit['SerialNumber']}" : 'no serial recorded'];
        if ($pending) {
            $site = trim((string)($unit['Location'] ?? ''));
            if (!empty($unit['ServerUUID'])) {
                $stmt = $this->pdo->prepare('SELECT server_name FROM server_configurations WHERE config_uuid = ? LIMIT 1');
                $stmt->execute([$unit['ServerUUID']]);
                $bits[] = 'in ' . ($stmt->fetchColumn() ?: 'a server');
            } else {
                $status = ['0' => 'failed', '1' => 'free', '2' => 'in use'];
                $bits[] = ($status[(string)$unit['Status']] ?? 'unknown') . ($site !== '' ? " at $site" : '');
            }
            $others = self::openRequestsNaming($this->pdo, $ticketId)["$type#$id"] ?? [];
            if ($others) {
                $bits[] = 'also named in #' . implode(', #', $others);
            }
        }
        return implode(' · ', $bits);
    }

    /** The units one action names, as "type#id". */
    public static function unitsNamed($actionType, array $payload)
    {
        $type = strpos((string)$actionType, 'inventory.device.') === 0
            ? 'networkdevice' : (string)($payload['component_type'] ?? '');
        $units = [];
        foreach (['inventory_id', 'old_inventory_id', 'new_inventory_id'] as $key) {
            if (!empty($payload[$key]) && ctype_digit((string)$payload[$key])) {
                $units[] = $type . '#' . (int)$payload[$key];
            }
        }
        return $units;
    }

    /**
     * Which open requests already name which unit: "type#id" => [ticket numbers].
     * A request, its parent and its prerequisites are one piece of work and do not count
     * against each other. Nothing is reserved: the first approval wins.
     */
    public static function openRequestsNaming($pdo, $ticketId = 0)
    {
        try {
            $hasParent = SchemaHelper::hasColumn($pdo, 'tickets', 'parent_ticket_id');
            $stmt = $pdo->query("SELECT t.id, t.ticket_number, " . ($hasParent ? 't.parent_ticket_id' : 'NULL') . " AS parent_id,
                                        a.action_type, a.payload
                                   FROM ticket_actions a JOIN tickets t ON t.id = a.ticket_id
                                  WHERE a.status = 'pending' AND t.status IN ('draft', 'in_progress') ORDER BY t.id");
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            error_log('RequestActionExecutor::openRequestsNaming error: ' . $e->getMessage());
            return [];
        }
        $parentOf = array_column($rows, 'parent_id', 'id');
        $named = [];
        foreach ($rows as $row) {
            if ($ticketId && ((int)$row['id'] === (int)$ticketId || (int)$row['parent_id'] === (int)$ticketId
                || (int)($parentOf[$ticketId] ?? 0) === (int)$row['id'])) {
                continue;
            }
            foreach (self::unitsNamed($row['action_type'], json_decode($row['payload'], true) ?: []) as $unit) {
                $named[$unit][$row['id']] = $row['ticket_number'];
            }
        }
        return array_map('array_values', $named);
    }

    /**
     * What is already wrong with an action that no command can dry-run, or null. A full rack
     * is not checked here: it may be free by the time the request is approved.
     */
    private function stateProblem($actionType, array $payload, $userId)
    {
        $exists = function ($sql, $value) {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([$value]);
            return $stmt->fetchColumn() !== false;
        };
        if (!empty($payload['location_uuid']) && SchemaHelper::hasTable($this->pdo, 'locations')
            && !$exists('SELECT 1 FROM locations WHERE location_uuid = ? AND is_active = 1', $payload['location_uuid'])) {
            return 'That location does not exist or has been retired';
        }
        if (!empty($payload['rack_uuid']) && !$exists('SELECT 1 FROM racks WHERE rack_uuid = ?', $payload['rack_uuid'])) {
            return 'That rack no longer exists';
        }
        if (in_array($actionType, ['server.relocate', 'server.config.update'], true)
            && !$exists('SELECT 1 FROM server_configurations WHERE config_uuid = ?', $payload['config_uuid'])) {
            return 'That server no longer exists';
        }
        if ($actionType === 'server.config.create' && empty($payload['is_virtual']) && !empty($payload['serial_number'])
            && $exists('SELECT 1 FROM server_configurations WHERE serial_number = ?', trim((string)$payload['serial_number']))) {
            return "Another server already has serial number {$payload['serial_number']}";
        }

        // These change one stock record, so the real change is tried and taken back.
        $try = ['inventory.component.add' => 'addInventoryComponent', 'inventory.component.edit' => 'editInventoryComponent',
                'inventory.component.relocate' => 'relocateComponent'][$actionType] ?? null;
        if ($try === null || $this->pdo->inTransaction()) {
            return null;
        }
        $this->pdo->beginTransaction();
        try {
            $result = $this->$try($payload, $userId);
        } finally {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
        }
        return $result['success'] ? null : implode('; ', $result['errors']);
    }

    /**
     * A readable name for the network device a rack/unrack action is about. The
     * model name is only present when the client sent it (this is static and has
     * no PDO), so it falls back to the serial, then the inventory id -- the things
     * that identify the physical box.
     */
    private static function deviceLabel(array $payload)
    {
        $what = !empty($payload['device_name']) ? $payload['device_name'] : 'network device';
        if (!empty($payload['serial_number'])) {
            $what .= ' SN ' . $payload['serial_number'];
        } elseif (!empty($payload['inventory_id'])) {
            $what .= ' #' . (int)$payload['inventory_id'];
        }
        return $what;
    }

    /**
     * A readable one-liner for a component handover.
     *
     * Falls back to the serial number, then the inventory id, because those are
     * what identify the physical object. The model name is only present when the
     * client sent it, and summarise() is static with no PDO to look one up.
     */
    private static function handoverLabel($type, array $payload)
    {
        $what = !empty($payload['component_name']) ? $payload['component_name'] : $type;
        if (!empty($payload['serial_number'])) {
            $what .= ' SN ' . $payload['serial_number'];
        } elseif (!empty($payload['inventory_id'])) {
            $what .= ' #' . (int)$payload['inventory_id'];
        }

        $to = !empty($payload['to_location_name'])
            ? $payload['to_location_name']
            : (!empty($payload['location_uuid']) ? 'location ' . self::shortUuid($payload['location_uuid']) : '?');

        return !empty($payload['from_location_name'])
            ? "Hand over {$what} from {$payload['from_location_name']} to {$to}"
            : "Hand over {$what} to {$to}";
    }

    /**
     * A readable destination for a relocate action.
     *
     * summarise() is static and has no PDO, so the names are read from the
     * payload when the client put them there (it does -- the Move dialog knows
     * them already) and fall back to a short uuid when it did not. Display only.
     */
    private static function relocateTargetLabel(array $payload)
    {
        $bits = [];

        if (!empty($payload['location_name'])) {
            $bits[] = $payload['location_name'];
        } elseif (!empty($payload['location_uuid'])) {
            $bits[] = 'location ' . self::shortUuid($payload['location_uuid']);
        }

        if (!empty($payload['rack_name'])) {
            $bits[] = $payload['rack_name'];
        } elseif (!empty($payload['rack_uuid'])) {
            $bits[] = 'rack ' . self::shortUuid($payload['rack_uuid']);
        }

        if (!empty($payload['start_u'])) {
            $bits[] = 'U' . (int)$payload['start_u'];
        }

        return empty($bits) ? '?' : implode(" \u{00B7} ", $bits);
    }

    private static function shortUuid($uuid)
    {
        $uuid = (string)$uuid;
        return $uuid === '' ? '?' : substr($uuid, 0, 8);
    }

    /**
     * Shape-check one action without changing anything, plus a dryRun() through
     * the real ValidationEngine where the action is command-backed.
     *
     * Called at SUBMIT time so an impossible request is refused while the
     * requester is still looking at it, rather than after it has cost an admin
     * an approval. dryRun() locks and rolls back, so it is a pure read.
     *
     * TWO FAILURES ARE NOT A REFUSAL, and they are the same failure wearing
     * different clothes:
     *   - 'inventory_component_not_found' -- the model is catalogued but no unit
     *     of it has ever been recorded;
     *   - 'component_unavailable' -- units exist, but every one of them is in
     *     another server or marked failed.
     * From the requester's chair those are one situation: nothing they can fit.
     * The fix for both is the same prerequisite request adding a unit, so both
     * return VALID and report the gap as `deferred` for the caller to offer.
     * Refusing either left the requester at a dead end -- the dropdown offers
     * every catalogued model, so they could not have known.
     *
     * The 2026-08-23 rule that 'component_unavailable' is ALWAYS a refusal is
     * deliberately narrowed rather than dropped, because its reasoning still
     * holds wherever more stock would not help. isPureStockShortage() is that
     * line: a requester who named a SERIAL named one physical unit, and adding a
     * different record does not give them that one, so a named serial stays a
     * refusal. So does any model that still has a free unit -- if one is free
     * and the add failed anyway, the answer is not "buy another".
     *
     * Everything else stays a refusal.
     *
     * @return array ['valid' => bool, 'errors' => string[], 'deferred' => array|null]
     */
    public function preflight($actionType, array $payload, $userId = 0)
    {
        $errors = $this->validateShape($actionType, $payload);
        if (!empty($errors)) {
            return ['valid' => false, 'errors' => $errors];
        }

        // An edit names a ROW, not a configuration, so buildCommand() has nothing
        // to dry-run for it. The one thing worth checking is the one thing that
        // can already be wrong: does that row still exist? Refusing here tells
        // the requester while they are still looking at the form, instead of
        // letting an approval be spent on a record that has since been deleted.
        if ($actionType === 'inventory.component.edit'
            && !$this->inventoryRecordExists($payload['component_type'], $payload['inventory_id'])) {
            return ['valid' => false, 'errors' => ['That inventory record no longer exists']];
        }

        // Same courtesy for a device: refuse now, while the requester is looking at
        // the form, rather than after an approval has been spent on a deleted unit.
        // The U range itself is checked against the rack at approval time, when it
        // is the state that matters -- a slot that fills up in between is a refusal.
        if (in_array($actionType, ['inventory.device.rack', 'inventory.device.unrack'], true)
            && !$this->inventoryRecordExists('networkdevice', $payload['inventory_id'])) {
            return ['valid' => false, 'errors' => ['That network device no longer exists']];
        }

        if ($actionType === 'server.config.update') {
            $target = $this->locationTarget($payload);
            if (isset($target['error'])) {
                return ['valid' => false, 'errors' => [$target['error']]];
            }
        }

        try {
            $problem = $this->stateProblem($actionType, $payload, $userId);
        } catch (Throwable $e) {
            error_log('RequestActionExecutor::stateProblem error: ' . $e->getMessage());
            $problem = 'Could not check this action.';
        }
        if ($problem !== null) {
            return ['valid' => false, 'errors' => [$problem]];
        }

        // Several free units and none named: the approval would pick one by itself.
        if (in_array($actionType, ['server.component.add', 'server.component.replace'], true)) {
            $gap = self::stockGap($actionType, $payload);
            $counts = $gap['inventory_id'] === null && $gap['serial_number'] === null
                ? self::stockCounts($this->pdo, $gap['component_type'], $gap['component_uuid']) : null;
            if ($counts !== null && $counts['free'] > 1) {
                return ['valid' => false, 'errors' => ["{$counts['free']} units of this model are free. Choose which one to fit."]];
            }
        }

        // A dry run needs the configuration to exist already, so it applies to
        // the actions that name one. server.config.create has nothing to dry-run
        // against, by definition.
        try {
            $command = $this->buildCommand($actionType, $payload, 0);
            if ($command !== null) {
                $verdict = $command->dryRun();
                if ($verdict->blocking()) {
                    return [
                        'valid'  => false,
                        'errors' => ['This would be rejected: ' . $this->verdictSummary($verdict)],
                    ];
                }
            }
        } catch (CommandFailed $e) {
            $deferrable = ($e->errorType === 'inventory_component_not_found'
                    && self::stockGap($actionType, $payload)['inventory_id'] === null)
                || ($e->errorType === 'component_unavailable'
                    && $this->isPureStockShortage($actionType, $payload));

            if ($deferrable) {
                $gap = self::stockGap($actionType, $payload);

                // "No unit of a REAL model" is a not-yet. A uuid the hardware
                // catalogue has never heard of is not: no inventory record can be
                // created for it either (addComponent validates against ims-data
                // and refuses), so deferring would only move the dead end further
                // down the line. The dropdowns cannot produce one of these -- a
                // hand-built request can.
                if (!$this->isCataloguedModel($gap['component_type'], $gap['component_uuid'])) {
                    return ['valid' => false, 'errors' => [$e->getMessage()]];
                }

                // How many we hold but cannot fit, so the offer can say "we hold
                // 2, both in use" rather than the flatly wrong "not in inventory".
                $counts = self::stockCounts($this->pdo, $gap['component_type'], $gap['component_uuid']);
                $gap['held'] = $counts === null ? 0 : $counts['held'];

                return ['valid' => true, 'errors' => [], 'deferred' => $gap];
            }
            return ['valid' => false, 'errors' => [$e->getMessage()]];
        } catch (Exception $e) {
            error_log('RequestActionExecutor::preflight error: ' . $e->getMessage());
            return ['valid' => false, 'errors' => ['Could not check this action.']];
        }

        return ['valid' => true, 'errors' => []];
    }

    /**
     * Does the hardware catalogue know this model at all?
     *
     * The same check inventory insertion itself runs (rule 1: UUID validation is
     * never bypassed), asked here only to tell "we have none of these yet" apart
     * from "there is no such thing". FAILS CLOSED: if the catalogue cannot be
     * read, the answer is no and the action is refused, because the alternative
     * is a request nobody can ever fulfil sitting in an approver's queue.
     */
    private function isCataloguedModel($componentType, $uuid)
    {
        if ($componentType === '' || $uuid === '') {
            return false;
        }

        try {
            $service = ComponentDataService::getInstance();
            return $service->validateComponentUuid($componentType, $uuid) === true;
        } catch (Exception $e) {
            error_log('RequestActionExecutor::isCataloguedModel error: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Is this 'component_unavailable' really just "we have none free"?
     *
     * The narrowing that keeps the old rule where it was right. Two cases are
     * still refusals and must stay so:
     *   - a NAMED UNIT, by serial or by record. They asked for one physical unit; recording a
     *     different one does not hand it to them, so a prerequisite request
     *     would satisfy nothing.
     *   - a model that still has a FREE unit. Something else refused that add,
     *     and adding more stock is not the answer to it.
     *
     * FAILS CLOSED: an unreadable count is not a shortage, so the refusal
     * stands. Better a refusal the requester can question than a prerequisite
     * they cannot fulfil.
     */
    private function isPureStockShortage($actionType, array $payload)
    {
        $gap = self::stockGap($actionType, $payload);
        if ($gap['serial_number'] !== null || $gap['inventory_id'] !== null) {
            return false;
        }

        $counts = self::stockCounts($this->pdo, $gap['component_type'], $gap['component_uuid']);
        return $counts !== null && $counts['free'] === 0;
    }

    /**
     * How many units of one model inventory holds, and how many can be fitted.
     *
     * FREE is what every add path means by it: Status = 1 and not already bound
     * to a configuration. HELD is everything else — in use, failed, or an
     * unknown status — carried so a notice can distinguish "we have never had
     * one of these" from "we have two and both are busy". Those read the same to
     * the code and completely differently to a person.
     *
     * Static, and taking its PDO, because two callers need one definition of the
     * word from different objects: preflight() here, and
     * PipelineManager::stockMissingActions() re-deriving the same gap on every
     * read.
     *
     * FAILS OPEN with null; each caller decides what an unanswerable count means
     * for it.
     *
     * @return array{free:int,held:int}|null
     */
    public static function stockCounts($pdo, $componentType, $componentUuid)
    {
        // The table name is interpolated, so the type may only ever come from
        // the whitelist — the same one validateShape() checks payloads against.
        if (!in_array($componentType, WorkflowConfig::getValidComponentTypes(), true)
            || (string)$componentUuid === '') {
            return null;
        }

        try {
            $stmt = $pdo->prepare(
                "SELECT COUNT(*) AS total,
                        SUM(CASE WHEN Status = 1 AND (ServerUUID IS NULL OR ServerUUID = '')
                                 THEN 1 ELSE 0 END) AS free
                   FROM `" . $componentType . "inventory`
                  WHERE UUID = ?");
            $stmt->execute([(string)$componentUuid]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row === false) {
                return null;
            }

            $total = (int)$row['total'];
            $free  = (int)$row['free'];
            return ['free' => $free, 'held' => max(0, $total - $free)];
        } catch (Exception $e) {
            error_log('RequestActionExecutor::stockCounts error: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Which model an action wanted, when the answer was "none of it is in stock".
     *
     * A REPLACE names two models, and only the incoming one can be missing from
     * inventory -- the outgoing one is missing from the CONFIGURATION, which is a
     * different errorType and never reaches here.
     *
     * The serial number is carried through because a requester who typed one was
     * naming a specific unit, and the record they are about to raise should be
     * for that unit rather than an unlabelled one.
     *
     * @return array{reason:string, component_type:string, component_uuid:string, serial_number:?string, inventory_id:?int}
     */
    public static function stockGap($actionType, array $payload)
    {
        $uuidKey = $actionType === 'server.component.replace' ? 'new_component_uuid' : 'component_uuid';
        $unitKey = $actionType === 'server.component.replace' ? 'new_inventory_id' : 'inventory_id';

        return [
            'reason'          => 'stock_missing',
            'component_type'  => isset($payload['component_type']) ? (string)$payload['component_type'] : '',
            'component_uuid'  => isset($payload[$uuidKey]) ? (string)$payload[$uuidKey] : '',
            'serial_number'   => isset($payload['serial_number']) && $payload['serial_number'] !== ''
                ? (string)$payload['serial_number']
                : null,
            'inventory_id'    => !empty($payload[$unitKey]) ? (int)$payload[$unitKey] : null,
        ];
    }

    /**
     * Perform one action.
     *
     * @param string $actionType
     * @param array  $payload
     * @param int    $subjectUserId the REQUESTER. The work is done on their
     *               behalf and anything created belongs to them — mirroring the
     *               retired grant effect, whose recipient was always
     *               tickets.created_by and never anything from the request body.
     * @param int    $approverId    recorded for audit; never the owner.
     * @param int|null $ticketId    the request this action belongs to, threaded
     *               through so an action that keeps its own history (currently
     *               server.relocate -> server_movements.ticket_id) can say which
     *               request authorised it. Deliberately a PARAMETER and not a
     *               payload key: the payload is client-supplied, and a request
     *               must not be able to name a different request as its own
     *               authority.
     * @return array ['success' => bool, 'errors' => string[], 'result' => array|null]
     */
    public function execute($actionType, array $payload, $subjectUserId, $approverId, $ticketId = null)
    {
        $errors = $this->validateShape($actionType, $payload);
        if (!empty($errors)) {
            return ['success' => false, 'errors' => $errors, 'result' => null];
        }

        // THE LOCATION GATE. Fitting a part into a server that is at another
        // site is not something an approval may do: the install would re-stamp
        // the part with the server's address, producing a record of hardware in
        // a rack nobody carried it to. Checked HERE and not in preflight()
        // because at submit time the mismatch is the EXPECTED state -- refusing
        // there would make the Hardware Handover that fixes it unreachable.
        //
        // Returns a plain failure, so completeStage() rolls the whole approval
        // back exactly as it does for a rack overlap refusal.
        $gate = $this->locationGate($actionType, $payload);
        if ($gate !== null) {
            return $gate;
        }

        try {
            switch ($actionType) {
                case 'server.component.add':
                case 'server.component.remove':
                case 'server.component.replace':
                case 'server.config.transition':
                    return $this->runCommand($actionType, $payload, $subjectUserId);

                case 'server.config.create':
                    return $this->createConfiguration($payload, $subjectUserId, $ticketId);

                case 'server.config.update':
                    return $this->updateConfiguration($payload, $subjectUserId, $ticketId);

                case 'server.relocate':
                    return $this->relocateServer($payload, $subjectUserId, $ticketId);

                case 'inventory.component.add':
                    return $this->addInventoryComponent($payload, $subjectUserId);

                case 'inventory.component.edit':
                    return $this->editInventoryComponent($payload, $subjectUserId);

                case 'inventory.component.relocate':
                    return $this->relocateComponent($payload, $subjectUserId, $ticketId);

                case 'inventory.device.rack':
                    return $this->rackDevice($payload, $subjectUserId, $ticketId);

                case 'inventory.device.unrack':
                    return $this->unrackDevice($payload, $subjectUserId, $ticketId);
            }

            // Unreachable: validateShape() rejects anything unknown.
            return ['success' => false, 'errors' => ["Unsupported action '$actionType'"], 'result' => null];
        } catch (CommandFailed $e) {
            // The engine's own refusal — surface it verbatim. It is the most
            // useful thing an approver can be told, and it names the real cause
            // (component_unavailable, validation_blocked, revision_mismatch, …).
            return [
                'success' => false,
                'errors'  => [$e->getMessage()],
                'result'  => ['error_code' => $e->errorType, 'message' => $e->getMessage()],
            ];
        } catch (Exception $e) {
            error_log("RequestActionExecutor::execute($actionType) error: " . $e->getMessage());
            return [
                'success' => false,
                'errors'  => ['Could not perform this action.'],
                'result'  => ['error_code' => 'executor_exception', 'message' => 'Could not perform this action.'],
            ];
        }
    }

    /**
     * Re-derive a request's display-only names from the ids beside them.
     *
     * The approver reads a summary built from these names, but the approval acts
     * on the ids. Left as the client sent them, a name can disagree with its id,
     * and the approver signs off on a site, rack or unit the work does not go to.
     * Called once at submit, so the stored payload is what the approver sees.
     * A name the database cannot back up is dropped, and the summary falls back
     * to the id, which is what gets acted on.
     *
     * @return array the payload with its display-only names replaced
     */
    public function stampDisplayNames($actionType, array $payload)
    {
        $display = [];
        $names = [];

        switch ($actionType) {
            case 'server.config.create':
            case 'server.relocate':
                $display = ['location_name', 'rack_name', 'enclosure_name'];
                $names = [
                    'location_name'  => $this->nameFor('SELECT name FROM locations WHERE location_uuid = ? LIMIT 1', $payload, 'location_uuid'),
                    'rack_name'      => $this->nameFor('SELECT name FROM racks WHERE rack_uuid = ? LIMIT 1', $payload, 'rack_uuid'),
                    'enclosure_name' => $this->nameFor('SELECT name FROM rack_enclosures WHERE enclosure_uuid = ? LIMIT 1', $payload, 'enclosure_uuid'),
                ];
                break;

            case 'inventory.component.relocate':
                // Nothing in the payload identifies the unit's current site or its
                // serial, so those names are dropped and the summary uses the id.
                $display = ['component_name', 'serial_number', 'from_location_name', 'to_location_name'];
                $names = [
                    'to_location_name' => $this->nameFor('SELECT name FROM locations WHERE location_uuid = ? LIMIT 1', $payload, 'location_uuid'),
                ];
                break;

            case 'inventory.device.rack':
                $display = ['device_name', 'serial_number', 'location_name', 'rack_name'];
                $names = [
                    'location_name' => $this->nameFor('SELECT l.name FROM racks r JOIN locations l ON l.location_uuid = r.location_uuid WHERE r.rack_uuid = ? LIMIT 1', $payload, 'rack_uuid'),
                    'rack_name'     => $this->nameFor('SELECT name FROM racks WHERE rack_uuid = ? LIMIT 1', $payload, 'rack_uuid'),
                ];
                break;

            case 'inventory.device.unrack':
                // A device is removed from the rack it is in now, so the name comes
                // from its placement rather than from the payload.
                $display = ['device_name', 'serial_number', 'rack_name'];
                $names = [
                    'rack_name' => $this->nameFor('SELECT r.name FROM rack_network_devices rn JOIN racks r ON r.rack_uuid = rn.rack_uuid WHERE rn.inventory_id = ? LIMIT 1', $payload, 'inventory_id'),
                ];
                break;

            default:
                return $payload;
        }

        foreach ($display as $key) {
            unset($payload[$key]);
        }
        foreach ($names as $key => $name) {
            if ($name !== null) {
                $payload[$key] = $name;
            }
        }
        return $payload;
    }

    /**
     * The name a single-row lookup finds for $payload[$key], or null when the
     * payload has no id or the id matches nothing.
     */
    private function nameFor($sql, array $payload, $key)
    {
        if (empty($payload[$key])) {
            return null;
        }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$payload[$key]]);
        $name = $stmt->fetchColumn();
        return ($name === false || $name === null || $name === '') ? null : (string)$name;
    }

    // ---------------------------------------------------------------- validation

    /**
     * Fail closed on anything unrecognised: an unknown action type, a missing
     * required key, or a key the action does not declare. A request that
     * promises to do something and quietly does something else is the failure
     * mode this whole class exists to avoid.
     *
     * @return string[] errors; empty when the payload is well formed
     */
    private function validateShape($actionType, array $payload)
    {
        $spec = self::describe($actionType);
        if ($spec === null) {
            return ["Unknown action type '$actionType'"];
        }

        $errors = [];
        foreach ($spec['required'] as $key) {
            if (!array_key_exists($key, $payload) || $payload[$key] === '' || $payload[$key] === null) {
                $errors[] = "$actionType: '$key' is required";
            }
        }

        $allowed = array_merge($spec['required'], $spec['optional']);
        foreach (array_keys($payload) as $key) {
            if (!in_array($key, $allowed, true)) {
                $errors[] = "$actionType: unexpected parameter '$key'";
            }
        }
        if (!empty($errors)) {
            return $errors;
        }

        $types = WorkflowConfig::getValidComponentTypes();
        if (isset($payload['component_type']) && !in_array($payload['component_type'], $types, true)) {
            $errors[] = "Unknown component type '{$payload['component_type']}'";
        }

        foreach (['config_uuid', 'component_uuid', 'old_component_uuid', 'new_component_uuid'] as $key) {
            if (!empty($payload[$key]) && strpos((string)$payload[$key], 'onboard-') === 0) {
                $errors[] = 'That network port is built into the system board, so it cannot be changed on its own';
            } elseif (!empty($payload[$key]) && !preg_match('/^[0-9a-fA-F-]{32,36}$/', (string)$payload[$key])) {
                $errors[] = "$key does not look like a UUID";
            }
        }

        if ($actionType === 'server.config.transition') {
            $valid = array_keys(StatusMap::CONFIG_V2_TO_LEGACY);
            if (!in_array($payload['to_status'], $valid, true)) {
                $errors[] = "Unknown target status '{$payload['to_status']}'. One of: " . implode(', ', $valid);
            }
        }

        // move() refuses a rack without a position, so it is asked for before an approval is spent.
        if ($actionType === 'server.relocate') {
            $hasBay = !empty($payload['enclosure_uuid']) && !empty($payload['slot_index']);
            if (!$hasBay && !empty($payload['rack_uuid'])
                && (!ctype_digit((string)($payload['start_u'] ?? '')) || (int)$payload['start_u'] < 1)) {
                $errors[] = 'Choose a bay or enter the start U for the rack';
            }
        }

        if ($actionType === 'server.config.update') {
            if (!is_array($payload['fields']) || empty($payload['fields'])) {
                $errors[] = 'server.config.update: fields must be a non-empty object';
            } else {
                foreach (array_keys($payload['fields']) as $field) {
                    if (!in_array($field, self::UPDATABLE_CONFIG_FIELDS, true)) {
                        $errors[] = "server.config.update cannot change '$field'"
                            . ($field === 'configuration_status'
                                ? ' — a status change is a separate action (server.config.transition)'
                                : '');
                    }
                }
                if (array_key_exists('server_name', $payload['fields'])
                    && trim((string)$payload['fields']['server_name']) === '') {
                    $errors[] = 'Server name cannot be empty';
                }
            }
        }

        if (in_array($actionType, ['inventory.component.add', 'inventory.component.edit'], true)) {
            if (!is_array($payload['data']) || empty($payload['data'])) {
                $errors[] = "$actionType: data must be a non-empty object";
            }
        }

        if ($actionType === 'inventory.component.edit' && !ctype_digit((string)$payload['inventory_id'])) {
            $errors[] = 'inventory_id must be numeric';
        }

        if (isset($payload['condition']) && !in_array($payload['condition'], ['available', 'failed'], true)) {
            $errors[] = "condition must be 'available' or 'failed'";
        }

        $unitIdKeys = [
            'server.component.add'     => ['inventory_id'],
            'server.component.remove'  => ['inventory_id'],
            'server.component.replace' => ['old_inventory_id', 'new_inventory_id'],
        ];
        foreach ($unitIdKeys[$actionType] ?? [] as $idKey) {
            if (isset($payload[$idKey]) && $payload[$idKey] !== ''
                && !ctype_digit((string)$payload[$idKey])) {
                $errors[] = "$idKey must be numeric -- it names one physical unit, not a model";
            }
        }

        if ($actionType === 'inventory.device.rack' || $actionType === 'inventory.device.unrack') {
            if (!ctype_digit((string)$payload['inventory_id'])) {
                $errors[] = 'inventory_id must be numeric -- a device request names one physical unit, not a model';
            }
        }
        if ($actionType === 'inventory.device.rack') {
            if (!preg_match('/^[0-9a-fA-F-]{32,36}$/', (string)$payload['rack_uuid'])) {
                $errors[] = 'rack_uuid does not look like a UUID';
            }
            if (!ctype_digit((string)$payload['start_u']) || (int)$payload['start_u'] < 1) {
                $errors[] = 'start_u must be a whole number, 1 or greater';
            }
        }

        if ($actionType === 'inventory.component.relocate') {
            if (!ctype_digit((string)$payload['inventory_id'])) {
                $errors[] = 'inventory_id must be numeric -- a handover names one physical unit, not a model';
            }
            if (!preg_match('/^[0-9a-fA-F-]{32,36}$/', (string)$payload['location_uuid'])) {
                $errors[] = 'location_uuid does not look like a UUID';
            }
            if (isset($payload['handover_user_id']) && $payload['handover_user_id'] !== ''
                && !ctype_digit((string)$payload['handover_user_id'])) {
                $errors[] = 'handover_user_id must be numeric';
            }
        }

        return $errors;
    }

    // ---------------------------------------------------------------- commands

    /**
     * Build the command for a command-backed action, or null when the action is
     * not command-backed. $actor is threaded through so that dryRun() and
     * execute() build the identical object.
     *
     * @return BaseCommand|null
     */
    private function buildCommand($actionType, array $payload, $actor)
    {
        switch ($actionType) {
            case 'server.component.add':
                return new AddComponentCommand(
                    $this->pdo,
                    $payload['config_uuid'],
                    $payload['component_type'],
                    $payload['component_uuid'],
                    $this->addOptions($payload),
                    $actor
                );

            case 'server.component.remove':
                return new RemoveComponentCommand(
                    $this->pdo,
                    $payload['config_uuid'],
                    $payload['component_type'],
                    $payload['component_uuid'],
                    $this->optionalString($payload, 'serial_number'),
                    !empty($payload['cascade']),
                    $actor,
                    null,
                    $this->optionalInt($payload, 'inventory_id'),
                    true,
                    ($payload['condition'] ?? '') === 'failed',
                    (string)($payload['reason'] ?? '')
                );

            case 'server.component.replace':
                return new ReplaceComponentCommand(
                    $this->pdo,
                    $payload['config_uuid'],
                    $payload['component_type'],
                    $payload['old_component_uuid'],
                    $this->optionalString($payload, 'old_serial_number'),
                    $payload['new_component_uuid'],
                    $this->addOptions($payload) + [
                        'old_failed' => ($payload['condition'] ?? '') === 'failed',
                        'old_reason' => (string)($payload['reason'] ?? ''),
                    ],
                    $actor,
                    null,
                    $this->optionalInt($payload, 'old_inventory_id'),
                    true
                );

            case 'server.config.transition':
                // systemAuthorized: the requester does not hold the edge's
                // permission and is never given it -- that is the whole design.
                // The command still refuses an ILLEGAL edge, which is the part
                // the request form promises the requester.
                //
                // It matters in BOTH directions this method is called: preflight
                // passes actor 0 (nobody, so every edge would be denied at submit
                // time) and execute passes the REQUESTER (denied again, at
                // approval). Without this flag the action could neither be raised
                // nor approved.
                return new TransitionStatusCommand(
                    $this->pdo,
                    $payload['config_uuid'],
                    $payload['to_status'],
                    // The requester's own "Why", or nothing. It used to default
                    // to a house string, which the notes write then stamped over
                    // whatever the server's notes column already held.
                    (string)(isset($payload['notes']) ? $payload['notes'] : ''),
                    (int)$actor,
                    null,
                    true
                );
        }
        return null;
    }

    private function optionalString(array $payload, $key)
    {
        return (isset($payload[$key]) && $payload[$key] !== '') ? (string)$payload[$key] : null;
    }

    /** An optional numeric identifier, or null. Shape is checked by validateShape(). */
    private function optionalInt(array $payload, $key)
    {
        return (isset($payload[$key]) && $payload[$key] !== '') ? (int)$payload[$key] : null;
    }

    /** The ServerBuilder options vocabulary, built from whatever the payload carries. */
    private function addOptions(array $payload)
    {
        $options = [];
        foreach (['serial_number', 'inventory_id', 'new_inventory_id', 'slot_position', 'parent_nic_uuid', 'port_index', 'notes'] as $key) {
            if (isset($payload[$key]) && $payload[$key] !== '') {
                $options[$key] = $payload[$key];
            }
        }
        return $options;
    }

    private function runCommand($actionType, array $payload, $subjectUserId)
    {
        $command = $this->buildCommand($actionType, $payload, $subjectUserId);
        $result = $command->execute();

        return [
            'success' => true,
            'errors'  => [],
            'result'  => [
                'action'      => $actionType,
                'config_uuid' => $payload['config_uuid'],
                'revision'    => $result->revision,
            ],
        ];
    }

    private function verdictSummary($verdict)
    {
        $messages = [];
        foreach ($verdict->failures() as $failure) {
            $messages[] = method_exists($failure, 'message') ? $failure->message() : (string)$failure;
        }
        return !empty($messages) ? implode('; ', array_slice($messages, 0, 3)) : 'validation failed';
    }

    // ---------------------------------------------------------------- servers

    private function createConfiguration(array $payload, $subjectUserId, $ticketId = null)
    {
        // Straight through to ServerCreationService, the same call the Create
        // Server form makes. An approved request now creates a server on exactly
        // the terms a direct create does: a physical build names its site, its
        // rack and U (or its enclosure bay) and its serial, or it is refused.
        //
        // It used to create an UNRACKED server and leave placement to a separate
        // rack-assign-server call the requester cannot make, so an approved "new
        // server" arrived nowhere and stayed there.
        //
        // The service is a NEW file, so it is never hard-required: a missing one
        // must refuse the approval rather than fall back to creating an unplaced
        // server, which is the exact outcome this replaces.
        if (!class_exists('ServerCreationService')) {
            $servicePath = __DIR__ . '/../server/ServerCreationService.php';
            if (is_readable($servicePath)) {
                require_once($servicePath);
            }
        }
        if (!class_exists('ServerCreationService')) {
            return [
                'success' => false,
                'errors'  => ['Server creation is temporarily unavailable while the server finishes updating'],
                'result'  => ['error_code' => 'service_unavailable'],
            ];
        }

        $builder = new ServerBuilder($this->pdo);

        $input = ['server_name' => trim((string)$payload['server_name'])];
        foreach (['description', 'is_virtual', 'is_sandbox', 'serial_number', 'location_uuid',
                  'rack_uuid', 'start_u', 'u_height', 'enclosure_uuid', 'slot_index'] as $key) {
            if (isset($payload[$key]) && $payload[$key] !== '') {
                $input[$key] = $payload[$key];
            }
        }

        // created_by is the REQUESTER: the build is theirs, and
        // userCanActOnConfig() lets an owner act on their own configuration —
        // which is what makes an approved "new server" actually usable to them.
        //
        // RETURN CONTRACT (F-05, fixed 2026-09-13). The old code called
        // ServerBuilder::createConfiguration() and read its plain STRING return
        // as an array -- `empty($result['success'])` on a string is true on
        // PHP 8, so the failure branch was taken every single time and
        // PipelineManager rolled the approval back; on PHP 7.4 the same
        // expression yields $str[0] and would have stored a one-character
        // config_uuid. Either way, creating a server through an approved Request
        // had never once worked. The service returns move()'s explicit
        // success/code/message shape, which has no such ambiguity.
        //
        // Runs inside completeStage()'s open transaction; the service joins it
        // rather than opening its own, so a refused placement rolls the whole
        // approval back with it.
        $result = ServerCreationService::create($this->pdo, $builder, $input, [
            'user_id'   => $subjectUserId,
            'ticket_id' => $ticketId,
            'reason'    => 'Server created by approved request',
        ]);

        if (!$result['success']) {
            return [
                'success' => false,
                'errors'  => [$result['message']],
                'result'  => ['error_code' => 'creation_refused', 'message' => $result['message']],
            ];
        }

        return [
            'success' => true,
            'errors'  => [],
            'result'  => [
                'action'       => 'server.config.create',
                'config_uuid'  => $result['data']['config_uuid'],
                'server_name'  => $result['data']['server_name'],
                'owner'        => (int)$subjectUserId,
                'address_text' => isset($result['data']['address_text']) ? $result['data']['address_text'] : null,
                'placed'       => $result['data']['placed'],
            ],
        ];
    }

    /**
     * Attribute-only update, guarded the way handleUpdateConfiguration() guards
     * it: a finalized build is not editable through this door.
     */
    /**
     * Perform an approved relocation.
     *
     * Straight through to ServerRelocation::move(), the same call the "Move
     * server" dialog and Rack View make. Nothing about the move is
     * re-implemented here -- if it were, an approved request could put a server
     * somewhere the button would have refused, which is the exact class of
     * divergence that left components behind on a move in the first place.
     *
     * Runs inside completeStage()'s open transaction. move() notices that
     * (inTransaction) and does NOT open its own, so a refusal returns
     * success=false and the approval rolls back with it -- placement,
     * propagation and movement row together. An approval can never leave a
     * server half-moved.
     *
     * ticket_id is threaded through so the movement row records which request
     * authorised it, and $subjectUserId (the REQUESTER, not the approver)
     * becomes moved_by: the work is done on their behalf, matching every other
     * action here.
     */
    private function relocateServer(array $payload, $subjectUserId, $ticketId = null)
    {
        $result = ServerRelocation::move(
            $this->pdo,
            $payload['config_uuid'],
            [
                'location_uuid'  => $payload['location_uuid'],
                'rack_uuid'      => isset($payload['rack_uuid']) ? $payload['rack_uuid'] : null,
                'start_u'        => isset($payload['start_u'])   ? $payload['start_u']   : null,
                // A bay destination. move() prefers this over rack_uuid/start_u
                // and takes the rack and U range from the enclosure itself.
                'enclosure_uuid' => isset($payload['enclosure_uuid']) ? $payload['enclosure_uuid'] : null,
                'slot_index'     => isset($payload['slot_index'])     ? $payload['slot_index']     : null,
            ],
            [
                'user_id'   => $subjectUserId,
                'reason'    => isset($payload['reason']) ? $payload['reason'] : null,
                'ticket_id' => $ticketId,
            ]
        );

        if (!$result['success']) {
            return [
                'success' => false,
                'errors'  => [$result['message']],
                'result'  => ['error_code' => 'relocation_refused', 'message' => $result['message']],
            ];
        }

        $to = isset($result['data']['to']) ? $result['data']['to'] : [];

        return [
            'success' => true,
            'errors'  => [],
            'result'  => [
                'action'             => 'server.relocate',
                'config_uuid'        => $payload['config_uuid'],
                'location_name'      => isset($to['location_name']) ? $to['location_name'] : null,
                'rack_name'          => isset($to['rack_name'])     ? $to['rack_name']     : null,
                'start_u'            => isset($to['start_u'])       ? $to['start_u']       : null,
                'enclosure_uuid'     => isset($to['enclosure_uuid']) ? $to['enclosure_uuid'] : null,
                'slot_index'         => isset($to['slot_index'])     ? $to['slot_index']     : null,
                'components_updated' => $result['data']['components_updated'],
                'message'            => $result['message'],
            ],
        ];
    }

    /**
     * Refuse an install whose part is demonstrably at another site.
     *
     * Applies to server.component.add and server.component.replace only -- the
     * two actions that put hardware INTO a machine. Removals, status changes,
     * config edits and every inventory-only action are untouched: they either
     * take hardware out (where the site cannot conflict) or never touch a server
     * at all. That is the "servers only" boundary the feature was asked for.
     *
     * THREE-VALUED, AND ONLY ONE VALUE BLOCKS. checkComponentForConfig() returns
     * match === null whenever it cannot tell -- the location seeders have not
     * been run, the server has no location, the part has none. Unknown is not a
     * mismatch, and blocking on it would break every existing request the day
     * this deploys.
     *
     * @return array|null null = proceed. An array is a refusal, in execute()'s
     *                    own return shape.
     */
    private function locationGate($actionType, array $payload)
    {
        if ($actionType !== 'server.component.add' && $actionType !== 'server.component.replace') {
            return null;
        }

        // A replace is judged on the part going IN. The part coming out is
        // leaving anyway, and wherever it came from it is physically present in
        // that server right now.
        $componentUuid = ($actionType === 'server.component.replace')
            ? (isset($payload['new_component_uuid']) ? $payload['new_component_uuid'] : null)
            : (isset($payload['component_uuid']) ? $payload['component_uuid'] : null);

        if (empty($componentUuid) || empty($payload['config_uuid']) || empty($payload['component_type'])) {
            return null;   // validateShape() has already spoken
        }

        try {
            $check = LocationResolver::checkComponentForConfig(
                $this->pdo,
                $payload['config_uuid'],
                $payload['component_type'],
                $componentUuid,
                isset($payload['serial_number']) ? $payload['serial_number'] : null,
                self::stockGap($actionType, $payload)['inventory_id']
            );
        } catch (Throwable $e) {
            // A resolver failure must not block an approval. Logged loudly.
            error_log('RequestActionExecutor::locationGate error: ' . $e->getMessage());
            return null;
        }

        if (empty($check['supported']) || $check['match'] !== false) {
            return null;
        }

        $serverWhere = !empty($check['server']['location_name'])
            ? $check['server']['location_name']
            : 'another location';

        $partWhere = null;
        foreach ($check['units_elsewhere'] as $u) {
            if (!empty($u['location_name'])) {
                $partWhere = $u['location_name'];
                break;
            }
        }

        $message = 'This component is at ' . ($partWhere ?: 'a different site')
            . ', and the server is at ' . $serverWhere . '. '
            . 'Raise a Hardware Handover request to move the part first -- this request stays '
            . 'frozen until that one is complete. Nothing has been changed.';

        return [
            'success' => false,
            'errors'  => [$message],
            'result'  => [
                'error_code'      => 'location_mismatch',
                'message'         => $message,
                'server_location' => isset($check['server']['location_name']) ? $check['server']['location_name'] : null,
                'units_elsewhere' => $check['units_elsewhere'],
            ],
        ];
    }

    /**
     * Perform a component handover -- the child request an approver signs off so
     * a part can reach the server that needs it.
     *
     * Delegates to ComponentRelocation::move(), the single door for a
     * component-level move, for the same reason relocateServer() delegates to
     * ServerRelocation: a second implementation would let an approved request do
     * something the direct path would have refused.
     *
     * Runs inside completeStage()'s open transaction. move() notices that and
     * does not open its own, so a refusal ("it has been installed since this was
     * raised") returns success=false and the approval rolls back with it --
     * inventory write and movement row together.
     *
     * $subjectUserId (the REQUESTER, not the approver) becomes moved_by, matching
     * every other action here. handover_user_id is a different person entirely:
     * whoever is carrying the hardware.
     */
    private function relocateComponent(array $payload, $subjectUserId, $ticketId = null)
    {
        $target = ['location_uuid' => $payload['location_uuid']];
        // Only forwarded when the request actually said something about the
        // shelf -- ComponentRelocation keeps the existing note when the key is
        // absent, rather than blanking the only line saying where to pick it up.
        if (array_key_exists('store_location', $payload)) {
            $target['store_location'] = $payload['store_location'];
        }

        $result = ComponentRelocation::move(
            $this->pdo,
            $payload['component_type'],
            (int)$payload['inventory_id'],
            $target,
            [
                'user_id'          => $subjectUserId,
                'reason'           => isset($payload['reason']) ? $payload['reason'] : null,
                'ticket_id'        => $ticketId,
                'handover_user_id' => isset($payload['handover_user_id']) ? $payload['handover_user_id'] : null,
            ]
        );

        if (!$result['success']) {
            return [
                'success' => false,
                'errors'  => [$result['message']],
                'result'  => ['error_code' => 'handover_refused', 'message' => $result['message']],
            ];
        }

        return [
            'success' => true,
            'errors'  => [],
            'result'  => [
                'action'         => 'inventory.component.relocate',
                'component_type' => $payload['component_type'],
                'inventory_id'   => (int)$payload['inventory_id'],
                'moved'          => !empty($result['data']['moved']),
                'from'           => isset($result['data']['from']) ? $result['data']['from'] : null,
                'to'             => isset($result['data']['to'])   ? $result['data']['to']   : null,
                'message'        => $result['message'],
            ],
        ];
    }

    /**
     * Rack (or move) a network device. Delegates to RackNetworkDevice::place(), the
     * single door for a placement, for the same reason relocateServer() delegates
     * to ServerRelocation: a second implementation would let an approved request do
     * something the direct path would have refused.
     *
     * Runs inside completeStage()'s open transaction. place() notices that and does
     * not open its own, so a refusal (the U filled up since this was raised) returns
     * success=false and the approval rolls back with it. $subjectUserId -- the
     * REQUESTER -- becomes created_by / moved_by, like every other action here.
     */
    private function rackDevice(array $payload, $subjectUserId, $ticketId = null)
    {
        if (!class_exists('RackNetworkDevice', false)) {
            return [
                'success' => false,
                'errors'  => ['Network device placement is not available yet.'],
                'result'  => ['error_code' => 'device_placement_unavailable', 'message' => 'Network device placement is not available yet.'],
            ];
        }

        $result = RackNetworkDevice::place(
            $this->pdo,
            (int)$payload['inventory_id'],
            $payload['rack_uuid'],
            (int)$payload['start_u'],
            [
                'user_id'   => $subjectUserId,
                'reason'    => isset($payload['reason']) ? $payload['reason'] : null,
                'ticket_id' => $ticketId,
            ]
        );

        if (!$result['success']) {
            return [
                'success' => false,
                'errors'  => [$result['message']],
                'result'  => ['error_code' => 'device_rack_refused', 'message' => $result['message']],
            ];
        }

        return [
            'success' => true,
            'errors'  => [],
            'result'  => [
                'action'       => 'inventory.device.rack',
                'inventory_id' => (int)$payload['inventory_id'],
                'moved'        => !empty($result['data']['moved']),
                'from'         => isset($result['data']['from']) ? $result['data']['from'] : null,
                'to'           => isset($result['data']['to'])   ? $result['data']['to']   : null,
                'message'      => $result['message'],
            ],
        ];
    }

    /**
     * Take a network device out of its rack, via RackNetworkDevice::unrack().
     */
    private function unrackDevice(array $payload, $subjectUserId, $ticketId = null)
    {
        if (!class_exists('RackNetworkDevice', false)) {
            return [
                'success' => false,
                'errors'  => ['Network device placement is not available yet.'],
                'result'  => ['error_code' => 'device_placement_unavailable', 'message' => 'Network device placement is not available yet.'],
            ];
        }

        $ctx = [
            'user_id'   => $subjectUserId,
            'reason'    => isset($payload['reason']) ? $payload['reason'] : null,
            'ticket_id' => $ticketId,
        ];
        // Only forwarded when the request said something about the shelf, so an
        // omitted field never blanks the note saying where the unit is kept.
        if (array_key_exists('store_location', $payload)) {
            $ctx['store_location'] = $payload['store_location'];
        }

        $result = RackNetworkDevice::unrack($this->pdo, (int)$payload['inventory_id'], $ctx);

        if (!$result['success']) {
            return [
                'success' => false,
                'errors'  => [$result['message']],
                'result'  => ['error_code' => 'device_unrack_refused', 'message' => $result['message']],
            ];
        }

        return [
            'success' => true,
            'errors'  => [],
            'result'  => [
                'action'       => 'inventory.device.unrack',
                'inventory_id' => (int)$payload['inventory_id'],
                'from'         => isset($result['data']['from']) ? $result['data']['from'] : null,
                'message'      => $result['message'],
            ],
        ];
    }

    /**
     * Where a location change on a details request sends the server. The form sends the site's
     * name; the site itself, and every part inside, has to change with it.
     *
     * @return array [] when there is nothing to move, ['location_uuid' => …], or ['error' => …]
     */
    private function locationTarget(array $payload)
    {
        if (!array_key_exists('location', $payload['fields'])) {
            return [];
        }
        $name = trim((string)$payload['fields']['location']);
        $stmt = $this->pdo->prepare('SELECT location_uuid FROM locations WHERE name = ? AND is_active = 1 LIMIT 1');
        $stmt->execute([$name]);
        $uuid = $stmt->fetchColumn();
        if (!$uuid) {
            return ['error' => "The location '$name' does not exist or is retired. Choose one from the list."];
        }
        $now = LocationResolver::resolveForConfig($this->pdo, $payload['config_uuid']);
        if ($now !== null && $now['location_uuid'] === $uuid) {
            return [];
        }
        if ($now !== null && $now['is_racked']) {
            return ['error' => 'This server is in a rack, so its location is the rack\'s. Raise a Move server request instead.'];
        }
        return ['location_uuid' => $uuid];
    }

    private function updateConfiguration(array $payload, $subjectUserId, $ticketId)
    {
        $stmt = $this->pdo->prepare(
            'SELECT config_uuid, configuration_status FROM server_configurations WHERE config_uuid = ? FOR UPDATE'
        );
        $stmt->execute([$payload['config_uuid']]);
        $config = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$config) {
            return ['success' => false, 'errors' => ['Server configuration not found'], 'result' => null];
        }
        if ((int)$config['configuration_status'] === 3) {
            return [
                'success' => false,
                'errors'  => ['That configuration is finalized, so its details cannot be changed'],
                'result'  => null,
            ];
        }

        // ServerRelocation writes the location: the site, its name, the parts and the history.
        $target = $this->locationTarget($payload);
        if (isset($target['error'])) {
            return ['success' => false, 'errors' => [$target['error']], 'result' => null];
        }
        $changed = [];
        if ($target) {
            $moved = ServerRelocation::move($this->pdo, $payload['config_uuid'], $target,
                ['user_id' => $subjectUserId, 'ticket_id' => $ticketId, 'reason' => 'Location changed by a details request']);
            if (!$moved['success']) {
                return ['success' => false, 'errors' => [$moved['message']], 'result' => null];
            }
            $changed[] = 'location';
        }

        $sets = [];
        $params = [];
        foreach (array_diff(self::UPDATABLE_CONFIG_FIELDS, ['location']) as $field) {
            if (array_key_exists($field, $payload['fields'])) {
                $sets[] = "`$field` = ?";
                $params[] = trim((string)$payload['fields'][$field]);
                $changed[] = $field;
            }
        }
        if (empty($sets) && !array_key_exists('location', $payload['fields'])) {
            return ['success' => false, 'errors' => ['Nothing to update'], 'result' => null];
        }

        if ($sets) {
            $params[] = $payload['config_uuid'];
            $this->pdo->prepare(
                'UPDATE server_configurations SET ' . implode(', ', $sets) . ', updated_at = NOW() WHERE config_uuid = ?'
            )->execute($params);
        }

        return [
            'success' => true,
            'errors'  => [],
            'result'  => [
                'action'      => 'server.config.update',
                'config_uuid' => $payload['config_uuid'],
                'fields'      => $changed,
            ],
        ];
    }

    // ---------------------------------------------------------------- inventory

    /**
     * BaseFunctions is loaded by api.php before any handler runs, so these use
     * function_exists() rather than require — requiring it here would drag in
     * JWTHelper::init(), which throws when JWT_SECRET is unset. That is the same
     * guard PipelineManager already applies around userHasRole().
     */
    private function addInventoryComponent(array $payload, $subjectUserId)
    {
        if (!function_exists('addComponent')) {
            error_log('RequestActionExecutor: addComponent() unavailable');
            return ['success' => false, 'errors' => ['Inventory functions are unavailable'], 'result' => null];
        }

        // UUID validation against the ims-data JSON happens inside addComponent()
        // and is never bypassed — including here. Neither is the client-editable
        // column allowlist [H-03/F-10]: an approved request is a request from a
        // person, so a payload naming ServerUUID or Status=2 is refused here for
        // the same reason the direct endpoint refuses it. Its InvalidArgument
        // message is our own text and is safe to show the approver.
        try {
            $result = addComponent($this->pdo, $payload['component_type'], $payload['data'], $subjectUserId);
        } catch (InvalidArgumentException $e) {
            return ['success' => false, 'errors' => [$e->getMessage()], 'result' => self::requestDataRejected($e)];
        }

        if (empty($result) || empty($result['id'])) {
            $message = (is_array($result) && !empty($result['message']))
                ? $result['message']
                : 'Could not add the component to inventory';
            return ['success' => false, 'errors' => [$message], 'result' => null];
        }

        return [
            'success' => true,
            'errors'  => [],
            'result'  => [
                'action'         => 'inventory.component.add',
                'component_type' => $payload['component_type'],
                'inventory_id'   => $result['id'],
                'asset_tag'      => isset($result['asset_tag']) ? $result['asset_tag'] : null,
                'uuid'           => isset($result['uuid']) ? $result['uuid'] : null,
            ],
        ];
    }

    /**
     * The result of an inventory write refused for what the REQUEST says — a
     * serial another unit already holds, no location, a field the client may not
     * set. Approving again sends the same payload and fails the same way, so the
     * code lets the approver's banner say "reject it" instead of "try again"
     * (role QA 2026-10-10, QA-17). The rows are rolled back either way; this only
     * travels out in the response and the execution_failed history entry.
     */
    private static function requestDataRejected(InvalidArgumentException $e)
    {
        return ['error_code' => 'request_data_rejected', 'message' => $e->getMessage()];
    }

    /**
     * Is there still a row to correct?
     *
     * updateComponent() reports success on an UPDATE that matched nothing, so
     * without this an edit naming a deleted (or simply wrong) id would be marked
     * executed and the approver told the correction had been applied. Asked at
     * preflight AND at execution because the two are days apart: the row can be
     * deleted in between.
     *
     * FAILS CLOSED. An unreadable table is not a licence to claim the edit
     * worked.
     */
    private function inventoryRecordExists($componentType, $inventoryId)
    {
        // The same whitelist validateShape() checks the payload against — the
        // table name is interpolated, so it may only ever come from this list.
        if (!in_array($componentType, WorkflowConfig::getValidComponentTypes(), true)
            || (int)$inventoryId <= 0) {
            return false;
        }

        try {
            $stmt = $this->pdo->prepare(
                "SELECT 1 FROM `" . $componentType . "inventory` WHERE ID = ? LIMIT 1");
            $stmt->execute([(int)$inventoryId]);
            return $stmt->fetchColumn() !== false;
        } catch (Exception $e) {
            error_log('RequestActionExecutor::inventoryRecordExists error: ' . $e->getMessage());
            return false;
        }
    }

    private function editInventoryComponent(array $payload, $subjectUserId)
    {
        if (!function_exists('updateComponent')) {
            error_log('RequestActionExecutor: updateComponent() unavailable');
            return ['success' => false, 'errors' => ['Inventory functions are unavailable'], 'result' => null];
        }

        if (!$this->inventoryRecordExists($payload['component_type'], $payload['inventory_id'])) {
            return [
                'success' => false,
                'errors'  => ['That inventory record no longer exists'],
                'result'  => null,
            ];
        }

        try {
            $ok = updateComponent(
                $this->pdo,
                $payload['component_type'],
                (int)$payload['inventory_id'],
                $payload['data'],
                $subjectUserId
            );
        } catch (InvalidArgumentException $e) {
            // Editable-column allowlist, the Status constraint, or a row that
            // vanished between the check above and the locked read. [H-03/F-10]
            return ['success' => false, 'errors' => [$e->getMessage()], 'result' => self::requestDataRejected($e)];
        }

        if (!$ok) {
            return ['success' => false, 'errors' => ['Could not update that inventory record'], 'result' => null];
        }

        return [
            'success' => true,
            'errors'  => [],
            'result'  => [
                'action'         => 'inventory.component.edit',
                'component_type' => $payload['component_type'],
                'inventory_id'   => (int)$payload['inventory_id'],
                'fields'         => array_keys($payload['data']),
            ],
        ];
    }
}
