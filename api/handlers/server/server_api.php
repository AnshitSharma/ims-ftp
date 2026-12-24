<?php
require_once __DIR__ . '/../../../core/config/app.php';
require_once __DIR__ . '/../../../core/helpers/BaseFunctions.php';
require_once __DIR__ . '/../../../core/models/components/ComponentSpecPaths.php';
require_once __DIR__ . '/../../../core/models/server/ServerBuilder.php';
require_once __DIR__ . '/../../../core/models/server/ServerConfiguration.php';
require_once __DIR__ . '/../../../core/models/config/ConfigReadRouter.php';
require_once __DIR__ . '/../../../core/models/compatibility/UnifiedSlotTracker.php';
require_once __DIR__ . '/../../../core/helpers/SchemaHelper.php';
require_once __DIR__ . '/../../../core/models/location/LocationResolver.php';
require_once __DIR__ . '/../../../core/models/rack/ServerRelocation.php';

header('Content-Type: application/json');

// Use authentication already performed by api.php
global $pdo, $user;
if (!$pdo) {
    require_once __DIR__ . '/../../../core/config/app.php';
}

// Initialize ServerBuilder with enhanced error handling
try {
    if (!$pdo) {
        throw new Exception("Database connection not available");
    }
    $serverBuilder = new ServerBuilder($pdo);
} catch (Exception $e) {
    error_log("Failed to initialize ServerBuilder: " . $e->getMessage());
    error_log("Stack trace: " . $e->getTraceAsString());
    send_json_response(0, 1, 500, "Server system unavailable");
}

// Shared component type to table name mapping -- the eleven buildable types, defined
// once in BaseFunctions.php (required at the top of this file). The four helpers that
// read it only ever index by type, so its key order does not matter here.
$GLOBALS['_serverComponentTableMap'] = getBuildableComponentTables();

// $action is ALWAYS the bare operation -- 'list-configs', never 'server-list-configs'.
// api.php:185 is the only thing that includes this file, and it sets $operation from
// explode('-', $action, 2)[1] ?? '', which is never null, so the $_POST['action']
// fallback below cannot be reached. Every case here therefore used to carry a second,
// 'server-'-prefixed label that no request could ever match; all 22 were deleted
// 2026-09-16 after proving it live: with only the prefixed label left in place,
// server-list-configs fell through to the default and returned 400.
global $operation;
$action = $operation ?? $_POST['action'] ?? '';

switch ($action) {
    case 'create-start':
        handleCreateStart($serverBuilder, $user);
        break;
    
    case 'add-component':
        handleAddComponent($serverBuilder, $user);
        break;
    
    case 'remove-component':
        handleRemoveComponent($serverBuilder, $user);
        break;

    // `replace-component` was removed 2026-09-21: no caller in either stack.
    // ReplaceComponentCommand itself STAYS — RequestActionExecutor runs it for a
    // `server.component.replace` Request step, which is the live path. Restore
    // this case if a builder UI ever wants to drive a replace directly.

    case 'transition-status':
        handleTransitionStatus($serverBuilder, $user);
        break;

    // Read-only companion to transition-status: the legal moves from where this
    // config actually stands, with this user's ACL verdict on each.
    case 'allowed-transitions':
        handleAllowedTransitions($user);
        break;

    case 'get-config':
        handleGetConfiguration($serverBuilder, $user);
        break;
    
    case 'list-configs':
        handleListConfigurations($serverBuilder, $user);
        break;

    case 'import-virtual':
        handleImportVirtual($serverBuilder, $user);
        break;

    case 'finalize-config':
        handleFinalizeConfiguration($serverBuilder, $user);
        break;
    
    case 'delete-config':
        handleDeleteConfiguration($serverBuilder, $user);
        break;
    
    case 'get-available-components':
        handleGetAvailableComponents($user);
        break;
    
    case 'validate-config':
        handleValidateConfiguration($serverBuilder, $user);
        break;
    
    case 'get-compatible':
        handleGetCompatible($serverBuilder, $user);
        break;

    // Update configuration endpoint
    case 'update-config':
        handleUpdateConfiguration($serverBuilder, $user);
        break;

    // 2026-08-26: mapped since 2026-08-23 but never implemented. Sets the
    // location of an UNRACKED server and carries its components with it.
    case 'update-location':
        handleUpdateServerLocation($user);
        break;

    case 'movements':
        handleServerMovements($user);
        break;

    // 2026-09-24: record-only public/private IPs on a server.
    case 'update-ips':
        handleUpdateServerIps($user);
        break;

    case 'search-by-serial':
        handleSearchBySerial($serverBuilder, $user);
        break;

    case 'get-logs':
        handleGetServerLogs($serverBuilder, $user);
        break;

    case 'list-platforms':
        handleListPlatforms($user);
        break;

    case 'set-platform':
        handleSetPlatform($serverBuilder, $user);
        break;

    case 'remove-platform':
        handleRemovePlatform($serverBuilder, $user);
        break;

    // The three TEMPORARY debug-* diagnostics (config-dualwrite, shadow-log,
    // deadcode) were removed 2026-08-31 with the migration scaffolding they
    // served. Each had outlived its subject: dual-write ended when U-D.3 dropped
    // the JSON columns and left config_components the sole store, nothing has
    // written reports/shadow/*.jsonl since P9 deleted ShadowRunner, and the
    // dead-code scan was a P9 deletion precondition that P9 discharged.

    default:
        send_json_response(0, 1, 400, "Invalid action specified");
}

/**
 * NEW: Update server configuration details
 * Updates all editable fields in server_configurations table except compatibility_score and validation_results
 */
/**
 * Set an UNRACKED server's location, and carry its components with it.
 *
 * `server-update-location` has been in permission_map.php since 2026-08-23 with
 * no handler behind it. This is that handler.
 *
 * A RACKED server is refused. Its location comes from its rack -- that is the
 * whole point of the hierarchy -- so letting this action write a different one
 * would create exactly the two-sources-of-truth split the location feature
 * exists to remove. Moving a racked server is rack-assign-server.
 */
function handleUpdateServerLocation($user) {
    global $pdo;

    $configUuid   = $_POST['config_uuid'] ?? '';
    $locationUuid = trim($_POST['location_uuid'] ?? '');

    if (empty($configUuid)) {
        send_json_response(0, 1, 400, "config_uuid is required");
    }

    try {
        $config = ServerConfiguration::loadByUuid($pdo, $configUuid);
        if (!$config) {
            send_json_response(0, 1, 404, "Server configuration not found");
        }
        if (!userCanActOnConfig($pdo, $config, $user['id'], 'server.edit_all')) {
            send_json_response(0, 1, 403, "Insufficient permissions to modify this configuration");
        }

        $address = LocationResolver::resolveForConfig($pdo, $configUuid);
        if ($address !== null && $address['is_racked']) {
            send_json_response(0, 1, 409,
                "This server is installed in rack \"{$address['rack_name']}\", so its location is that rack's. "
                . "Use the Move server action to put it somewhere else.");
        }

        // An empty location_uuid clears the location: a server can legitimately
        // have no recorded place (just built, not yet shipped).
        if ($locationUuid !== '') {
            $problem = LocationResolver::siteProblem($pdo, $locationUuid);
            if ($problem !== null) {
                send_json_response(0, 1, $problem['code'], $problem['message']);
            }
        }

        $componentsUpdated = applyServerLocation($pdo, $configUuid, $locationUuid !== '' ? $locationUuid : null);

        $updated = LocationResolver::resolveForConfig($pdo, $configUuid);
        $where = $updated ? LocationResolver::formatAddress($updated) : null;

        logActivity($pdo, $user['id'], 'Server location set', 'server', null,
            $config->get('server_name') . ' -> ' . ($where ?: 'no location')
            . " ({$componentsUpdated} component(s) updated)");

        $message = $where !== null ? "Location set to {$where}" : "Location cleared";
        if ($componentsUpdated > 0) {
            $message .= " \u{00B7} {$componentsUpdated} component"
                . ($componentsUpdated === 1 ? '' : 's') . ' updated';
        }

        send_json_response(1, 1, 200, $message, [
            'config_uuid'        => $configUuid,
            'address'            => $updated,
            'address_text'       => $where,
            'components_updated' => $componentsUpdated,
        ]);
    } catch (Throwable $e) {
        error_log("handleUpdateServerLocation error: " . $e->getMessage());
        send_json_response(0, 1, 500, "Failed to set the server location");
    }
}

/**
 * Write an unracked server's location and propagate it to its components.
 *
 * @return int inventory rows updated.
 */
function applyServerLocation($pdo, $configUuid, $locationUuid) {
    $ownsTransaction = !$pdo->inTransaction();
    if ($ownsTransaction) {
        $pdo->beginTransaction();
    }

    try {
        $fields = [];
        $values = [];

        if (SchemaHelper::hasColumn($pdo, 'server_configurations', 'location_uuid')) {
            $fields[] = 'location_uuid = ?';
            $values[] = $locationUuid;
        }
        $name = $locationUuid !== null ? LocationResolver::locationName($pdo, $locationUuid) : null;
        $fields[] = 'location = ?';
        $values[] = $name;

        $values[] = $configUuid;
        $stmt = $pdo->prepare("UPDATE server_configurations SET " . implode(', ', $fields)
            . " WHERE config_uuid = ?");
        $stmt->execute($values);

        $touched = LocationResolver::syncConfig($pdo, $configUuid);

        // syncConfig only writes a location it can resolve, and never blanks one
        // -- correct for a move, wrong for a deliberate clear. So the clear is
        // applied here, explicitly, where it was actually asked for.
        if ($locationUuid === null) {
            $touched = clearComponentLocations($pdo, $configUuid);
        }

        if ($ownsTransaction) {
            $pdo->commit();
        }
        return $touched;
    } catch (Throwable $e) {
        if ($ownsTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Resolve a free-text location name to a location row and propagate it.
 *
 * The bridge for callers that still send text -- the "Update Server Details"
 * request type, and any older client. Text that matches no location row is left
 * exactly as written, which is what the system did before this feature.
 *
 * @return int inventory rows updated.
 */
function applyServerLocationFromText($pdo, $configUuid, $locationText) {
    if (!SchemaHelper::hasTable($pdo, 'locations')) {
        return 0;
    }

    $locationText = trim((string)$locationText);
    if ($locationText === '') {
        return 0;
    }

    $stmt = $pdo->prepare("SELECT location_uuid FROM locations WHERE name = ? AND is_active = 1 LIMIT 1");
    $stmt->execute([$locationText]);
    $locationUuid = $stmt->fetchColumn();
    if ($locationUuid === false) {
        return 0;
    }

    // Racked servers take their location from the rack; this text change
    // must not override it.
    $address = LocationResolver::resolveForConfig($pdo, $configUuid);
    if ($address !== null && $address['is_racked']) {
        return 0;
    }

    return applyServerLocation($pdo, $configUuid, $locationUuid);
}

/**
 * Clear the location fields on every component in a config.
 *
 * Separate from LocationResolver::syncConfig() because that method will not
 * blank a location it cannot resolve -- "unknown" must never overwrite a real
 * value. An explicit clear is a different instruction and gets its own path.
 *
 * @return int rows updated.
 */
function clearComponentLocations($pdo, $configUuid) {
    $touched = 0;

    foreach (LocationResolver::COMPONENT_TYPES as $type) {
        $table = $type . 'inventory';
        if (!SchemaHelper::hasTable($pdo, $table)) {
            continue;
        }

        $sets = ['Location = NULL', 'RackPosition = NULL'];
        if (SchemaHelper::hasColumn($pdo, $table, 'location_uuid')) {
            $sets[] = 'location_uuid = NULL';
        }

        $stmt = $pdo->prepare("UPDATE `{$table}` SET " . implode(', ', $sets)
            . ", UpdatedAt = NOW() WHERE ServerUUID = ?");
        $stmt->execute([$configUuid]);
        $touched += $stmt->rowCount();
    }

    return $touched;
}

/**
 * Relocation history for one server — where it has been, when, and who moved it.
 */
function handleServerMovements($user) {
    global $pdo;

    $configUuid = $_POST['config_uuid'] ?? $_GET['config_uuid'] ?? '';
    if (empty($configUuid)) {
        send_json_response(0, 1, 400, "config_uuid is required");
    }

    try {
        $config = ServerConfiguration::loadByUuid($pdo, $configUuid);
        if (!$config) {
            send_json_response(0, 1, 404, "Server configuration not found");
        }

        // Same policy as get-config. [M-02] A movement history is a record of
        // where a machine has physically been, and who moved it — not something
        // a `server.view` holder should read about a build they cannot open.
        if (!userCanActOnConfig($pdo, $config, $user['id'], 'server.view_all')) {
            send_json_response(0, 1, 403, "Insufficient permissions to view this configuration");
        }

        $rows = ServerRelocation::history($pdo, $configUuid, $_POST['limit'] ?? 50);

        $movements = array_map(function ($m) {
            return [
                'id'                => (int)$m['id'],
                'moved_at'          => $m['moved_at'],
                'moved_by'          => $m['moved_by'] !== null ? (int)$m['moved_by'] : null,
                'moved_by_username' => $m['moved_by_username'],
                'reason'            => $m['reason'],
                'ticket_id'         => $m['ticket_id'] !== null ? (int)$m['ticket_id'] : null,
                'components_moved'  => (int)$m['components_moved'],
                // Snapshotted names, so a row still reads correctly after the
                // location it names has been renamed or deleted.
                'from' => [
                    'location_name' => $m['from_location_name'],
                    'rack_name'     => $m['from_rack_name'],
                    'floor'         => $m['from_floor'],
                    'u_text'        => LocationResolver::uText($m['from_start_u'], $m['from_u_height']),
                ],
                'to' => [
                    'location_name' => $m['to_location_name'],
                    'rack_name'     => $m['to_rack_name'],
                    'floor'         => $m['to_floor'],
                    'u_text'        => LocationResolver::uText($m['to_start_u'], $m['to_u_height']),
                ],
            ];
        }, $rows);

        $current = LocationResolver::resolveForConfig($pdo, $configUuid);

        send_json_response(1, 1, 200, "Movement history retrieved successfully", [
            'config_uuid'     => $configUuid,
            'server_name'     => $config->get('server_name'),
            'current_address' => $current,
            'current_text'    => $current ? LocationResolver::formatAddress($current) : null,
            'movements'       => $movements,
            'total'           => count($movements),
        ]);
    } catch (Throwable $e) {
        error_log("handleServerMovements error: " . $e->getMessage());
        send_json_response(0, 1, 500, "Failed to retrieve movement history");
    }
}

function handleUpdateConfiguration($serverBuilder, $user) {
    global $pdo;
    
    $configUuid = $_POST['config_uuid'] ?? '';
    
    if (empty($configUuid)) {
        send_json_response(0, 1, 400, "Configuration UUID is required");
    }
    
    try {
        // Load the configuration to verify it exists and check permissions
        $config = ServerConfiguration::loadByUuid($pdo, $configUuid);
        if (!$config) {
            send_json_response(0, 1, 404, "Server configuration not found");
        }
        
        // Check if user owns this configuration or has edit permissions
        if (!userCanActOnConfig($pdo, $config, $user['id'], 'server.edit_all')) {
            send_json_response(0, 1, 403, "Insufficient permissions to modify this configuration");
        }
        
        // Get current configuration status to prevent updates on finalized configs
        $currentStatus = $config->get('configuration_status');

        // Prevent modification of finalized configurations (status 3) unless admin.
        // The way back for everyone else is a status change, so the message names it.
        if ($currentStatus == 3 && !hasPermission($pdo, 'server.edit_finalized', $user['id'])) {
            send_json_response(0, 1, 403,
                "This configuration is finalized, so its details cannot be changed. "
                . "Move it back to a mutable status with server-transition-status first.");
        }

        // STATUS IS NOT A DETAIL (2026-08-26).
        //
        // This handler used to accept configuration_status and write it straight
        // into the column. That left status_v2 stale -- and status_v2 is what
        // StateGuard consults FIRST (STATE_MACHINE_ENABLED=enforce in production),
        // so a server's real mutability stopped matching the status anyone could
        // see, and no revision bump or config_events('transition') row was written
        // for the move either.
        //
        // StateMachine::applyConfigTransition() is the one place that writes
        // status_v2 + the mapped legacy int atomically, and it is reached through
        // server-transition-status (any edge) or server-finalize-config (into
        // finalized, which also runs full validation first). The old code already
        // refused status 3 here for exactly this class of reason -- "one door to
        // Finalized, for everyone" -- so every other edge now uses the same door.
        // RequestActionExecutor::UPDATABLE_CONFIG_FIELDS draws the seam in the
        // same place and says the same thing to a Request author.
        //
        // A no-op (the status already posted back unchanged) is still tolerated:
        // it asks for nothing, and an empty string means "field left alone", never
        // "status 0".
        $requestedStatus = (isset($_POST['configuration_status']) && trim((string)$_POST['configuration_status']) !== '')
            ? (int)$_POST['configuration_status']
            : null;
        if ($requestedStatus !== null && $requestedStatus !== (int)$currentStatus) {
            send_json_response(0, 1, 400,
                "configuration_status cannot be changed here -- a status change is a separate action. "
                . "Use server-transition-status, or server-finalize-config to finalize. Either one "
                . "validates the move against the state machine and keeps status_v2 in step.");
        }

        // rack_position is DERIVED, and accepting it here was a hole in that
        // contract: RackPlacement rewrites the column from the real rack_servers
        // placement (RackPlacement.php:9-13), so a hand-typed value survived only
        // until the next sync -- long enough to be believed, not long enough to
        // be true. Moving a server is rack-assign-server's job.
        if (isset($_POST['rack_position'])) {
            send_json_response(0, 1, 400,
                "rack_position cannot be set directly -- it is derived from the server's actual rack placement. "
                . "Use rack-assign-server to move the server, or rack-unassign-server to take it out.");
        }

        // Define updatable fields (excluding calculated, derived and lifecycle
        // fields -- configuration_status left this list when the refusal above
        // replaced it; see that comment).
        $updatableFields = [
            'server_name',
            'description',
            'location',
            'notes'
        ];

        // serial_number IS editable, unlike a derived or lifecycle field: it is
        // typed in by a person off the hardware, and typed values get mistyped.
        // Correcting one is an ordinary detail edit.
        //
        // Conditional on the column existing (seeder 2026_09_03_002, applied by
        // hand after this file deploys) -- otherwise the UPDATE below would name
        // a column that is not there and every server edit would 500.
        $serialColumnReady = ServerConfiguration::serialColumnExists($pdo);
        if ($serialColumnReady) {
            $updatableFields[] = 'serial_number';
        }

        // Validated and duplicate-checked BEFORE the generic loop builds the
        // UPDATE, so the operator gets a message naming the server that already
        // holds the serial instead of the raw duplicate-key error the UNIQUE
        // index would raise. An absent field means "leave it alone"; an empty
        // one means "clear it", which is allowed -- a serial can be recorded
        // wrongly and need removing.
        if ($serialColumnReady && isset($_POST['serial_number'])) {
            $newSerial = trim((string)$_POST['serial_number']);

            if ($newSerial !== '') {
                $serialError = ServerConfiguration::validateSerial($newSerial);
                if ($serialError !== null) {
                    send_json_response(0, 1, 400, $serialError);
                }

                $existing = ServerConfiguration::findBySerial($pdo, $newSerial, $configUuid);
                if ($existing) {
                    send_json_response(0, 1, 400,
                        "Serial number '{$newSerial}' is already recorded against the server '"
                        . ($existing['server_name'] ?: 'Unnamed Server') . "'.");
                }
            }
        }

        // Build update query dynamically based on provided fields
        $updateFields = [];
        $updateValues = [];
        $changes = [];
        
        foreach ($updatableFields as $field) {
            if (isset($_POST[$field])) {
                $newValue = $_POST[$field];
                $currentValue = $config->get($field);
                
                // Handle special field processing
                switch ($field) {
                    case 'server_name':
                        $newValue = trim($newValue);
                        if (empty($newValue)) {
                            send_json_response(0, 1, 400, "Server name cannot be empty");
                        }
                        break;

                    case 'serial_number':
                        // Cleared serial => NULL, never ''. The column is UNIQUE,
                        // and empty strings DO collide with each other under a
                        // unique index while NULLs do not -- storing '' would let
                        // exactly one serial-less server exist and reject the
                        // next one with a confusing duplicate error.
                        $newValue = trim($newValue);
                        if ($newValue === '') {
                            $newValue = null;
                        }
                        break;

                    default:
                        $newValue = trim($newValue);
                        break;
                }
                
                // Only add to update if value has changed
                if ($newValue !== $currentValue) {
                    $updateFields[] = "$field = ?";
                    $updateValues[] = $newValue;
                    $changes[$field] = [
                        'old' => $currentValue,
                        'new' => $newValue
                    ];
                }
            }
        }
        
        // If no changes, return success without database update
        if (empty($updateFields)) {
            send_json_response(1, 1, 200, "No changes detected - configuration is already up to date", [
                'config_uuid' => $configUuid,
                'changes_made' => []
            ]);
        }
        
        // Add updated_by and updated_at fields
        $updateFields[] = "updated_by = ?";
        $updateFields[] = "updated_at = NOW()";
        $updateValues[] = $user['id'];
        
        // Execute the update
        $sql = "UPDATE server_configurations SET " . implode(', ', $updateFields) . " WHERE config_uuid = ?";
        $updateValues[] = $configUuid;
        
        $pdo->beginTransaction();
        $stmt = $pdo->prepare($sql);
        $stmt->execute($updateValues);
        
        // Log the update action
        // G.1 — see ServerBuilder. This wrote the second copy of
        // server_configuration_history (its own CREATE TABLE, with a created_by
        // column the other creator omits, so which shape the table has depended on
        // which code path reached it first). Nothing reads the table.

        // A changed location text has to reach the components too, or the server
        // says Jaipur while everything inside it still says Noida. Resolving the
        // text to a real location row is what makes that possible; text that
        // matches no row is left as-is, which is the pre-migration behaviour.
        $componentsUpdated = 0;
        if (isset($changes['location'])) {
            $componentsUpdated = applyServerLocationFromText($pdo, $configUuid, $changes['location']['new']);
        }
        $pdo->commit();

        // Get updated configuration details
        $updatedConfig = ServerConfiguration::loadByUuid($pdo, $configUuid);

        // Prepare response data. rack_position is included even though it is no
        // longer writable here -- callers read it, and dropping it from the
        // response would be a second, unrelated break.
        $configData = [];
        foreach (array_merge($updatableFields, ['rack_position']) as $field) {
            $configData[$field] = $updatedConfig->get($field);
        }

        // Add metadata fields
        $configData['config_uuid'] = $configUuid;
        $configData['created_by'] = $updatedConfig->get('created_by');
        $configData['updated_by'] = $updatedConfig->get('updated_by');
        $configData['created_at'] = $updatedConfig->get('created_at');
        $configData['updated_at'] = $updatedConfig->get('updated_at');
        $configData['validation_results'] = $updatedConfig->get('validation_results');
        
        // Parse JSON fields for response (none remaining)
        
        send_json_response(1, 1, 200, "Configuration updated successfully", [
            'config_uuid' => $configUuid,
            'changes_made' => $changes,
            'total_changes' => count($changes),
            'components_updated' => $componentsUpdated,
            'configuration' => $configData,
            'configuration_status_text' => getConfigurationStatusText($updatedConfig->get('configuration_status')),
            'updated_by_user_id' => $user['id'],
            'updated_at' => date('Y-m-d H:i:s')
        ]);
        
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log("Error updating configuration: " . $e->getMessage());
        send_json_response(0, 1, 500, "Failed to update configuration");
    }
}

/**
 * Start server creation process
 */
function handleCreateStart($serverBuilder, $user) {
    global $pdo;

    // Every rule about what a server must have now lives in one place
    // (F-01..F-04). This handler is HTTP plumbing: read the request, hand it
    // over, report what came back.
    //
    // A PHYSICAL BUILD IS REFUSED WITHOUT A SITE, A RACK AND A U. It used to be
    // created anyway and placed by two follow-up calls from the browser, so a
    // failed placement left a real server row with nowhere to be -- and the
    // form's "-- Not racked --" option made that the documented happy path.
    // Creation and placement now commit together or not at all.
    requireServerCreationService();

    // is_sandbox needs its column before it can mean anything. Refuse rather
    // than quietly create a normal virtual config that the Server Compatibility
    // section could never find again -- and that WOULD show up in the Import
    // Template picker.
    $isSandbox = filter_var($_POST['is_sandbox'] ?? false, FILTER_VALIDATE_BOOLEAN);
    if ($isSandbox && !ServerBuilder::sandboxColumnExists($pdo)) {
        send_json_response(0, 1, 503,
            "Compatibility bench builds are unavailable: database migration " .
            "2026_08_18_003 (server_configurations.is_sandbox) has not been applied yet.");
    }

    // rack_position is NOT accepted from the client. It is derived from the real
    // placement in rack_servers by RackPlacement::syncPositionText().
    $result = ServerCreationService::create($pdo, $serverBuilder, [
        'server_name'    => $_POST['server_name']    ?? '',
        'description'    => trim($_POST['description'] ?? ''),
        'is_virtual'     => filter_var($_POST['is_virtual'] ?? false, FILTER_VALIDATE_BOOLEAN),
        'is_sandbox'     => $isSandbox,
        'serial_number'  => $_POST['serial_number']  ?? '',
        'location_uuid'  => $_POST['location_uuid']  ?? '',
        'rack_uuid'      => $_POST['rack_uuid']      ?? '',
        'start_u'        => $_POST['start_u']        ?? '',
        'enclosure_uuid' => $_POST['enclosure_uuid'] ?? '',
        'slot_index'     => $_POST['slot_index']     ?? '',
        'u_height'       => $_POST['u_height']       ?? '',
    ], [
        'user_id' => $user['id'],
        'reason'  => 'Server created',
    ]);

    if (!$result['success']) {
        send_json_response(0, 1, $result['code'], $result['message']);
    }

    $data = $result['data'];

    // Linked to the new config's numeric id so the event shows up in the
    // per-server history (server-get-logs).
    $newConfig = ServerConfiguration::loadByUuid($pdo, $data['config_uuid']);
    logActivity($pdo, $user['id'], 'Server configuration started', 'server',
        $newConfig ? $newConfig->get('id') : null,
        "Started server config creation: {$data['server_name']}"
        . (!empty($data['address_text']) ? " at {$data['address_text']}" : ''));

    // The stored serial is read back off the row rather than echoed from the
    // request, so the response can never disagree with the column.
    send_json_response(1, 1, 200, $result['message'], [
        'config_uuid'   => $data['config_uuid'],
        'server_name'   => $data['server_name'],
        'serial_number' => $newConfig ? $newConfig->get('serial_number') : null,
        'description'   => trim($_POST['description'] ?? ''),
        'location'      => $newConfig ? $newConfig->get('location') : null,
        'rack_position' => $newConfig ? $newConfig->get('rack_position') : null,
        'address'       => $data['address'],
        'address_text'  => $data['address_text'] ?? null,
        'placed'        => $data['placed'],
        'is_virtual'    => $data['is_virtual'],
        'is_sandbox'    => $data['is_sandbox'],
    ]);
}

/**
 * FIXED: Add component to server configuration with proper ServerUUID handling
 */
function handleAddComponent($serverBuilder, $user) {
    global $pdo;

    // U-A.1: informational only, safe unconditionally -- see docs/API-DEPRECATION.md.
    header('X-IMS-Deprecation: action superseded by v2 commands, see docs/API-DEPRECATION.md');

    try {
        $configUuid = $_POST['config_uuid'] ?? '';
        $componentType = $_POST['component_type'] ?? '';
        $componentUuid = $_POST['component_uuid'] ?? '';
        $serialNumber = $_POST['serial_number'] ?? null; // CRITICAL: Accept serial_number to identify specific physical component
        $quantity = (int)($_POST['quantity'] ?? 1);
        $slotPosition = $_POST['slot_position'] ?? null;
        $notes = $_POST['notes'] ?? '';
        // U-A.2: reject quantity < 1 outright (closes E-3's zero/negative case
        // for every mode); quantity > 1 is still accepted during this window
        // (see the enforce-mode command-dispatch loop below) -- U-D.3 is what
        // removes multi-unit quantity support entirely.
        $expectedRevision = isset($_POST['expected_revision']) ? (int)$_POST['expected_revision'] : null;

    if (empty($configUuid) || empty($componentType) || empty($componentUuid)) {
        send_json_response(0, 1, 400, "Configuration UUID, component type, and component UUID are required");
    }

    if ($quantity < 1) {
        send_json_response(0, 1, 400, "quantity must be at least 1");
    }

    $inventoryId = trim((string)($_POST['inventory_id'] ?? ''));
    if ($inventoryId !== '' && !ctype_digit($inventoryId)) {
        send_json_response(0, 1, 400, "inventory_id must be a whole number");
    }
    if ($inventoryId !== '' && $quantity > 1) {
        send_json_response(0, 1, 400, "inventory_id names one unit, so quantity must be 1");
    }

    // Basic component type validation
    $validComponentTypes = ['chassis', 'cpu', 'motherboard', 'ram', 'storage', 'nic', 'caddy', 'pciecard', 'risercard', 'hbacard', 'sfp'];
    if (!in_array($componentType, $validComponentTypes)) {
        send_json_response(0, 1, 400, "Invalid component type. Valid types: " . implode(', ', $validComponentTypes));
    }

    // SFP-specific parameter validation
    $parentNicUuid = null;
    $portIndex = null;
    if ($componentType === 'sfp') {
        $parentNicUuid = $_POST['parent_nic_uuid'] ?? null;
        // Accept both port_index and slot_position (alias for backward compatibility)
        // Absent or blank means "pick a free port"; anything given must be a
        // positive whole number. A bare (int) cast turned "abc" into 0 and so
        // into auto-assign, silently ignoring the port the caller asked for. [IMS-27]
        // The slot_position alias stays lenient: the builder always sends it,
        // and for an SFP it is not always a number.
        $rawPort = isset($_POST['port_index']) ? trim((string)$_POST['port_index']) : '';
        if ($rawPort !== '' && (!ctype_digit($rawPort) || (int)$rawPort < 1)) {
            send_json_response(0, 1, 400, "port_index must be a whole number, 1 or greater");
        }
        $aliasPort = isset($_POST['slot_position']) ? trim((string)$_POST['slot_position']) : '';
        $portIndex = $rawPort !== '' ? (int)$rawPort
            : (ctype_digit($aliasPort) && (int)$aliasPort > 0 ? (int)$aliasPort : null);

        // AUTO-RESOLVE THE PARENT NIC when the caller did not name one (2026-09-01).
        //
        // This used to be an unconditional 400, which made an entire class of caller
        // impossible: ComponentInstaller (template import and compute-platform install)
        // lists 'sfp' in its INSTALL_ORDER but calls addComponentToServer() with no
        // parent_nic_uuid, so EVERY SFP in a bundle was rejected and reported to the
        // operator as "The server rejected this component". There was no way for that
        // caller to succeed.
        //
        // Resolution is deliberately narrow: exactly ONE NIC in the configuration with
        // a free port. Zero or several is still a 400 -- now naming the candidates
        // rather than restating the parameter -- because guessing which card a module
        // goes into is not a decision this endpoint gets to make silently.
        // Read through ConfigReadRouter, NOT ServerBuilder::getConfigComponents():
        // that method deliberately drops onboard NICs (it feeds virtual-template
        // import, which must not copy them), and an onboard port is very often the
        // only place an SFP can go.
        require_once __DIR__ . '/../../../core/models/config/ConfigReadRouter.php';
        require_once __DIR__ . '/../../../core/models/compatibility/NICPortTracker.php';
        $nicRows = [];
        $takenPorts = [];
        $configRowForSfp = ServerConfiguration::loadByUuid($pdo, $configUuid);
        $installedRows = $configRowForSfp ? ConfigReadRouter::components($serverBuilder, $pdo, $configRowForSfp->getData()) : [];
        foreach ($installedRows as $entry) {
            if ($entry['component_type'] === 'nic' && !empty($entry['component_uuid'])) {
                $nicRows[(int)$entry['config_component_id']] = $entry['component_uuid'];
            } elseif ($entry['component_type'] === 'hbacard' && !empty($entry['component_uuid'])
                && NICPortTracker::controllerPorts(
                    ComponentDataService::getInstance()->getComponentSpecifications('hbacard', $entry['component_uuid'])
                ) !== null) {
                // A Fibre Channel card holds modules in its ports like a network card does.
                $nicRows[(int)$entry['config_component_id']] = $entry['component_uuid'];
            } elseif ($entry['component_type'] === 'sfp' && $entry['port_index'] !== null) {
                $takenPorts[(int)($entry['parent_component_id'] ?? 0)][$entry['port_index']] = true;
            }
        }

        // parent_nic_id is the card's config_component_id. The model alone cannot tell two
        // identical cards apart, so without it the first one with room takes the module.
        $parentNicId = ctype_digit((string)($_POST['parent_nic_id'] ?? '')) ? (int)$_POST['parent_nic_id'] : null;
        if ($parentNicId !== null) {
            if (!isset($nicRows[$parentNicId]) || (!empty($parentNicUuid) && $nicRows[$parentNicId] !== $parentNicUuid)) {
                send_json_response(0, 1, 400, "That card is not installed in this server, or has no SFP ports");
            }
            $parentNicUuid = $nicRows[$parentNicId];
        } else {
            $candidateNics = [];
            foreach ($nicRows as $nicId => $nicUuid) {
                if (!empty($parentNicUuid) && $nicUuid !== $parentNicUuid) {
                    continue;
                }
                if ($portIndex !== null && !empty($parentNicUuid)
                    ? empty($takenPorts[$nicId][$portIndex])
                    : $serverBuilder->autoAssignSFPPort($nicUuid, $configUuid, $nicId)) {
                    $candidateNics[$nicId] = $nicUuid;
                }
            }

            if (!empty($parentNicUuid)) {
                $parentNicId = key($candidateNics);
            } elseif (count($candidateNics) === 1) {
                $parentNicId = key($candidateNics);
                $parentNicUuid = $candidateNics[$parentNicId];
            } elseif (count($candidateNics) === 0) {
                send_json_response(0, 1, 400, "No network card in this configuration has a free port for an SFP module", [
                    'hint' => 'Add a NIC first, or free a port on an existing one'
                ]);
            } else {
                send_json_response(0, 1, 400, "Several network cards could host this SFP module -- name one", [
                    'hint' => 'Pass parent_nic_id to say which NIC this SFP goes into',
                    'candidate_nic_uuids' => array_values(array_unique($candidateNics)),
                    'candidate_nics' => array_map(function ($id, $uuid) {
                        return ['parent_nic_id' => $id, 'parent_nic_uuid' => $uuid];
                    }, array_keys($candidateNics), array_values($candidateNics))
                ]);
            }
        }

        if (empty($portIndex) || $portIndex < 1) {
            // Auto-assign port index: find first available port on this NIC
            $portIndex = $serverBuilder->autoAssignSFPPort($parentNicUuid, $configUuid, $parentNicId);
            if (!$portIndex) {
                send_json_response(0, 1, 400, "port_index is required for SFP modules and must be >= 1", [
                    'hint' => 'Specify which port number on the NIC (1, 2, 3, etc.) - all ports may be occupied'
                ]);
            }
        }
    }

    try {
        // Load the configuration
        $config = ServerConfiguration::loadByUuid($pdo, $configUuid);
        if (!$config) {
            send_json_response(0, 1, 404, "Server configuration not found");
        }
        
        // Check if user owns this configuration or has edit permissions
        if (!userCanActOnConfig($pdo, $config, $user['id'], 'server.edit_all')) {
            send_json_response(0, 1, 403, "Insufficient permissions to modify this configuration");
        }

        // A component the installed compute platform owns cannot be touched on its
        // own. The guard sits here, ahead of the COMMAND_LAYER_ENABLED branch below,
        // so it holds identically in off, shadow and enforce mode.
        assertNotPlatformOwned($pdo, $config, $componentType);
        
        // P9/U-A.1: the advisory pre-transaction validation that used to run here
        // is gone with the command layer's flag. AddComponentCommand::execute()
        // evaluates the SAME ValidationEngine registry under the row lock before
        // it writes anything, so this unlocked second opinion added no safety --
        // only a TOCTOU window and a duplicate shadow row. Its one user-visible
        // contribution, `validationWarnings`, is carried by the command's Verdict
        // instead (VerdictShim), which is why both accumulators start empty.
        $validationWarnings = [];
        $validationInfo = [];

        // Use original component addition method
        $componentOptions = [
            'quantity' => $quantity,
            'inventory_id' => $inventoryId, // the exact stock unit; wins over the serial
            'serial_number' => $serialNumber, // CRITICAL: Pass serial_number to identify specific physical component
            'slot_position' => $slotPosition,
            'notes' => $notes
        ];

        // Add SFP-specific parameters
        if ($componentType === 'sfp') {
            $componentOptions['parent_nic_uuid'] = $parentNicUuid;
            $componentOptions['parent_nic_id'] = $parentNicId;
            $componentOptions['port_index'] = $portIndex;
        }

        // P9/U-C.2: the command layer IS the add path. AddComponentCommand
        // evaluates the ValidationEngine registry under the row lock and applies
        // atomically, so the shadow-comparison branch and the legacy
        // addComponent() fallback that used to flank it are gone with
        // COMMAND_LAYER_ENABLED.
        require_once __DIR__ . '/../../../core/models/commands/AddComponentCommand.php';
        $addCommand = new AddComponentCommand($pdo, $configUuid, $componentType, $componentUuid, $componentOptions, (int)$user['id'], $expectedRevision);
        try {
            // U-A.2: quantity > 1 maps to N sequential command dispatches
            // inside ONE outer transaction, all-or-nothing (a later unit,
            // U-D.3, removes multi-unit quantity support entirely). Each
            // dispatch re-locks the same UUID's inventory rows
            // (AddComponentCommand::lockAndCheckComponent, which orders
            // available units first -- A-L1) -- the row the previous
            // iteration just claimed is no longer Status=1, so each
            // iteration naturally claims the NEXT available physical unit
            // of this component model.
            if ($quantity > 1) {
                $ownTx = !$pdo->inTransaction();
                if ($ownTx) { $pdo->beginTransaction(); }
                try {
                    $commandResult = $addCommand->execute();
                    for ($i = 1; $i < $quantity; $i++) {
                        $commandResult = (new AddComponentCommand($pdo, $configUuid, $componentType, $componentUuid, $componentOptions, (int)$user['id']))->execute();
                    }
                    if ($ownTx) { $pdo->commit(); }
                } catch (\Throwable $inner) {
                    if ($ownTx && $pdo->inTransaction()) { $pdo->rollBack(); }
                    throw $inner;
                }
            } else {
                $commandResult = $addCommand->execute();
            }
            $result = ['success' => true, 'slot_position' => null, 'revision' => $commandResult->revision];
            // QA-10 (2026-10-10): the verdict the add passed carries every non-blocking
            // finding (a downclock, an oversubscribed bay, an unpathed SAS drive), but
            // nothing ever read it here, so a successful add reported none of them.
            // A successful verdict is non-blocking, so every failure on it is advisory.
            foreach ($commandResult->verdict->failures() as $finding) {
                $validationWarnings[] = $finding->message();
            }
        } catch (CommandFailed $commandFailure) {
            if ($commandFailure->errorType === 'revision_mismatch') {
                $stmt = $pdo->prepare('SELECT revision FROM server_configurations WHERE config_uuid = ?');
                $stmt->execute([$configUuid]);
                send_json_response(0, 1, 409, $commandFailure->getMessage(), ['current_revision' => (int)$stmt->fetchColumn()]);
            }
            // U-A.3: a blocking Verdict gets the legacy-shaped envelope
            // (error_type/warnings/details/recommendations) callers of the
            // OLD validateComponentAddition() result already expect.
            if ($commandFailure->errorType === 'validation_blocked' && $commandFailure->verdict !== null) {
                require_once __DIR__ . '/VerdictShim.php';
                $shimmed = VerdictShim::fromVerdict($commandFailure->verdict);
                send_json_response(0, 1, $commandFailure->httpStatus, $shimmed['message'], [
                    'component_type' => $componentType, 'component_uuid' => $componentUuid,
                    'error_type' => $shimmed['error_type'], 'details' => $shimmed['details'], 'recommendations' => $shimmed['recommendations'],
                ]);
            }
            send_json_response(0, 1, $commandFailure->httpStatus, $commandFailure->getMessage());
        }

        if ($result['success']) {
            // Build base response data first
            $responseData = [
                'component_added' => [
                    'type' => $componentType,
                    'uuid' => $componentUuid,
                    'quantity' => $quantity,
                    'server_uuid_updated' => $configUuid,
                    'slot_position' => $result['slot_position'] ?? $slotPosition ?? 'Not assigned',
                    'unit' => $quantity > 1 ? null : $addCommand->boundUnit()
                ],
                'timestamp' => date('Y-m-d H:i:s')
            ];

            // AUTO-ASSIGNMENT TRIGGER: If NIC was added, check for unassigned SFPs and auto-assign (Requirement #2)
            if ($componentType === 'nic') {
                try {
                    // U-D.3b: an unassigned SFP is a config_components row with no
                    // parent_id -- the rows-store spelling of the old
                    // sfp_configuration.unassigned_sfps bucket. Assigning one sets its
                    // parent_id to the new NIC's row and its slot_ref to the port, which
                    // is exactly what moving it between the two JSON buckets meant.
                    // inventory_id comes along because it is the ONLY thing that
                    // says WHICH unit. [M-10] spec_uuid is the model, so the
                    // inventory stamp below used to hit every identical SFP in
                    // stock at once.
                    $stmt = $pdo->prepare(
                        "SELECT id, spec_uuid, inventory_id FROM config_components
                          WHERE config_uuid = ? AND component_type = 'sfp'
                            AND parent_id IS NULL AND removed_at IS NULL
                          ORDER BY id"
                    );
                    $stmt->execute([$configUuid]);
                    $unassignedSfps = $stmt->fetchAll(PDO::FETCH_ASSOC);

                    // The NIC's own row, which the assigned SFPs will point at. It was
                    // written by AddComponentCommand moments ago, in this same request.
                    $nicRowStmt = $pdo->prepare(
                        "SELECT id FROM config_components
                          WHERE config_uuid = ? AND component_type = 'nic' AND spec_uuid = ?
                            AND removed_at IS NULL
                          ORDER BY id DESC LIMIT 1"
                    );
                    $nicRowStmt->execute([$configUuid, $componentUuid]);
                    $nicRowId = $nicRowStmt->fetchColumn();

                    if (!empty($unassignedSfps) && $nicRowId) {
                        {
                            require_once __DIR__ . '/../../../core/models/compatibility/SFPCompatibilityResolver.php';
                            $resolver = new SFPCompatibilityResolver($pdo);

                            $sfpRowIdByUuid = [];
                            $sfpUnitIdByUuid = [];
                            foreach ($unassignedSfps as $sfpRow) {
                                // First row wins per spec uuid, matching the order the
                                // resolver assigns ports in.
                                if (!isset($sfpRowIdByUuid[$sfpRow['spec_uuid']])) {
                                    $sfpRowIdByUuid[$sfpRow['spec_uuid']] = (int)$sfpRow['id'];
                                    $sfpUnitIdByUuid[$sfpRow['spec_uuid']] = isset($sfpRow['inventory_id']) && $sfpRow['inventory_id'] !== null
                                        ? (int)$sfpRow['inventory_id']
                                        : null;
                                }
                            }
                            $sfpUuids = array_keys($sfpRowIdByUuid);

                            // Try to auto-assign to the new NIC
                            $assignmentResult = $resolver->autoAssignSFPsToNIC($configUuid, $componentUuid, $sfpUuids);

                            if ($assignmentResult['success']) {
                                // The rows-store write and the inventory stamp are one
                                // fact — "this unit is on that port" — so they commit
                                // together or not at all. [M-10] Before this, a failure
                                // between them left a config row pointing at a port
                                // while the SFP's own record still said unassigned.
                                $ownsSfpTransaction = !$pdo->inTransaction();
                                if ($ownsSfpTransaction) {
                                    $pdo->beginTransaction();
                                }
                                try {
                                foreach ($assignmentResult['assignments'] as $assignment) {
                                    $sfpRowId = $sfpRowIdByUuid[$assignment['uuid']] ?? null;
                                    if ($sfpRowId !== null) {
                                        $stmt = $pdo->prepare(
                                            "UPDATE config_components
                                                SET parent_id = ?, slot_ref = ?
                                              WHERE id = ? AND removed_at IS NULL"
                                        );
                                        $stmt->execute([
                                            (int)$nicRowId,
                                            'port_' . (int)$assignment['port_index'],
                                            $sfpRowId,
                                        ]);
                                    }

                                    // Stamp the ONE unit, by its inventory row id. [M-10]
                                    // The old `WHERE UUID = ?` addressed the spec, so
                                    // every identical SFP in stock — installed, loose,
                                    // in another server — was bound to this NIC's port.
                                    // No unit id means the rows store does not know
                                    // which unit this is; refuse rather than guess.
                                    $sfpUnitId = $sfpUnitIdByUuid[$assignment['uuid']] ?? null;
                                    if ($sfpUnitId === null) {
                                        throw new RuntimeException(
                                            'SFP ' . $assignment['uuid'] . ' has no inventory row bound to it, '
                                            . 'so no single unit can be assigned to a port.'
                                        );
                                    }
                                    $stmt = $pdo->prepare(
                                        "UPDATE sfpinventory SET ParentNICUUID = ?, PortIndex = ?, UpdatedAt = NOW() WHERE ID = ?");
                                    $stmt->execute([$assignment['parent_nic_uuid'], $assignment['port_index'], $sfpUnitId]);
                                }
                                if ($ownsSfpTransaction) {
                                    $pdo->commit();
                                }
                                } catch (Throwable $sfpWriteError) {
                                    if ($ownsSfpTransaction && $pdo->inTransaction()) {
                                        $pdo->rollBack();
                                    }
                                    throw $sfpWriteError;
                                }

                                // Add auto-assignment info to response
                                $responseData['sfp_auto_assignment'] = [
                                    'success' => true,
                                    'sfps_assigned' => count($assignmentResult['assignments']),
                                    'assignments' => $assignmentResult['assignments']
                                ];
                            } else {
                                // Don't fail the NIC addition - just warn
                                $responseData['sfp_auto_assignment'] = [
                                    'success' => false,
                                    'message' => 'NIC added but SFPs could not be auto-assigned',
                                    'errors' => $assignmentResult['errors'] ?? [],
                                    'suggestions' => $assignmentResult['suggestions'] ?? []
                                ];
                            }
                        }
                    }
                } catch (Exception $autoAssignError) {
                    error_log("Error during SFP auto-assignment: " . $autoAssignError->getMessage());
                    // Don't fail the NIC addition - just log the error
                    $responseData['sfp_auto_assignment'] = [
                        'success' => false,
                        'error' => $autoAssignError->getMessage()
                    ];
                }
            }

            // `warnings` is the key the builder's add path reads (configuration.js);
            // nothing ever read the old `validation_warnings` spelling.
            if (!empty($validationWarnings)) {
                $responseData['warnings'] = array_values(array_unique($validationWarnings));
            }

            send_json_response(1, 1, 200, "Component added successfully", $responseData);
        }

    } catch (Exception $e) {
        error_log("Error adding component: " . $e->getMessage());
        error_log("Stack trace: " . $e->getTraceAsString());
        error_log("Component details: Type=$componentType, UUID=$componentUuid, ConfigUUID=$configUuid");
        
        send_json_response(0, 1, 500, "Failed to add component");
    }

    } catch (Exception $e) {
        error_log("FATAL ERROR in handleAddComponent: " . $e->getMessage());
        error_log("Stack trace: " . $e->getTraceAsString());
        error_log("File: " . $e->getFile() . " Line: " . $e->getLine());
        send_json_response(0, 1, 500, "Component addition failed");
    } catch (Throwable $t) {
        error_log("FATAL PHP ERROR in handleAddComponent: " . $t->getMessage());
        error_log("Stack trace: " . $t->getTraceAsString());
        error_log("File: " . $t->getFile() . " Line: " . $t->getLine());
        send_json_response(0, 1, 500, "Component addition failed unexpectedly");
    }
}

/**
 * Remove component from server configuration
 */
function handleRemoveComponent($serverBuilder, $user) {
    global $pdo;

    // U-A.1: informational only, safe unconditionally -- see docs/API-DEPRECATION.md.
    header('X-IMS-Deprecation: action superseded by v2 commands, see docs/API-DEPRECATION.md');

    $configUuid = $_POST['config_uuid'] ?? '';
    $componentType = $_POST['component_type'] ?? '';
    $componentUuid = $_POST['component_uuid'] ?? '';
    // Identifies WHICH physical unit when several share the model UUID. Optional:
    // ServerBuilder falls back to the config JSON, then to the inventory row's
    // ServerUUID. add-component has always accepted this; remove never read it.
    $serialNumber = $_POST['serial_number'] ?? null;

    if (empty($configUuid) || empty($componentType) || empty($componentUuid)) {
        send_json_response(0, 1, 400, "Configuration UUID, component type, and component UUID are required");
    }
    
    try {
        // Load the configuration
        $config = ServerConfiguration::loadByUuid($pdo, $configUuid);
        if (!$config) {
            send_json_response(0, 1, 404, "Server configuration not found");
        }
        
        // Check permissions
        if (!userCanActOnConfig($pdo, $config, $user['id'], 'server.edit_all')) {
            send_json_response(0, 1, 403, "Insufficient permissions to modify this configuration");
        }

        // A component the installed compute platform owns cannot be touched on its
        // own. The guard sits here, ahead of the COMMAND_LAYER_ENABLED branch below,
        // so it holds identically in off, shadow and enforce mode.
        assertNotPlatformOwned($pdo, $config, $componentType, $componentUuid, $serialNumber);

        // Phase 3: NIC removal validation and NIC config update now handled in ServerBuilder::removeComponent()

        // P9/U-C.3: RemoveComponentCommand is the removal path -- the
        // shadow-comparison branch and the legacy removeComponent() fallback are
        // gone with COMMAND_LAYER_ENABLED. cascade stays opt-in via
        // $_POST['cascade']; without it a removal is single-component, as before.
        require_once __DIR__ . '/../../../core/models/commands/RemoveComponentCommand.php';
        $cascade = filter_var($_POST['cascade'] ?? false, FILTER_VALIDATE_BOOLEAN);
        // U-A.2: optional If-Match-style revision check, same as add-component.
        $expectedRevision = isset($_POST['expected_revision']) ? (int)$_POST['expected_revision'] : null;
        // Optional: the exact inventory row to remove. The only way to pick one of
        // several serial-less units of the same model -- without it a serial-less
        // removal takes the first unit of that model, serialised or not.
        $inventoryId = (isset($_POST['inventory_id']) && ctype_digit((string)$_POST['inventory_id']))
            ? (int)$_POST['inventory_id']
            : null;
        // Optional: the condition the part came out in. Default: back to stock.
        $condition = trim((string)($_POST['condition'] ?? '')) ?: 'available';
        if (!in_array($condition, ['available', 'failed'], true)) {
            send_json_response(0, 1, 400, "condition must be 'available' or 'failed'");
        }
        $removeCommand = new RemoveComponentCommand($pdo, $configUuid, $componentType, $componentUuid, $_POST['serial_number'] ?? null, $cascade, (int)$user['id'], $expectedRevision, $inventoryId,
            false, $condition === 'failed', mb_substr(trim((string)($_POST['reason'] ?? '')), 0, 255));
        try {
            $commandResult = $removeCommand->execute();
            $result = ['success' => true, 'revision' => $commandResult->revision];
            $cascadeRemoved = $removeCommand->cascadeRemovedRows();
            if (!empty($cascadeRemoved)) {
                $result['cascade_removed'] = $cascadeRemoved;
            }
        } catch (CommandFailed $commandFailure) {
            if ($commandFailure->errorType === 'revision_mismatch') {
                $stmt = $pdo->prepare('SELECT revision FROM server_configurations WHERE config_uuid = ?');
                $stmt->execute([$configUuid]);
                send_json_response(0, 1, 409, $commandFailure->getMessage(), ['current_revision' => (int)$stmt->fetchColumn()]);
            }
            if ($commandFailure->errorType === 'validation_blocked' && $commandFailure->verdict !== null) {
                require_once __DIR__ . '/VerdictShim.php';
                $shimmed = VerdictShim::fromVerdict($commandFailure->verdict);
                $blockedData = [
                    'component_type' => $componentType, 'component_uuid' => $componentUuid,
                    'error_type' => $shimmed['error_type'], 'details' => $shimmed['details'], 'recommendations' => $shimmed['recommendations'],
                ];
                if ($shimmed['error_type'] === 'dependency_blocked' && !$cascade) {
                    // The dependents blocking this removal are listed in details.
                    $blockedData['hint'] = in_array(true, array_column($shimmed['details'], 'cascade_helps'), true)
                        ? 'Retry with cascade=true to remove this component together with the listed dependents'
                        : 'Remove the listed parts first';
                }
                send_json_response(0, 1, $commandFailure->httpStatus, $shimmed['message'], $blockedData);
            }
            send_json_response(0, 1, $commandFailure->httpStatus, $commandFailure->getMessage());
        }

        if ($result['success']) {
            $successData = [
                'component_removed' => [
                    'type' => $componentType,
                    'uuid' => $componentUuid,
                    'unit' => $removeCommand->removedUnit(),
                    'condition' => $condition,
                    'server_uuid_cleared' => true
                ]
            ];
            // Enforce-mode cascade: name the dependent rows the cascade took with
            // it, so the caller learns more than just the component it asked for.
            if (!empty($result['cascade_removed'])) {
                $successData['cascade_removed'] = $result['cascade_removed'];
            }
            send_json_response(1, 1, 200, "Component removed successfully", $successData);
        }

    } catch (\Throwable $e) {
        error_log("Error removing component: " . $e->getMessage());
        send_json_response(0, 1, 500, "Failed to remove component");
    }
}

/**
 * U-A.2 — move a server configuration's status_v2 forward via the command
 * layer's TransitionStatusCommand. Additive action; the existing
 * finalize-config action is UNCHANGED by this unit (it still calls
 * ServerBuilder::finalizeConfiguration(), which delegates to
 * TransitionStatusCommand, per U-C.5). This action exposes the SAME command
 * directly for any status_v2 target, not just 'finalized'.
 */
function handleTransitionStatus($serverBuilder, $user) {
    global $pdo;

    header('X-IMS-Deprecation: new v2-only action, see docs/API-DEPRECATION.md');

    require_once __DIR__ . '/../../../core/models/commands/TransitionStatusCommand.php';

    $configUuid = $_POST['config_uuid'] ?? '';
    $toStatus = $_POST['to_status'] ?? '';
    $notes = $_POST['notes'] ?? '';
    $expectedRevision = isset($_POST['expected_revision']) ? (int)$_POST['expected_revision'] : null;

    if (empty($configUuid) || empty($toStatus)) {
        send_json_response(0, 1, 400, "config_uuid and to_status are required");
    }

    try {
        $config = ServerConfiguration::loadByUuid($pdo, $configUuid);
        if (!$config) {
            send_json_response(0, 1, 404, "Server configuration not found");
        }
        if (!userCanActOnConfig($pdo, $config, $user['id'], 'server.edit_all')) {
            send_json_response(0, 1, 403, "Insufficient permissions to modify this configuration");
        }

        $cmd = new TransitionStatusCommand($pdo, $configUuid, $toStatus, $notes, (int)$user['id'], $expectedRevision);
        $result = $cmd->execute();

        send_json_response(1, 1, 200, "Status transitioned successfully", [
            'config_uuid' => $configUuid,
            'revision' => $result->revision,
            'to_status' => $toStatus,
        ]);
    } catch (CommandFailed $e) {
        if ($e->errorType === 'revision_mismatch') {
            $stmt = $pdo->prepare('SELECT revision FROM server_configurations WHERE config_uuid = ?');
            $stmt->execute([$configUuid]);
            send_json_response(0, 1, 409, $e->getMessage(), ['current_revision' => (int)$stmt->fetchColumn()]);
        }
        if ($e->errorType === 'validation_blocked' && $e->verdict !== null) {
            require_once __DIR__ . '/VerdictShim.php';
            $shimmed = VerdictShim::fromVerdict($e->verdict);
            send_json_response(0, 1, $e->httpStatus, $shimmed['message'], [
                'to_status' => $toStatus, 'error_type' => $shimmed['error_type'],
                'details' => $shimmed['details'], 'recommendations' => $shimmed['recommendations'],
            ]);
        }
        send_json_response(0, 1, $e->httpStatus, $e->getMessage());
    } catch (\Throwable $e) {
        error_log("Error transitioning status: " . $e->getMessage());
        send_json_response(0, 1, 500, "Failed to transition status");
    }
}

/**
 * Which status moves this user could actually make on this config, right now.
 *
 * Read-only companion to server-transition-status. It exists because the legal
 * state graph is DATA (config_status_transitions, U-SM.2) and the frontend must
 * not carry a second copy of it: a status dropdown built from a hardcoded list
 * offers moves TransitionStatusCommand then refuses, which is exactly how the
 * card's "change the status" control would look broken.
 *
 * The ACL verdict is computed with the SAME checker StateMachine::
 * assertConfigTransition() uses -- ACL::hasPermission(), which is a pure
 * role/user grant lookup with NO admin bypass -- so `allowed` here and the
 * command's own answer cannot disagree. SYSTEM edges are reported as allowed
 * for the same reason: assertConfigTransition skips the ACL half for them.
 *
 * legacy_status rides along from StatusMap so the caller can say which badge a
 * move produces without owning a second copy of the (lossy) v2 -> int mapping.
 */
function handleAllowedTransitions($user) {
    global $pdo;

    $configUuid = $_POST['config_uuid'] ?? $_GET['config_uuid'] ?? '';
    if (empty($configUuid)) {
        send_json_response(0, 1, 400, "Configuration UUID is required");
    }

    require_once __DIR__ . '/../../../core/models/state/StatusMap.php';
    if (!class_exists('ACL')) {
        require_once __DIR__ . '/../../../core/auth/ACL.php';
    }

    try {
        $config = ServerConfiguration::loadByUuid($pdo, $configUuid);
        if (!$config) {
            send_json_response(0, 1, 404, "Server configuration not found");
        }
        if (!userCanActOnConfig($pdo, $config, $user['id'], 'server.view_all')) {
            send_json_response(0, 1, 403, "Insufficient permissions to view this configuration");
        }

        $legacyStatus = (int)$config->get('configuration_status');
        $from = $config->get('status_v2');
        $fromSource = 'status_v2';

        // A config that pre-dates the status_v2 backfill has no lifecycle state
        // of its own yet. assertConfigTransition refuses those outright (F-21),
        // so reporting "no moves available" would be honest but useless; the
        // legacy int is what that row's status actually means, and it is the
        // same map U-SM.1's backfill used.
        if ($from === null || $from === '') {
            $from = StatusMap::CONFIG_LEGACY_TO_V2[$legacyStatus] ?? null;
            $fromSource = 'legacy';
        }

        if ($from === null) {
            send_json_response(1, 1, 200, "No lifecycle state recorded for this configuration", [
                'config_uuid'      => $configUuid,
                'from_status'      => null,
                'from_status_source' => $fromSource,
                'legacy_status'    => $legacyStatus,
                'transitions'      => [],
            ]);
        }

        // Probed rather than assumed: this file deploys ~20s after a save while
        // seeders are run by hand, and "no moves offered" is a far better answer
        // than a 500 on a table the database has not been given yet.
        if (!SchemaHelper::hasTable($pdo, 'config_status_transitions')) {
            send_json_response(1, 1, 200, "The status lifecycle is not available on this database yet", [
                'config_uuid'        => $configUuid,
                'from_status'        => $from,
                'from_status_source' => $fromSource,
                'legacy_status'      => $legacyStatus,
                'transitions'        => [],
            ]);
        }

        $stmt = $pdo->prepare(
            'SELECT to_status, required_permission, requires_validation
               FROM config_status_transitions
              WHERE from_status = ?
              ORDER BY to_status'
        );
        $stmt->execute([$from]);
        $edges = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $acl = $GLOBALS['acl'] ?? new ACL($pdo);
        $transitions = [];
        foreach ($edges as $edge) {
            $required = $edge['required_permission'];
            $allowed = ($required === 'SYSTEM') || $acl->hasPermission((int)$user['id'], $required);
            $transitions[] = [
                'to_status'           => $edge['to_status'],
                'legacy_status'       => StatusMap::CONFIG_V2_TO_LEGACY[$edge['to_status']] ?? null,
                'required_permission' => $required,
                'requires_validation' => $edge['requires_validation'] === 'full',
                'allowed'             => $allowed,
            ];
        }

        send_json_response(1, 1, 200, "Allowed transitions retrieved successfully", [
            'config_uuid'        => $configUuid,
            'from_status'        => $from,
            'from_status_source' => $fromSource,
            'legacy_status'      => $legacyStatus,
            'transitions'        => $transitions,
        ]);
    } catch (Throwable $e) {
        error_log("Error listing allowed transitions: " . $e->getMessage());
        send_json_response(0, 1, 500, "Failed to list the allowed status changes");
    }
}

/**
 * ENHANCED: Get server configuration details with compatibility scoring and validation
 */
function handleGetConfiguration($serverBuilder, $user) {
    global $pdo;

    $configUuid = $_GET['config_uuid'] ?? $_POST['config_uuid'] ?? '';

    if (empty($configUuid)) {
        send_json_response(0, 1, 400, "Configuration UUID is required");
    }

    try {
        $config = ServerConfiguration::loadByUuid($pdo, $configUuid);
        if (!$config) {
            send_json_response(0, 1, 404, "Server configuration not found");
        }
        
        // Check permissions
        if (!userCanActOnConfig($pdo, $config, $user['id'], 'server.view_all')) {
            send_json_response(0, 1, 403, "Insufficient permissions to view this configuration");
        }
        
        // Use getConfigurationDetails for complete information
        $details = $serverBuilder->getConfigurationDetails($configUuid);
        
        if (isset($details['error'])) {
            send_json_response(0, 1, 500, "Failed to retrieve configuration: " . $details['error']);
        }
        
        $configuration = $details['configuration'];
        // $individualComponentChecks and $configurationValid were computed here and
        // never read by anything. Removed 2026-09-01.

        // Simplified configuration data - use stored values from database
        $configuration['power_consumption'] = $details['power_consumption']['total_with_overhead_watts'] ?? 0;

        // REMOVED 2026-09-01: $serverBuilder->migrateNICSlotPositions($configUuid).
        //
        // A lazy "migration" that ran an UNLOCKED WRITE on every GET of this endpoint,
        // and was wrong in three ways at once:
        //   * it minted slot ids in the LEGACY UnifiedSlotTracker namespace and wrote
        //     them into config_components.slot_ref, where nothing in the validation
        //     engine could match them (see seeder 2026_09_01_002);
        //   * it read $nicSpecs['interface'], which ComponentDataService::extractNicSpecs()
        //     renames to 'interface_type', so the width ALWAYS fell through to a
        //     hardcoded x8 regardless of the card;
        //   * writing from a read path, with no row lock, is how two concurrent GETs
        //     could hand the same slot to two cards.
        // AddComponentCommand has planned and persisted slots since the cutover, and
        // seeder 2026_09_01_002 repairs the one row this ever touched.

        // Get unified slot tracking (PCIe, riser, and M.2)
        $slotTracking = $serverBuilder->getSlotTracking($configUuid);

        // Get unified network configuration
        $networkConfig = $serverBuilder->getNetworkConfiguration($configUuid);

        // Validity, errors and warnings from one evaluation of the build as it is now
        // (QA-12). U-D.2: from the ValidationEngine registry, the same rules every
        // write path is judged by.
        require_once __DIR__ . '/../../../core/models/validation/ValidateConfigService.php';
        $currentValidation = ValidateConfigService::current($pdo, $configUuid);

        // Get storage connectivity tracking
        $storageConnectivity = $serverBuilder->getStorageConnectivity($configUuid, $details['components'] ?? []);

        // The installed board's resolved spec, so the builder renders DIMM slots,
        // CPU sockets and memory type from the same board this engine validates
        // against. Platform-owned boards live outside the motherboard catalog and
        // the UI cannot resolve them on its own -- see getMotherboardSpecForConfig().
        $motherboardSpec = $serverBuilder->getMotherboardSpecForConfig($configUuid);

        // The chassis's too, for the same reason: a platform's chassis is not in the
        // chassis catalog.
        $chassisSpec = null;
        if (!empty($details['components']['chassis'][0]['uuid'])) {
            require_once __DIR__ . '/../../../core/models/chassis/ChassisManager.php';
            $found = (new ChassisManager())->loadChassisSpecsByUUID($details['components']['chassis'][0]['uuid']);
            $chassisSpec = !empty($found['found']) ? $found['specifications'] : null;
        }

        // Which component types this build can currently accept, so the builder
        // offers a type only where the hardware actually has a place for it.
        // Reuses the structures computed above rather than recomputing them.
        require_once __DIR__ . '/../../../core/models/server/BuildAffordances.php';
        $componentOptions = (new BuildAffordances($pdo))->forConfiguration(
            $configUuid,
            $details['components'] ?? [],
            $slotTracking,
            $networkConfig,
            $motherboardSpec
        );

        // Compute platform. Explicit now: it is either installed (a stocked box was
        // consumed and stamped here) or it is not. The old inference — guessing a
        // platform from the installed board — is gone with the model that made a board
        // belong to a platform; a custom build's loose board belongs to nobody.
        $platformUuid = $config->get('platform_uuid');
        $platformVersionUuid = $config->get('platform_version_uuid');
        $platformName = $config->get('platform_name');
        // Which parts the platform owns, so the UI can lock them without guessing.
        $platformLocked = array_keys(platformOwnedComponents($pdo, $config));

        send_json_response(1, 1, 200, "Configuration retrieved successfully", [
            'configuration' => [
                'config_uuid' => $configuration['config_uuid'],
                'server_name' => $configuration['server_name'],
                // Named explicitly because this array is a curated projection, not
                // the row -- the underlying query is SELECT sc.*, so leaving it out
                // is what kept the serial out of the detail endpoint while
                // server-list-configs carried it. Null-coalesced for the window
                // before seeder 2026_09_03_002 is applied.
                'serial_number' => $configuration['serial_number'] ?? null,
                'description' => $configuration['description'] ?? '',
                'status' => $configuration['configuration_status'],
                'location' => $configuration['location'] ?? '',
                'platform_uuid' => $platformUuid,
                'platform_version_uuid' => $platformVersionUuid,
                'platform_name' => $platformName,
                'platform_locked' => $platformLocked,
                // The builder switches its whole test-build mode on these (banner, Tested
                // parts, no Finish button, return to Server Compatibility). This projection
                // never carried them, so a bench build opened as if it were a real server.
                'is_virtual' => !empty($config->get('is_virtual')),
                'is_sandbox' => !empty($config->get('is_sandbox')),
                'ip_addresses' => serverIpAddressesByConfig($pdo, [$configUuid])[$configUuid] ?? [],
                'created_at' => $configuration['created_at'],
                'updated_at' => $configuration['updated_at'] ?? $configuration['created_at']
            ],
            'components' => $details['components'] ?? [],
            'summary' => [
                'total_components' => $details['total_components'],
                'component_counts' => $details['component_counts'],
                'power_consumption' => [
                    // Catalogue figures of the installed parts; null means not known.
                    // The parts with no figure are counted apart, never as 0 W.
                    'total_watts' => $currentValidation['power']['total_watts'] ?? null,
                    'parts_without_figure' => $currentValidation['power']['parts_without_figure'] ?? null,
                    'typical_watts_for_those' => $currentValidation['power']['typical_watts_for_those'] ?? null
                ]
            ],
            'hardware' => [
                'slots' => [
                    'pcie' => $slotTracking['pcie'],
                    'riser' => $slotTracking['riser'],
                    'm2' => $slotTracking['m2']
                ],
                'network' => $networkConfig,
                'storage_connectivity' => $storageConnectivity,
                'motherboard_spec' => $motherboardSpec,
                'chassis_spec' => $chassisSpec
            ],
            'component_options' => $componentOptions,
            // Current, never stored: see ValidateConfigService::current().
            'validation' => $currentValidation
        ]);
        
    } catch (Exception $e) {
        error_log("Error getting configuration: " . $e->getMessage());
        send_json_response(0, 1, 500, "Failed to retrieve configuration");
    }
}

/**
 * List server configurations
 */
function handleListConfigurations($serverBuilder, $user) {
    global $pdo;

    $request = array_merge($_GET, $_POST);
    $limit = isset($request['limit']) ? max(1, min(200, (int)$request['limit'])) : 20;
    $offset = isset($request['offset']) ? max(0, (int)$request['offset']) : 0;

    $statusInput = $request['status'] ?? null;
    $status = null;
    if ($statusInput !== null && $statusInput !== '') {
        $status = (int)$statusInput;
    }

    $includeVirtual = strtolower(trim((string)($request['include_virtual'] ?? 'all'))); // all, true/1, false/0

    // Compatibility bench builds (is_sandbox = 1) are throwaway experiments, not
    // inventory. They DEFAULT TO HIDDEN so every existing caller stays correct with no
    // change at its call site -- notably the Servers list, the dashboard, and the
    // Import Template picker, which asks for include_virtual=true and would otherwise
    // offer a bench build named "test cpu socket" as a template on every server.
    // Only the Server Compatibility section passes sandbox=true.
    $sandboxFilter = strtolower(trim((string)($request['sandbox'] ?? 'false'))); // false/0 (default), true/1, all

    try {
        $whereParts = ["1=1"];
        $filterParams = [];

        // Filter by user if no admin permissions
        if (!hasPermission($pdo, 'server.view_all', $user['id'])) {
            $whereParts[] = "sc.created_by = :created_by";
            $filterParams[':created_by'] = (int)$user['id'];
        }

        // Filter by status if provided
        if ($status !== null) {
            $whereParts[] = "sc.configuration_status = :status";
            $filterParams[':status'] = $status;
        }

        // Filter by is_virtual flag
        if (in_array($includeVirtual, ['true', '1', 'yes'], true)) {
            $whereParts[] = "sc.is_virtual = 1";
        } elseif (in_array($includeVirtual, ['false', '0', 'no'], true)) {
            $whereParts[] = "sc.is_virtual = 0";
        }
        // If 'all' or any other value, no filtering on is_virtual

        // Filter by is_sandbox flag. Unlike include_virtual, an unrecognised value falls
        // through to the default (hide bench builds) rather than 'show everything' --
        // a typo here must not leak experiments into the Servers list.
        //
        // Skipped entirely until seeder 2026_08_18_003 lands: with no column there are no
        // bench builds, so "hide bench builds" is already true of every row and the
        // Servers list must not 500 over a filter that has nothing to filter.
        if (ServerBuilder::sandboxColumnExists($pdo)) {
            if (in_array($sandboxFilter, ['true', '1', 'yes'], true)) {
                $whereParts[] = "sc.is_sandbox = 1";
            } elseif ($sandboxFilter !== 'all') {
                $whereParts[] = "sc.is_sandbox = 0";
            }
        } elseif (in_array($sandboxFilter, ['true', '1', 'yes'], true)) {
            // Asking specifically FOR bench builds pre-seeder: none can exist.
            $whereParts[] = "1=0";
        }

        $whereClause = "WHERE " . implode(' AND ', $whereParts);

        $stmt = $pdo->prepare("
            SELECT sc.*, u.username as created_by_username
            FROM server_configurations sc
            LEFT JOIN users u ON sc.created_by = u.id
            $whereClause
            ORDER BY sc.created_at DESC
            LIMIT :limit OFFSET :offset
        ");

        foreach ($filterParams as $name => $value) {
            $stmt->bindValue($name, $value, PDO::PARAM_INT);
        }
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();
        $configurations = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // U-D.3b: the list view's per-card "N component types" counts rows, the
        // same store server-get-config reads. It used to count the JSON columns,
        // which is why a build could advertise more types on the card than its
        // own detail page listed.
        //
        // PERF-N1: this used to call ConfigReadRouter::components() once PER
        // configuration just to count distinct component_type -- one query per
        // row to produce one integer, the same grouped-IN pattern the rack
        // placement lookup right below already uses. Collapsed into a single
        // grouped query over config_components, matching liveRows()'s own
        // filter (removed_at IS NULL) and the minimalOutput filter
        // ConfigReadRouter applies (a row needs a real spec_uuid to count).
        $componentTypesByConfig = [];
        if (!empty($configurations)) {
            $configUuidsForTypes = array_column($configurations, 'config_uuid');
            $inClause = implode(',', array_fill(0, count($configUuidsForTypes), '?'));
            try {
                $typesStmt = $pdo->prepare("
                    SELECT DISTINCT config_uuid, component_type
                    FROM config_components
                    WHERE removed_at IS NULL
                      AND spec_uuid IS NOT NULL AND spec_uuid <> ''
                      AND config_uuid IN ($inClause)
                ");
                $typesStmt->execute($configUuidsForTypes);
                foreach ($typesStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    $componentTypesByConfig[$row['config_uuid']][$row['component_type']] = true;
                }
            } catch (Throwable $typesError) {
                error_log("Component type count lookup for configuration list failed: " . $typesError->getMessage());
            }
        }

        // Add configuration status text and component count for each configuration
        foreach ($configurations as &$config) {
            $config['configuration_status_text'] = getConfigurationStatusText($config['configuration_status']);
            $config['is_virtual'] = (bool)($config['is_virtual'] ?? 0);
            $config['is_sandbox'] = (bool)($config['is_sandbox'] ?? 0);
            $config['total_component_types'] = count($componentTypesByConfig[$config['config_uuid']] ?? []);
        }
        unset($config);

        // Recorded IPs for the cards and the list's local search. One grouped
        // query; [] per server until seeder 2026_09_24_001 has run.
        $ipsByConfig = serverIpAddressesByConfig($pdo, array_column($configurations, 'config_uuid'));
        foreach ($configurations as &$config) {
            $config['ip_addresses'] = $ipsByConfig[$config['config_uuid']] ?? [];
        }
        unset($config);

        // Rack placement for the server cards. The rows themselves only carry the
        // DERIVED rack_position text ("U12"), which never says WHICH rack -- one grouped
        // query over rack_servers adds that, and the placement dialog reuses it to
        // preselect the current rack. Guarded on purpose: rack placement is decoration
        // here, and an unreadable rack table must not take the Servers list down.
        if (!empty($configurations)) {
            $placements = [];
            try {
                // 2026-08-26: the same query now also carries the LOCATION the
                // rack stands in, so the card can read "Yotta Noida - RACK 682 -
                // U21" instead of a U with no place attached. Both new columns
                // are probed: this code deploys ~20s after save and seeder
                // 2026_08_26_003 is run by hand afterwards.
                $rackHasLocation = SchemaHelper::hasColumn($pdo, 'racks', 'location_uuid');
                $rackHasFloor    = SchemaHelper::hasColumn($pdo, 'racks', 'floor');
                $hasLocations    = SchemaHelper::hasTable($pdo, 'locations');

                $locSelect = $rackHasLocation ? 'r.location_uuid' : 'NULL AS location_uuid';
                $floorSelect = $rackHasFloor ? 'r.floor' : 'NULL AS floor';
                $nameSelect = ($rackHasLocation && $hasLocations) ? 'l.name AS location_name' : 'NULL AS location_name';
                $locJoin = ($rackHasLocation && $hasLocations)
                    ? 'LEFT JOIN locations l ON l.location_uuid = r.location_uuid' : '';

                // 2026-09-20: a BLADE SLED mirrors its enclosure's start_u and
                // u_height, so four sleds in one FX2s read as four machines
                // stacked in the same two U and nothing says which chassis holds
                // them. These four columns are what lets the card group. All null
                // on a direct server, and probed for the same deploy-order reason
                // as the location columns above -- seeder 2026_09_03_003 is run by
                // hand.
                $hasEnclosures = SchemaHelper::hasTable($pdo, 'rack_enclosures')
                    && SchemaHelper::hasColumn($pdo, 'rack_servers', 'enclosure_uuid');

                $enclSelect = $hasEnclosures
                    ? 'rs.enclosure_uuid, rs.slot_index, e.name AS enclosure_name, e.model AS enclosure_model'
                    : 'NULL AS enclosure_uuid, NULL AS slot_index, NULL AS enclosure_name, NULL AS enclosure_model';
                $enclJoin = $hasEnclosures
                    ? 'LEFT JOIN rack_enclosures e ON e.enclosure_uuid = rs.enclosure_uuid' : '';

                $configUuids = array_column($configurations, 'config_uuid');
                $inClause = implode(',', array_fill(0, count($configUuids), '?'));
                $rackStmt = $pdo->prepare("
                    SELECT rs.config_uuid, rs.rack_uuid, rs.start_u, rs.u_height, r.name AS rack_name,
                           $locSelect, $floorSelect, $nameSelect,
                           $enclSelect
                    FROM rack_servers rs
                    LEFT JOIN racks r ON r.rack_uuid = rs.rack_uuid
                    $locJoin
                    $enclJoin
                    WHERE rs.config_uuid IN ($inClause)
                ");
                $rackStmt->execute($configUuids);
                foreach ($rackStmt->fetchAll(PDO::FETCH_ASSOC) as $placementRow) {
                    $placements[$placementRow['config_uuid']] = $placementRow;
                }
            } catch (Throwable $rackError) {
                error_log("Rack placement lookup for configuration list failed: " . $rackError->getMessage());
            }

            foreach ($configurations as &$config) {
                $placement = $placements[$config['config_uuid']] ?? null;
                $config['rack_uuid'] = $placement['rack_uuid'] ?? null;
                $config['rack_name'] = $placement['rack_name'] ?? null;
                $config['rack_start_u'] = isset($placement['start_u']) ? (int)$placement['start_u'] : null;
                $config['rack_u_height'] = isset($placement['u_height']) ? max(1, (int)$placement['u_height']) : null;
                $config['floor'] = $placement['floor'] ?? null;

                // Blade identity. A sled carries all four; a direct server all nulls,
                // which is what keeps its card byte-identical to what it renders today.
                $config['enclosure_uuid'] = $placement['enclosure_uuid'] ?? null;
                $config['enclosure_name'] = $placement['enclosure_name'] ?? null;
                $config['enclosure_model'] = $placement['enclosure_model'] ?? null;
                $config['slot_index'] = isset($placement['slot_index']) && $placement['slot_index'] !== null
                    ? (int)$placement['slot_index']
                    : null;

                // A RACKED server's location comes from its rack; an unracked one
                // keeps its own. Never both, so the card can never show two
                // different places for one machine.
                $config['location_uuid'] = $placement
                    ? ($placement['location_uuid'] ?? null)
                    : ($config['location_uuid'] ?? null);
                $config['location_name'] = $placement
                    ? ($placement['location_name'] ?? null)
                    : null;

                // Fall back to the legacy free-text column so a server that has
                // not been linked to a location row yet still shows a place.
                if (empty($config['location_name']) && !empty($config['location'])) {
                    $config['location_name'] = $config['location'];
                }
            }
            unset($config);
        }

        // Storage and memory summaries for the server cards. The list rows themselves
        // carry neither: a card that wants "2x 1.92TB NVMe" and "128/512GB" has to be
        // told the numbers, and asking the detail endpoint once per row to get them is
        // not an option. One grouped query over config_components -- the same
        // removed_at IS NULL / non-empty spec_uuid filter the type count above uses --
        // plus SpecRepository, whose uuid index parses each spec file ONCE for the whole
        // page rather than once per server.
        //
        // NUMBERS ONLY. Every string the card prints ("1.92TB", "128/512GB", "NVMe") is
        // formatted in the frontend, where the design lives.
        //
        // Guarded like the rack placement lookup above it: this is decoration, and an
        // unreadable spec file must not take the Servers list down. Absent keys render
        // as an em dash, which is also what the frontend shows during the ~20s the two
        // watchers can be out of step.
        if (!empty($configurations)) {
            try {
                $specRepoPath = __DIR__ . '/../../../core/models/components/SpecRepository.php';
                if (!class_exists('SpecRepository') && is_readable($specRepoPath)) {
                    require_once $specRepoPath;
                }
                if (!class_exists('SpecRepository')) {
                    throw new RuntimeException('SpecRepository unavailable');
                }
                $specRepo = SpecRepository::getInstance();

                // config_components stores one row per physical unit and has no quantity
                // column (ConfigReadRouter synthesises quantity => 1), so COUNT(*) is the
                // drive / module count.
                $configUuidsForSpecs = array_column($configurations, 'config_uuid');
                $inClause = implode(',', array_fill(0, count($configUuidsForSpecs), '?'));
                $specStmt = $pdo->prepare("
                    SELECT config_uuid, component_type, spec_uuid, COUNT(*) AS units
                    FROM config_components
                    WHERE removed_at IS NULL
                      AND spec_uuid IS NOT NULL AND spec_uuid <> ''
                      AND component_type IN ('storage', 'ram')
                      AND config_uuid IN ($inClause)
                    GROUP BY config_uuid, component_type, spec_uuid
                ");
                $specStmt->execute($configUuidsForSpecs);

                $storageByConfig = [];
                $memoryByConfig = [];
                foreach ($specStmt->fetchAll(PDO::FETCH_ASSOC) as $specRow) {
                    $configUuid = $specRow['config_uuid'];
                    $units = max(1, (int)$specRow['units']);
                    $spec = $specRepo->find($specRow['component_type'], (string)$specRow['spec_uuid']);
                    if (!is_array($spec)) {
                        continue;
                    }

                    if ($specRow['component_type'] === 'storage') {
                        $capacityGb = (int)($spec['capacity_GB'] ?? 0);
                        // On the backplane == not an M.2 stick. Every 2.5-inch,
                        // 2.5-inch U.2/U.3 and 3.5-inch drive sits in a bay; M.2 is
                        // internal. A spec-only test on purpose: the real connection
                        // validator is far too heavy to run per drive in a list.
                        $formFactor = (string)($spec['form_factor'] ?? '');
                        $bay = stripos($formFactor, 'M.2') !== 0;
                        $kind = storageKindFromSpec($spec);
                        $groupKey = $capacityGb . '|' . $kind . '|' . ($bay ? '1' : '0');
                        if (!isset($storageByConfig[$configUuid][$groupKey])) {
                            $storageByConfig[$configUuid][$groupKey] = [
                                'count' => 0,
                                'capacity_gb' => $capacityGb,
                                'kind' => $kind,
                                'bay' => $bay,
                            ];
                        }
                        $storageByConfig[$configUuid][$groupKey]['count'] += $units;
                        continue;
                    }

                    $moduleGb = (int)($spec['capacity_GB'] ?? 0);
                    if (!isset($memoryByConfig[$configUuid])) {
                        $memoryByConfig[$configUuid] = ['installed_gb' => 0, 'modules' => 0, 'type' => null];
                    }
                    $memoryByConfig[$configUuid]['installed_gb'] += $moduleGb * $units;
                    $memoryByConfig[$configUuid]['modules'] += $units;
                    if ($memoryByConfig[$configUuid]['type'] === null && !empty($spec['memory_type'])) {
                        $memoryByConfig[$configUuid]['type'] = (string)$spec['memory_type'];
                    }
                }

                foreach ($configurations as &$config) {
                    $configUuid = $config['config_uuid'];

                    // The board names itself and states the memory ceiling. Three of the
                    // 26 boards in ims-data carry no memory.max_capacity_TB -- those get
                    // a null max and the card prints the installed figure alone.
                    $boardSpec = !empty($config['motherboard_uuid'])
                        ? $specRepo->find('motherboard', (string)$config['motherboard_uuid'])
                        : null;
                    $config['motherboard_name'] = is_array($boardSpec)
                        ? specDisplayName($boardSpec)
                        : null;

                    $groups = array_values($storageByConfig[$configUuid] ?? []);
                    if (!empty($groups)) {
                        // Backplane first, then the biggest group, then the biggest
                        // drive: the card prints the first group and appends a "+" when
                        // there is more than one.
                        usort($groups, function ($a, $b) {
                            if ($a['bay'] !== $b['bay']) {
                                return $a['bay'] ? -1 : 1;
                            }
                            if ($a['count'] !== $b['count']) {
                                return $b['count'] <=> $a['count'];
                            }
                            return $b['capacity_gb'] <=> $a['capacity_gb'];
                        });
                        $config['storage_summary'] = [
                            'groups' => $groups,
                            'total_drives' => array_sum(array_column($groups, 'count')),
                        ];
                    } else {
                        $config['storage_summary'] = null;
                    }

                    $memory = $memoryByConfig[$configUuid] ?? null;
                    if ($memory !== null) {
                        $maxTb = is_array($boardSpec)
                            ? ($boardSpec['memory']['max_capacity_TB'] ?? null)
                            : null;
                        $config['memory_summary'] = [
                            'installed_gb' => (int)$memory['installed_gb'],
                            'max_gb' => is_numeric($maxTb) ? (int)round((float)$maxTb * 1024) : null,
                            'modules' => (int)$memory['modules'],
                            'type' => $memory['type'],
                        ];
                    } else {
                        $config['memory_summary'] = null;
                    }
                }
                unset($config);
            } catch (Throwable $summaryError) {
                error_log("Storage/memory summary for configuration list failed: " . $summaryError->getMessage());
            }
        }

        // The enclosure roster for the Servers list -- EVERY racked enclosure, not
        // only those with a sled on this page, because a blade chassis holding
        // nothing has no server_configurations row at all and would otherwise be
        // invisible on the page whose whole job is showing what is racked.
        //
        // Deliberately not RackEnclosure::listForRack(): that is per-rack and
        // resolves a component count and a chassis name for every bay, none of
        // which is printed here. Two flat queries for the whole page instead.
        //
        // Numbers and identifiers only -- every string the section prints is
        // formatted in the frontend, like storage_summary above.
        //
        // Guarded like the two lookups above it, and for the same reason: an
        // unreadable rack table must not take the Servers list down. An absent
        // key renders as zero sections, which is exactly today's flat grid.
        $enclosures = [];
        try {
            if (SchemaHelper::hasTable($pdo, 'rack_enclosures')) {
                $rackHasLocation = SchemaHelper::hasColumn($pdo, 'racks', 'location_uuid');
                $rackHasFloor    = SchemaHelper::hasColumn($pdo, 'racks', 'floor');
                $hasLocations    = SchemaHelper::hasTable($pdo, 'locations');

                $eFloorSelect = $rackHasFloor ? 'r.floor' : 'NULL AS floor';
                $eNameSelect = ($rackHasLocation && $hasLocations) ? 'l.name AS location_name' : 'NULL AS location_name';
                $eLocJoin = ($rackHasLocation && $hasLocations)
                    ? 'LEFT JOIN locations l ON l.location_uuid = r.location_uuid' : '';

                $enclStmt = $pdo->query("
                    SELECT e.enclosure_uuid, e.name, e.model, e.serial_number, e.rack_uuid,
                           e.start_u, e.u_height, e.slot_rows, e.slot_cols,
                           r.name AS rack_name, $eFloorSelect, $eNameSelect
                    FROM rack_enclosures e
                    LEFT JOIN racks r ON r.rack_uuid = e.rack_uuid
                    $eLocJoin
                    ORDER BY e.rack_uuid, e.start_u
                ");

                $usedStmt = $pdo->query("
                    SELECT enclosure_uuid, COUNT(*) AS slots_used
                    FROM rack_servers
                    WHERE enclosure_uuid IS NOT NULL
                    GROUP BY enclosure_uuid
                ");
                $usedByEnclosure = [];
                foreach ($usedStmt->fetchAll(PDO::FETCH_ASSOC) as $usedRow) {
                    $usedByEnclosure[$usedRow['enclosure_uuid']] = (int)$usedRow['slots_used'];
                }

                foreach ($enclStmt->fetchAll(PDO::FETCH_ASSOC) as $enclRow) {
                    // slot_count comes from the geometry SNAPSHOT taken when the
                    // enclosure was racked, never from re-reading the chassis spec:
                    // a spec edit must not silently change how many bays an already
                    // racked chassis claims to have.
                    $startU = (int)$enclRow['start_u'];
                    $uHeight = max(1, (int)$enclRow['u_height']);
                    $slotCount = max(1, (int)$enclRow['slot_rows']) * max(1, (int)$enclRow['slot_cols']);
                    $enclosures[] = [
                        'enclosure_uuid' => $enclRow['enclosure_uuid'],
                        'name' => $enclRow['name'],
                        'model' => $enclRow['model'],
                        'serial_number' => $enclRow['serial_number'],
                        'rack_uuid' => $enclRow['rack_uuid'],
                        'rack_name' => $enclRow['rack_name'],
                        'location_name' => $enclRow['location_name'] ?? null,
                        'floor' => $enclRow['floor'] ?? null,
                        'start_u' => $startU,
                        'u_height' => $uHeight,
                        'end_u' => $startU + $uHeight - 1,
                        'slot_count' => $slotCount,
                        'slots_used' => $usedByEnclosure[$enclRow['enclosure_uuid']] ?? 0,
                    ];
                }
            }
        } catch (Throwable $enclosureError) {
            error_log("Enclosure roster for configuration list failed: " . $enclosureError->getMessage());
            $enclosures = [];
        }

        // Get total count
        $countStmt = $pdo->prepare("
            SELECT COUNT(*) as total
            FROM server_configurations sc
            $whereClause
        ");
        foreach ($filterParams as $name => $value) {
            $countStmt->bindValue($name, $value, PDO::PARAM_INT);
        }
        $countStmt->execute();
        $totalCount = (int)($countStmt->fetch(PDO::FETCH_ASSOC)['total'] ?? 0);

        send_json_response(1, 1, 200, "Configurations retrieved successfully", [
            'configurations' => $configurations,
            'enclosures' => $enclosures,
            'pagination' => [
                'total' => $totalCount,
                'limit' => $limit,
                'offset' => $offset,
                'has_more' => ($offset + $limit) < $totalCount
            ]
        ]);

    } catch (Throwable $e) {
        error_log("Error listing configurations: " . $e->getMessage());
        error_log("Stack trace: " . $e->getTraceAsString());
        send_json_response(0, 1, 500, "Failed to list configurations");
    }
}

/**
 * The bus a drive speaks, as one word: NVMe, SAS, SATA -- or null when the spec
 * says neither.
 *
 * Read off subtype AND interface together because neither alone is enough: subtype
 * "U.2 SSD" names no bus, and interface "PCIe NVMe 3.0" spells NVMe in the other
 * order from "NVMe PCIe 4.0". NVMe is tested first, since "M.2 NVMe SSD" would
 * otherwise never reach it past a SATA-looking sibling.
 *
 * Used by the Servers list card summary only -- nothing validates on this.
 */
function storageKindFromSpec(array $spec) {
    $haystack = strtolower(trim(
        (string)($spec['subtype'] ?? '') . ' ' . (string)($spec['interface'] ?? '')
    ));
    if ($haystack === '') {
        return null;
    }
    if (strpos($haystack, 'nvme') !== false || strpos($haystack, 'pcie') !== false) {
        return 'NVMe';
    }
    if (strpos($haystack, 'sas') !== false) {
        return 'SAS';
    }
    if (strpos($haystack, 'sata') !== false) {
        return 'SATA';
    }
    return null;
}

/**
 * "MSI B550M PRO-VDH WIFI" -- the brand SpecRepository::enrich() attaches, plus the
 * model, without repeating a brand the model already carries.
 */
function specDisplayName(array $spec) {
    $brand = trim((string)($spec['brand'] ?? $spec['manufacturer'] ?? ''));
    $model = trim((string)($spec['model'] ?? ''));
    if ($model === '') {
        return $brand !== '' ? $brand : null;
    }
    if ($brand === '' || stripos($model, $brand) === 0) {
        return $model;
    }
    return $brand . ' ' . $model;
}

/**
 * Order components so each type is installed only after the types it depends on.
 *
 * Mirrors ComponentInstaller.INSTALL_ORDER in
 * IMS-Frontend/assets/js/server/component-installer.js. Keep the two identical --
 * they install the same bundles, and a build that succeeds through one and fails
 * through the other is a bug in whichever drifted.
 *
 * Stable: entries of the same type keep the order they were given in.
 *
 * @param array[] $components entries carrying 'component_type'
 * @return array[]
 */
function sortComponentsForInstall(array $components) {
    static $order = [
        'motherboard', 'chassis', 'cpu', 'ram',
        // risercard BEFORE the cards that sit on it: four platform boards
        // (HPE DL360 Gen9, DL380 Gen10, DL325 Gen10 Plus v2, Dell R630) declare
        // only expansion_slots.riser_slots and no pcie_slots at all, so on those
        // platforms every card is refused for want of a PCIe slot that only an
        // installed riser can provide. PCIe cards BEFORE storage: on a board without
        // M.2 slots the adapter card holds the M.2 drives, which are refused without it.
        'risercard', 'pciecard', 'storage', 'caddy', 'nic', 'hbacard',
        // sfp last: it needs its parent NIC to already be in the configuration.
        'sfp',
    ];
    $rank = array_flip($order);
    $indexed = [];
    foreach ($components as $i => $component) {
        $indexed[] = ['i' => $i, 'c' => $component];
    }
    usort($indexed, function ($a, $b) use ($rank, $order) {
        $ra = $rank[$a['c']['component_type'] ?? ''] ?? count($order);
        $rb = $rank[$b['c']['component_type'] ?? ''] ?? count($order);
        return $ra === $rb ? $a['i'] <=> $b['i'] : $ra <=> $rb;
    });
    return array_column($indexed, 'c');
}

/**
 * Import virtual server configuration to real configuration
 * Creates a new real server with available components from the virtual config
 */
function handleImportVirtual($serverBuilder, $user) {
    global $pdo;

    $virtualConfigUuid = $_POST['virtual_config_uuid'] ?? '';
    $serverName   = trim($_POST['server_name'] ?? '');
    $description  = trim($_POST['description'] ?? '');
    $serialNumber = trim($_POST['serial_number'] ?? '');
    $locationUuid = trim($_POST['location_uuid'] ?? '');

    // An import produces a PHYSICAL server, so it is placed at creation like any
    // other (F-01). rack_position is still never accepted from the client: it is
    // derived from the real placement in rack_servers.
    requireServerCreationService();

    // Validate required parameters
    if (empty($virtualConfigUuid)) {
        send_json_response(0, 1, 400, "Virtual configuration UUID is required");
    }

    if (empty($serverName)) {
        send_json_response(0, 1, 400, "Server name is required for the real configuration");
    }

    try {
        // Step 1: Validate virtual config exists and is actually virtual
        $virtualConfig = ServerConfiguration::loadByUuid($pdo, $virtualConfigUuid);
        if (!$virtualConfig) {
            send_json_response(0, 1, 404, "Virtual configuration not found");
        }

        if (!$virtualConfig->get('is_virtual')) {
            send_json_response(0, 1, 400, "Configuration is not a virtual configuration");
        }

        // Can this actor SEE the source config? (F-06, 2026-09-13)
        //
        // This used to escalate on server.create -- the very permission
        // permission_map.php already requires to reach import-virtual -- so the
        // ownership half could never fail for anyone who got here, and any
        // builder could import a virtual config belonging to someone else.
        // userCanActOnConfig() is the same owner / view_all / scoped-grant policy
        // every other config read on this endpoint uses.
        if (!userCanActOnConfig($pdo, $virtualConfig, $user['id'], 'server.view_all')) {
            send_json_response(0, 1, 403, "Insufficient permissions to import this configuration");
        }

        // Step 2: Get all components from virtual config
        $components = $serverBuilder->getConfigComponents($virtualConfigUuid);
        if (!$components || empty($components)) {
            send_json_response(0, 1, 400, "Virtual configuration has no components to import");
        }

        // Boards and chassis are normally stocked inside a compute platform's box, not
        // on their own. Starting without them left a real server with no board and the
        // rest of the parts added unchecked, so refuse before anything is created.
        $notLoose = [];
        foreach ($components as $component) {
            if (in_array($component['component_type'], ['motherboard', 'chassis'], true)
                && !$serverBuilder->findAvailableComponent($component['component_type'], $component['uuid'])) {
                $notLoose[] = $component['component_type'];
            }
        }
        if ($notLoose) {
            $platformName = trim((string)$virtualConfig->get('platform_name'));
            send_json_response(0, 1, 409, 'The ' . implode(' and ', array_unique($notLoose)) . ' of this build '
                . (count(array_unique($notLoose)) > 1 ? 'are' : 'is') . ' not in stock separately. Create the server, install '
                . ($platformName !== '' ? $platformName : 'its compute platform') . ' on it, then add the other parts.',
                ['error_type' => 'platform_needed', 'platform_version_uuid' => $virtualConfig->get('platform_version_uuid') ?: null]);
        }

        // SFP modules sit in a port of a card the new build does not have yet, so they are
        // not copied. Said in the answer, not dropped.
        $sfpStmt = $pdo->prepare("SELECT spec_uuid FROM config_components
            WHERE config_uuid = ? AND component_type = 'sfp' AND removed_at IS NULL ORDER BY id");
        $sfpStmt->execute([$virtualConfigUuid]);
        $skippedSfps = $sfpStmt->fetchAll(PDO::FETCH_COLUMN);

        // Step 3: Create the real configuration through the one creation path.
        //
        // This used to be a THIRD hand-written INSERT with its own idea of what a
        // server needs, which is how it acquired the same status_v2 omission
        // ServerBuilder::createConfiguration() had (F-21) and why it could
        // produce a physical server with no site, no rack and no serial.
        //
        // AN IMPORT IS A PHYSICAL BUILD -- it hardcoded is_virtual = 0 then, and
        // the service is told the same now -- so it answers to the same rules as
        // the Create Server form: a site, a destination and a serial, or it is
        // refused. The old "no operator is standing in front of a box" argument
        // for skipping the serial does not survive the placement rule: whoever
        // names the rack and U this machine occupies is looking at it.
        $pdo->beginTransaction();

        $creation = ServerCreationService::create($pdo, $serverBuilder, [
            'server_name'    => $serverName,
            'description'    => $description,
            'is_virtual'     => false,
            'serial_number'  => $serialNumber,
            'location_uuid'  => $locationUuid,
            'rack_uuid'      => $_POST['rack_uuid']      ?? '',
            'start_u'        => $_POST['start_u']        ?? '',
            'enclosure_uuid' => $_POST['enclosure_uuid'] ?? '',
            'slot_index'     => $_POST['slot_index']     ?? '',
            'u_height'       => $_POST['u_height']       ?? '',
        ], [
            'user_id' => $user['id'],
            'reason'  => 'Server imported from template',
        ]);

        if (!$creation['success']) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            send_json_response(0, 1, $creation['code'], $creation['message']);
        }

        $realConfigUuid = $creation['data']['config_uuid'];

        // Step 4: Attempt to add each component from virtual to real config,
        // IN DEPENDENCY ORDER.
        //
        // getConfigComponents() returns rows in ConfigReadRouter::LEGACY_TYPE_ORDER --
        // cpu, ram, storage, caddy, nic, hbacard, MOTHERBOARD, chassis, riser,
        // pciecard, sfp -- so the board arrived seventh. Every capacity and
        // compatibility rule short-circuits on "no motherboard", so the CPUs, RAM and
        // NICs ahead of it were installed with NO slot planned and NO capacity check
        // at all, and nothing re-plans them once the board lands. An import could
        // therefore produce a configuration the same rules would have refused to build
        // by hand, one component at a time.
        //
        // This is the frontend's ComponentInstaller.INSTALL_ORDER
        // (IMS-Frontend/assets/js/server/component-installer.js) mirrored server-side.
        // The two MUST stay in step: they install the same bundles.
        $importedComponents = [];
        $warnings = [];
        $components = sortComponentsForInstall($components);

        foreach ($components as $component) {
            $componentType = $component['component_type'];
            $uuid = $component['uuid'];

            // Find available component in inventory
            $availableComponent = $serverBuilder->findAvailableComponent($componentType, $uuid);

            if ($availableComponent) {
                // Component is available - add it to real config
                // NO SERIAL PIN. This used to pass $availableComponent['SerialNumber'],
                // which AddComponentCommand::lockAndCheckComponent() turns into
                // `WHERE UUID = ? AND SerialNumber = ?`. Two failures followed:
                //   * serial-less stock (SerialNumber NULL, addressed by AssetTag)
                //     matched nothing and every such entry warned 'import_failed';
                //   * for quantity N, all N dispatches targeted the SAME serial, so
                //     insert()'s ON DUPLICATE KEY reused one row and N units silently
                //     became 1 -- contradicting the comment right below this block.
                // Without the pin each dispatch claims the next available unit, which
                // is exactly what that comment already promised.
                $options = [
                    'quantity' => $component['quantity'] ?? 1,
                ];

                // Add slot_position for PCIe cards if present. A slot behind a riser is named
                // after that riser's row in the OTHER build, so it is planned again here.
                if (isset($component['slot_position'])
                    && !preg_match('/^riser_.+_pcie_/i', (string)$component['slot_position'])) {
                    $options['slot_position'] = $component['slot_position'];
                }

                // BaseCommand uses the nestable ownTransaction pattern: inside this
                // handler's outer transaction it neither begins nor rolls back, so a
                // CommandFailed propagates here without destroying the import. Some
                // refusals come after the command has written its row, so each unit has
                // its own savepoint: a refused unit leaves nothing behind.
                //
                // A command adds exactly ONE unit, so an import entry carrying
                // quantity N maps to N sequential dispatches, the same way
                // handleAddComponent does it -- each dispatch re-locks the UUID's
                // inventory rows and naturally claims the next available unit.
                require_once __DIR__ . '/../../../core/models/commands/AddComponentCommand.php';
                $importQuantity = max(1, (int)($options['quantity'] ?? 1));
                $boundSerials = [];
                try {
                    for ($unit = 0; $unit < $importQuantity; $unit++) {
                        $pdo->exec('SAVEPOINT import_unit');
                        $importCommand = new AddComponentCommand(
                            $pdo,
                            $realConfigUuid,
                            $componentType,
                            $uuid,
                            $options,
                            (int)$user['id']
                        );
                        $importCommand->execute();
                        $bound = $importCommand->boundUnit();
                        if ($bound !== null) {
                            $boundSerials[] = $bound['serial_number'];
                        }
                    }
                    $addResult = ['success' => true];
                } catch (CommandFailed $importFailure) {
                    $pdo->exec('ROLLBACK TO SAVEPOINT import_unit');
                    $addResult = ['success' => false, 'message' => $importFailure->getMessage()];
                }

                // Units bound before a refusal are in the build and stay in it.
                if ($addResult['success'] || $boundSerials) {
                    $importedComponents[] = [
                        'component_type' => $componentType,
                        'uuid' => $uuid,
                        // What the command actually bound, under its lock -- the
                        // lookup above is unlocked and may have named another unit.
                        'serial_number' => $boundSerials[0] ?? null,
                        'serial_numbers' => $boundSerials,
                        'status' => 'imported'
                    ];
                }
                if (!$addResult['success']) {
                    // Add component failed due to compatibility or other reasons
                    $warnings[] = [
                        'component_type' => $componentType,
                        'uuid' => $uuid,
                        'reason' => 'import_failed',
                        'details' => $addResult['message'] ?? 'Failed to add component to real configuration'
                    ];
                }
            } else {
                // Component not available in inventory
                $warnings[] = [
                    'component_type' => $componentType,
                    'uuid' => $uuid,
                    'reason' => 'not_available',
                    'details' => 'No available components found in inventory'
                ];
            }
        }

        $pdo->commit();

        foreach ($skippedSfps as $sfpUuid) {
            $warnings[] = [
                'component_type' => 'sfp',
                'uuid' => $sfpUuid,
                'reason' => 'not_copied',
                'details' => 'SFP modules are not copied. Add this one into a port of the new server.'
            ];
        }

        // Step 5: Prepare summary
        $totalComponents = count($components) + count($skippedSfps);
        $importedCount = count($importedComponents);
        $missingCount = count($warnings);

        $message = "Virtual configuration imported successfully";
        if ($missingCount > 0) {
            $message .= ", but $missingCount component(s) were not added";
        }

        send_json_response(1, 1, 200, $message, [
            'real_config_uuid' => $realConfigUuid,
            'virtual_config_uuid' => $virtualConfigUuid,
            'server_name' => $serverName,
            'imported_components' => $importedComponents,
            'warnings' => $warnings,
            'summary' => [
                'total_components' => $totalComponents,
                'imported' => $importedCount,
                'missing' => $missingCount
            ]
        ]);

    } catch (Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log("Error importing virtual configuration: " . $e->getMessage());
        send_json_response(0, 1, 500, "Failed to import virtual configuration");
    }
}

/**
 * Finalize server configuration
 */
function handleFinalizeConfiguration($serverBuilder, $user) {
    global $pdo;

    $configUuid = $_POST['config_uuid'] ?? '';
    $finalNotes = trim($_POST['notes'] ?? '');
    
    if (empty($configUuid)) {
        send_json_response(0, 1, 400, "Configuration UUID is required");
    }
    
    try {
        $config = ServerConfiguration::loadByUuid($pdo, $configUuid);
        if (!$config) {
            send_json_response(0, 1, 404, "Server configuration not found");
        }

        // Block finalization of virtual configs
        if ($config->get('is_virtual')) {
            // No screen converts a test build (server-import-virtual is API only), so the
            // message says what the person can do.
            send_json_response(0, 1, 400, "This is a test build: it holds no real parts, so it cannot be finalized. Create a real server and add the parts there.");
        }

        // Check permissions
        if (!userCanActOnConfig($pdo, $config, $user['id'], 'server.finalize', false)) {
            send_json_response(0, 1, 403, "Insufficient permissions to finalize this configuration");
        }
        
        // U-C.5 / P9: finalize has exactly ONE comprehensive validation site.
        // TransitionStatusCommand runs the full Trigger::FINALIZE evaluation
        // INSIDE the row lock (closing V-1 structurally), so the unlocked
        // API-layer pre-check that used to sit here -- and the shadow logging
        // that compared the two -- are gone. finalizeConfiguration() below
        // delegates to that command.

        $result = $serverBuilder->finalizeConfiguration($configUuid, $finalNotes, $user['id']);

        if ($result['success']) {
            $configId = $config->get('id');
            $serverName = $config->get('server_name');
            $logResult = logActivity($pdo, $user['id'], 'Server created', 'server', $configId,
                "Created server config $configUuid with name: $serverName");
            send_json_response(1, 1, 200, "Configuration finalized successfully", [
                'config_uuid' => $configUuid,
                'finalization_details' => $result,
                'configuration_status' => 3,
                'configuration_status_text' => 'Finalized'
            ]);
        } else {
            send_json_response(0, 1, 400, $result['message'] ?? "Failed to finalize configuration");
        }
        
    } catch (Exception $e) {
        error_log("Error finalizing configuration: " . $e->getMessage());
        send_json_response(0, 1, 500, "Failed to finalize configuration");
    }
}

/**
 * Delete server configuration
 */
function handleDeleteConfiguration($serverBuilder, $user) {
    global $pdo;
    
    $configUuid = $_POST['config_uuid'] ?? '';
    
    if (empty($configUuid)) {
        send_json_response(0, 1, 400, "Configuration UUID is required");
    }
    
    try {
        $config = ServerConfiguration::loadByUuid($pdo, $configUuid);
        if (!$config) {
            send_json_response(0, 1, 404, "Server configuration not found");
        }
        
        // Check permissions
        // Someone else's build: server.delete got the caller this far and covers their own only.
        // Deleting is not a smaller thing than editing, so it needs that right as well.
        if (!userCanActOnConfig($pdo, $config, $user['id'], 'server.delete_all', false)
            || !userCanActOnConfig($pdo, $config, $user['id'], 'server.edit_all', false)) {
            send_json_response(0, 1, 403, "Insufficient permissions to delete this configuration");
        }
        
        // Prevent deletion of finalized configurations unless admin
        if ($config->get('configuration_status') == 3 && !hasPermission($pdo, 'server.delete_finalized', $user['id'])) {
            send_json_response(0, 1, 403, "Cannot delete finalized configurations");
        }
        
        // Deleting a server that still holds components is refused by default
        // (409), so the release is never a silent side effect. `force` is the
        // caller's explicit "yes, release them too" — the UI sends it only after
        // a second confirmation that names what will be freed. It needs no extra
        // permission: whoever is allowed to delete this configuration is allowed
        // to release the components it holds, and the two ownership/finalized
        // gates above already ran.
        $force = filter_var($_POST['force'] ?? false, FILTER_VALIDATE_BOOLEAN);

        $result = $serverBuilder->deleteConfiguration($configUuid, $force, $user['id']);

        if ($result['success']) {
            $releasedCount = $result['components_released'] ?? 0;

            // Its recorded IPs go with it (no FK -- see seeder 2026_09_24_001).
            if (SchemaHelper::hasTable($pdo, 'server_ip_addresses')) {
                try {
                    $pdo->prepare("DELETE FROM server_ip_addresses WHERE config_uuid = ?")->execute([$configUuid]);
                } catch (Throwable $ipError) {
                    error_log("Deleting IPs of server $configUuid failed: " . $ipError->getMessage());
                }
            }

            logActivity($pdo, $user['id'], 'Server deleted', 'server', $config->get('id'),
                "Deleted server config $configUuid, released $releasedCount components");

            send_json_response(1, 1, 200, "Configuration deleted successfully", [
                'components_released' => $result['components_released']
            ]);
        } elseif (($result['reason'] ?? null) === 'components_installed') {
            // 409: the request is valid, the server's state just doesn't allow it
            // yet. The frontend renders this as an actionable warning, not an error.
            send_json_response(0, 1, 409, $result['message'], [
                'reason' => 'components_installed',
                'installed_total' => $result['installed_total'] ?? 0,
                'installed_components' => $result['installed_components'] ?? []
            ]);
        } else {
            send_json_response(0, 1, 400, $result['message'] ?? "Failed to delete configuration");
        }
        
    } catch (Exception $e) {
        error_log("Error deleting configuration: " . $e->getMessage());
        send_json_response(0, 1, 500, "Failed to delete configuration");
    }
}

/**
 * Get the activity log (change history) for a single server configuration.
 *
 * Reads the shared inventory_log table filtered to this server's entries
 * (component_type = 'server', component_id = the config's numeric id). Server
 * actions are already recorded here by logActivity() — add/remove component,
 * create/finalize, delete — so this is purely a scoped read of that data.
 * Mirrors the query shape used by dashboard-get-logs.
 */
function handleGetServerLogs($serverBuilder, $user) {
    global $pdo;

    $configUuid = $_POST['config_uuid'] ?? $_GET['config_uuid'] ?? '';

    if (empty($configUuid)) {
        send_json_response(0, 1, 400, "Configuration UUID is required");
    }

    try {
        $config = ServerConfiguration::loadByUuid($pdo, $configUuid);
        if (!$config) {
            send_json_response(0, 1, 404, "Server configuration not found");
        }

        // The same policy get-config applies. [M-02] A server's log carries actor
        // identities, IP addresses and free-text notes about the machine; a
        // `server.view` holder who cannot open someone else's build could still
        // read its whole history by naming its UUID. Reading a config's history
        // is reading the config.
        if (!userCanActOnConfig($pdo, $config, $user['id'], 'server.view_all')) {
            send_json_response(0, 1, 403, "Insufficient permissions to view this configuration");
        }

        $configId = $config->get('id');

        // Clamp pagination the same way dashboard-get-logs does.
        $limit = max(1, min(200, (int)($_POST['limit'] ?? $_GET['limit'] ?? 50)));
        $offset = max(0, (int)($_POST['offset'] ?? $_GET['offset'] ?? 0));

        $stmt = $pdo->prepare("
            SELECT il.id, il.user_id, u.username, il.component_type, il.component_id,
                   il.action, il.notes, il.ip_address, il.created_at
            FROM inventory_log il
            LEFT JOIN users u ON il.user_id = u.id
            WHERE il.component_type = 'server' AND il.component_id = :config_id
            ORDER BY il.created_at DESC
            LIMIT :limit OFFSET :offset
        ");
        $stmt->bindValue(':config_id', $configId, PDO::PARAM_INT);
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();
        $logs = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $countStmt = $pdo->prepare("
            SELECT COUNT(*) FROM inventory_log
            WHERE component_type = 'server' AND component_id = :config_id
        ");
        $countStmt->bindValue(':config_id', $configId, PDO::PARAM_INT);
        $countStmt->execute();
        $total = (int)$countStmt->fetchColumn();

        send_json_response(1, 1, 200, "Server activity logs retrieved", [
            'logs' => $logs,
            'pagination' => ['total' => $total, 'limit' => $limit, 'offset' => $offset]
        ]);

    } catch (Exception $e) {
        error_log("Error getting server logs: " . $e->getMessage());
        send_json_response(0, 1, 500, "Failed to retrieve server activity logs");
    }
}

/**
 * Get available components for selection
 */
function handleGetAvailableComponents($user) {
    global $pdo;

    $configUuid = $_GET['config_uuid'] ?? $_POST['config_uuid'] ?? '';
    $componentType = $_GET['component_type'] ?? $_POST['component_type'] ?? '';
    // The frontend sends `include_in_use` (server-api.js:251); this handler only ever
    // read `available_only`, so that toggle did nothing at all. Both spellings are
    // accepted now, with include_in_use read as the inverse it means.
    if (isset($_GET['include_in_use']) || isset($_POST['include_in_use'])) {
        $availableOnly = !filter_var(
            $_GET['include_in_use'] ?? $_POST['include_in_use'], FILTER_VALIDATE_BOOLEAN
        );
    } else {
        $availableOnly = filter_var($_GET['available_only'] ?? $_POST['available_only'] ?? true, FILTER_VALIDATE_BOOLEAN);
    }
    $limit = max(1, min(200, (int)($_GET['limit'] ?? $_POST['limit'] ?? 50)));

    if (empty($componentType)) {
        send_json_response(0, 1, 400, "Component type is required");
    }

    try {
        // Continue with existing component listing logic
        $components = getAvailableComponents($pdo, $componentType, $availableOnly, $limit);
        $count = getComponentCount($pdo, $componentType);

        $responseData = [
            'component_type' => $componentType,
            'components' => $components,
            'counts' => $count,
            'available_only' => $availableOnly,
            'total_returned' => count($components)
        ];

        // Configuration context. $configSummary and $allowedTypes were NEVER ASSIGNED
        // anywhere in this function, so with a config_uuid supplied this emitted two
        // null keys and logged an "undefined variable" notice on every call. Report
        // what the handler can actually establish -- what the configuration already
        // holds -- instead of two nulls.
        if ($configUuid) {
            $config = ServerConfiguration::loadByUuid($pdo, $configUuid);
            // That summary says what is inside someone's build, so it is gated by
            // the same policy as opening the build. [M-02] The available-stock
            // list above is not: it is shared inventory, which is the point of
            // this endpoint. A caller who cannot see the config simply gets the
            // stock list without the summary, rather than a refusal.
            if ($config && userCanActOnConfig($pdo, $config, $user['id'], 'server.view_all')) {
                $responseData['configuration_summary'] =
                    (new ServerBuilder($pdo))->summarizeInstalledComponents($configUuid, $config->getData());
            }
        }

        send_json_response(1, 1, 200, "Available components retrieved successfully", $responseData);

    } catch (Exception $e) {
        error_log("Error getting available components: " . $e->getMessage());
        send_json_response(0, 1, 500, "Failed to get available components");
    }
}

/**
 * FIXED: Validate server configuration - Updated with proper compatibility scoring and warnings
 */
function handleValidateConfiguration($serverBuilder, $user) {
    global $pdo;

    $configUuid = $_POST['config_uuid'] ?? $_GET['config_uuid'] ?? '';

    if (empty($configUuid)) {
        send_json_response(0, 1, 400, "Configuration UUID is required");
    }

    try {
        // Load configuration to verify it exists
        $config = ServerConfiguration::loadByUuid($pdo, $configUuid);
        if (!$config) {
            send_json_response(0, 1, 404, "Server configuration not found");
        }

        // Check permissions
        if (!userCanActOnConfig($pdo, $config, $user['id'], 'server.view_all')) {
            send_json_response(0, 1, 403, "Insufficient permissions to validate this configuration");
        }

        // Use the NEW comprehensive validation method
        // U-D.2: one validation authority. The registry that decides an add,
        // a removal and a finalize now also answers this endpoint, so the
        // 'validates clean but refuses to finalize' divergence is structurally
        // impossible rather than merely unobserved.
        require_once __DIR__ . '/../../../core/models/validation/ValidateConfigService.php';
        $validation = ValidateConfigService::evaluate($pdo, $configUuid);

        // Update database with validation results
        try {
            $stmt = $pdo->prepare("
                UPDATE server_configurations
                SET validation_results = ?,
                    updated_at = NOW()
                WHERE config_uuid = ?
            ");
            $stmt->execute([
                json_encode($validation),
                $configUuid
            ]);
        } catch (Exception $dbError) {
            error_log("Failed to update validation results in database: " . $dbError->getMessage());
            // Don't fail the entire request if DB update fails
        }

        // Determine response message based on validation result
        $message = $validation['valid']
            ? "Configuration validation passed"
            : "Configuration validation failed";

        send_json_response(1, 1, 200, $message, [
            'config_uuid' => $configUuid,
            'validation' => $validation
        ]);

    } catch (Exception $e) {
        error_log("Error validating configuration: " . $e->getMessage());
        error_log("Stack trace: " . $e->getTraceAsString());
        send_json_response(0, 1, 500, "Failed to validate configuration");
    }
}

/**
 * Get compatible components for a server configuration - ENHANCED Implementation per Important-fix requirements
 * This endpoint finds components compatible with an existing server configuration's motherboard
 */
function handleGetCompatible($serverBuilder, $user) {
    global $pdo;

    // Parse parameters
    $configUuid = $_GET['config_uuid'] ?? $_POST['config_uuid'] ?? '';
    $componentType = $_GET['component_type'] ?? $_POST['component_type'] ?? '';
    $availableOnly = filter_var($_GET['available_only'] ?? $_POST['available_only'] ?? true, FILTER_VALIDATE_BOOLEAN);
    // Optional: which installed NIC an SFP would be anchored to. Without it the listing
    // tries every installed NIC and reports the first that passes.
    $parentNicUuid = $_GET['parent_nic_uuid'] ?? $_POST['parent_nic_uuid'] ?? null;

    // Validate required parameters
    if (empty($configUuid)) {
        send_json_response(0, 1, 400, "Configuration UUID is required");
    }

    if (empty($componentType)) {
        send_json_response(0, 1, 400, "Component type is required");
    }

    // Validate component type
    $validComponentTypes = ['chassis', 'cpu', 'motherboard', 'ram', 'storage', 'nic', 'caddy', 'pciecard', 'risercard', 'hbacard', 'sfp'];
    if (!in_array($componentType, $validComponentTypes)) {
        send_json_response(0, 1, 400, "Invalid component type. Must be one of: " . implode(', ', $validComponentTypes));
    }

    try {
        // Check permissions
        $config = ServerConfiguration::loadByUuid($pdo, $configUuid);
        if (!$config) {
            send_json_response(0, 1, 404, "Server configuration not found");
        }

        if (!userCanActOnConfig($pdo, $config, $user['id'], 'server.view_all')) {
            send_json_response(0, 1, 403, "Insufficient permissions to view this configuration");
        }

        // Delegate to ServerBuilder
        $result = $serverBuilder->getCompatibleComponents(
            $configUuid,
            $componentType,
            [
                'available_only' => $availableOnly,
                'include_debug' => true,
                'parent_nic_uuid' => $parentNicUuid
            ]
        );

        if (!$result['success']) {
            send_json_response(0, 1, 400, $result['message']);
        }

        // Format response
        send_json_response(1, 1, 200, $result['message'], [
            'data' => [
                'config_uuid' => $configUuid,
                'component_type' => $componentType,
                // Faults the build already has that refuse every add until they are put right.
                'build_blockers' => $result['build_blockers'] ?? [],
                'compatible_components' => $result['compatible_components'],
                // JSON-001: the same answer grouped by MODEL, added alongside the per-unit
                // list rather than replacing it. 53 compatible RAM units on a live build are
                // 11 actual choices. Null-coalesced because this handler and ServerBuilder
                // deploy as separate files about twenty seconds apart, so one of them is
                // briefly older than the other on every save.
                'compatible_models' => $result['compatible_models'] ?? [],
                'total_compatible_models' => $result['total_compatible_models'] ?? 0,
                'incompatible_components' => $result['incompatible_components'],
                'total_compatible' => count($result['compatible_components']),
                'total_compatible_and_available' => $result['totals']['compatible_and_available'],
                'total_compatible_but_unavailable' => $result['totals']['compatible_but_unavailable'],
                'total_incompatible' => $result['totals']['incompatible'],
                'total_found' => $result['totals']['total_found'],
                'filters_applied' => $result['filters_applied'],
                'existing_components_summary' => [
                    'total_existing' => 0,
                    'types' => []
                ],
                'compatibility_summary' => $result['compatibility_summary'],
                'debug_info' => $result['debug_info'],
                'inventory_summary' => $result['inventory_summary']
            ]
        ]);

    } catch (Exception $e) {
        error_log("Error getting compatible components: " . $e->getMessage());
        send_json_response(0, 1, 500, "Failed to get compatible components");
    }
}

// Helper Functions

/**
 * Helper function to get component details
 */
function getComponentDetails($pdo, $componentType, $componentUuid) {
    $tableMap = $GLOBALS['_serverComponentTableMap'];

    if (!isset($tableMap[$componentType])) {
        return null;
    }

    $table = $tableMap[$componentType];

    try {
        $stmt = $pdo->prepare("SELECT * FROM $table WHERE UUID = ?");
        $stmt->execute([$componentUuid]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        error_log("Error getting component details: " . $e->getMessage());
        return null;
    }
}

/**
 * Helper function to get configuration status text
 */
function getConfigurationStatusText($statusCode) {
    $statusMap = [
        0 => 'Draft',
        1 => 'Validated',
        2 => 'Building',
        3 => 'Finalized'
    ];

    return $statusMap[$statusCode] ?? 'Unknown';
}

/**
 * Helper function to get available components
 */
function getAvailableComponents($pdo, $componentType, $availableOnly = true, $limit = 50) {
    $tableMap = $GLOBALS['_serverComponentTableMap'];
    
    if (!isset($tableMap[$componentType])) {
        return [];
    }
    
    $table = $tableMap[$componentType];
    $whereClause = $availableOnly ? "WHERE Status = 1" : "WHERE Status IN (1, 2)";
    
    try {
        $stmt = $pdo->prepare("
            SELECT * FROM $table 
            $whereClause 
            ORDER BY Status ASC, SerialNumber ASC 
            LIMIT ?
        ");
        $stmt->execute([$limit]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        error_log("Error getting available components for $componentType: " . $e->getMessage());
        return [];
    }
}

/**
 * Helper function to get component count
 */
function getComponentCount($pdo, $componentType) {
    $tableMap = $GLOBALS['_serverComponentTableMap'];
    
    if (!isset($tableMap[$componentType])) {
        return ['total' => 0, 'available' => 0, 'in_use' => 0, 'failed' => 0];
    }
    
    $table = $tableMap[$componentType];
    
    try {
        $stmt = $pdo->prepare("
            SELECT 
                COUNT(*) as total,
                SUM(CASE WHEN Status = 1 THEN 1 ELSE 0 END) as available,
                SUM(CASE WHEN Status = 2 THEN 1 ELSE 0 END) as in_use,
                SUM(CASE WHEN Status = 0 THEN 1 ELSE 0 END) as failed
            FROM $table
            WHERE " . SchemaHelper::stockOnly($pdo, $table));
        $stmt->execute();
        return $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        error_log("Error getting component count for $componentType: " . $e->getMessage());
        return ['total' => 0, 'available' => 0, 'in_use' => 0, 'failed' => 0];
    }
}

/**
 * Extract PCIe slot size from component specifications
 *
 * @param array $specs Component specifications from JSON
 * @return string|null Slot size (x1, x4, x8, x16) or null
 */
/**
 * Search server configurations by component serial number.
 * Searches all inventory tables for the given serial, then finds the associated server config.
 */
function handleSearchBySerial($serverBuilder, $user) {
    global $pdo;

    $request = array_merge($_GET, $_POST);
    $serial = trim($request['serial_number'] ?? '');

    if (empty($serial)) {
        send_json_response(0, 1, 400, "serial_number is required");
    }

    // Every shelf, not just the buildable eleven. A compute platform is not an addable
    // component, which is why it is absent from the shared map, but it IS a stocked unit
    // bound to a server by ServerUUID -- so a search for the serial on a platform's own
    // label used to come back empty. releaseAllComponents() widens the same way and says
    // so; this is that widening made visible at the call site.
    $inventoryTables = $GLOBALS['_serverComponentTableMap'];
    $inventoryTables['serverplatform'] = 'serverplatforminventory';

    try {
        $matchedConfigUuids = [];

        foreach ($inventoryTables as $type => $table) {
            try {
                $stmt = $pdo->prepare("SELECT SerialNumber, ServerUUID FROM `$table` WHERE SerialNumber LIKE ? LIMIT 50");
                $stmt->execute(['%' . $serial . '%']);
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            } catch (PDOException $e) {
                // A table that does not exist yet is skipped rather than fatal: code
                // deploys ~20s after a save while seeders are run by hand.
                error_log("search-by-serial: skipping table $table: " . $e->getMessage());
                continue;
            }

            foreach ($rows as $row) {
                if (!empty($row['ServerUUID']) && $row['ServerUUID'] !== 'null') {
                    // ServerUUID in inventory tables stores the config_uuid of the assigned server
                    $matchedConfigUuids[$row['ServerUUID']] = true;
                }
            }
        }

        // The server's OWN serial, not just the serials of the parts inside it.
        // Before this, searching the serial printed on the server itself found
        // nothing -- the loop above only ever matched component serials and
        // reached the config through ServerUUID.
        //
        // Merged into the same set, so a hit either way is one result and the
        // visibility filter below applies to both identically.
        //
        // Guarded: the column arrives with seeder 2026_09_03_002, applied by
        // hand after this file deploys. Until then the search behaves exactly
        // as it did before rather than 500-ing on an unknown column.
        if (SchemaHelper::hasColumn($pdo, 'server_configurations', 'serial_number')) {
            $stmt = $pdo->prepare("
                SELECT config_uuid FROM server_configurations
                WHERE serial_number LIKE ? LIMIT 50
            ");
            $stmt->execute(['%' . $serial . '%']);

            foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $configUuid) {
                if (!empty($configUuid)) {
                    $matchedConfigUuids[$configUuid] = true;
                }
            }
        }

        // A recorded IP address, so searching "10.0.4.12" (or part of it) finds
        // the server. Guarded: the table arrives with seeder 2026_09_24_001.
        if (SchemaHelper::hasTable($pdo, 'server_ip_addresses')) {
            try {
                $stmt = $pdo->prepare("
                    SELECT DISTINCT config_uuid FROM server_ip_addresses
                    WHERE ip_address LIKE ? LIMIT 50
                ");
                $stmt->execute(['%' . $serial . '%']);
                foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $configUuid) {
                    $matchedConfigUuids[$configUuid] = true;
                }
            } catch (PDOException $e) {
                error_log("search-by-serial: IP lookup skipped: " . $e->getMessage());
            }
        }

        if (empty($matchedConfigUuids)) {
            send_json_response(1, 1, 200, "No servers found with that serial number", ['config_uuids' => []]);
        }

        // Filter to configs the user can actually see
        $placeholders = implode(',', array_fill(0, count($matchedConfigUuids), '?'));
        $uuids = array_keys($matchedConfigUuids);

        $canViewAll = hasPermission($pdo, 'server.view_all', $user['id']);
        if ($canViewAll) {
            $stmt = $pdo->prepare("
                SELECT config_uuid FROM server_configurations
                WHERE config_uuid IN ($placeholders)
            ");
            $stmt->execute($uuids);
        } else {
            $stmt = $pdo->prepare("
                SELECT config_uuid FROM server_configurations
                WHERE config_uuid IN ($placeholders) AND created_by = ?
            ");
            $stmt->execute(array_merge($uuids, [$user['id']]));
        }

        $visibleUuids = $stmt->fetchAll(PDO::FETCH_COLUMN);

        send_json_response(1, 1, 200, "Search complete", ['config_uuids' => $visibleUuids]);

    } catch (Exception $e) {
        error_log("Error in handleSearchBySerial: " . $e->getMessage());
        send_json_response(0, 1, 500, "Search failed");
    }
}

/**
 * Server compute platforms and the system boards each one accepts, with live
 * availability. Feeds the builder's platform picker; no configuration context needed.
 */
function handleListPlatforms($user) {
    global $pdo;

    try {
        require_once __DIR__ . '/../../../core/models/server/ServerPlatformCatalog.php';
        $catalog = new ServerPlatformCatalog($pdo);

        // A Compatibility Bench build reserves no box, so for it every catalogued version is
        // offered whatever is on the shelf. The build is named by the caller and is only
        // believed if it really is a bench build this user may see; anything else -- no
        // build, an unknown one, a real one -- gets the stock-gated list exactly as before.
        $ignoreStock = false;
        $benchUuid = $_POST['config_uuid'] ?? $_GET['config_uuid'] ?? '';
        if ($benchUuid !== '') {
            $benchConfig = ServerConfiguration::loadByUuid($pdo, $benchUuid);
            $ignoreStock = $benchConfig
                && !empty($benchConfig->get('is_sandbox'))
                && !empty($benchConfig->get('is_virtual'))
                && userCanActOnConfig($pdo, $benchConfig, $user['id'], 'server.view_all');
        }

        $platforms = $catalog->listPlatforms($ignoreStock);

        send_json_response(1, 1, 200, "Server platforms retrieved successfully", [
            'platforms' => $platforms,
            'total_platforms' => count($platforms),
            'stock_ignored' => (bool)$ignoreStock
        ]);

    } catch (Exception $e) {
        error_log("Error listing server platforms: " . $e->getMessage());
        send_json_response(0, 1, 500, "Failed to retrieve server platforms");
    }
}

/**
 * Which parts of a configuration the installed compute platform owns.
 *
 * The lock is DERIVED, never stored: a config with platform_version_uuid set has its
 * board, its chassis and the version's included NIC supplied by the platform box, so
 * none of them can be removed or replaced on their own. Nothing to migrate, nothing to
 * fall out of sync with the version catalog.
 *
 * @return array{motherboard:?string, chassis:?string, nic:?string} spec uuids, or an
 *               empty array when no platform is installed
 */
function platformOwnedComponents($pdo, $config) {
    $versionUuid = (string)($config->get('platform_version_uuid') ?? '');
    if ($versionUuid === '') {
        return [];
    }

    require_once __DIR__ . '/../../../core/models/server/ServerPlatformCatalog.php';
    $found = (new ServerPlatformCatalog($pdo))->getVersion($versionUuid);
    if ($found === null) {
        // The version was removed from the catalog after this build was made. The
        // installed board and chassis are still the platform's, so keep them locked
        // using what the configuration itself records.
        return array_filter([
            'motherboard' => $config->get('motherboard_uuid'),
            'chassis'     => $config->get('chassis_uuid'),
        ]);
    }

    $version = $found['version'];
    return array_filter([
        'motherboard' => $version['system_board']['uuid'] ?? null,
        'chassis'     => $version['chassis']['uuid'] ?? null,
        'nic'         => $version['included_nic']['uuid'] ?? null,
        'hbacard'     => $version['included_storage_controller']['uuid'] ?? null,
    ]);
}

/**
 * Does this build hold a SEPARATELY STOCKED unit of this spec, over and above whatever
 * the platform box supplies?
 *
 * The distinguishing mark is the row's inventory_table: everything the box brings --
 * its board, its chassis, its embedded controller -- is recorded against
 * `serverplatforminventory`, because the box is the physical unit behind all of them. A
 * row naming any other table is a unit drawn from stock, which the operator added and
 * may remove.
 *
 * Fails CLOSED: if the rows cannot be read, the answer is "no", and the platform lock
 * stays on.
 *
 * @return bool
 */
function configHasStockedUnitOf($pdo, $configUuid, $componentType, $specUuid, $serialNumber = null) {
    if (empty($configUuid) || empty($specUuid)) {
        return false;
    }

    $sql = "SELECT 1 FROM config_components
             WHERE config_uuid = ? AND component_type = ? AND spec_uuid = ?
               AND removed_at IS NULL
               AND (inventory_table IS NULL OR inventory_table <> 'serverplatforminventory')";
    $params = [$configUuid, $componentType, $specUuid];
    if ($serialNumber !== null && $serialNumber !== '') {
        $sql .= " AND serial_number = ?";
        $params[] = $serialNumber;
    }

    try {
        $stmt = $pdo->prepare($sql . " LIMIT 1");
        $stmt->execute($params);
        return (bool)$stmt->fetchColumn();
    } catch (\Throwable $e) {
        error_log('configHasStockedUnitOf: lookup failed for ' . $configUuid . ': ' . $e->getMessage());
        return false;
    }
}

/**
 * Refuse to touch a component the platform owns.
 *
 * Called from add/remove/replace. Sends a 409 and exits when the component is locked;
 * returns quietly otherwise.
 *
 * $serialNumber, when the caller has one, names WHICH physical unit is meant. It only
 * ever narrows the search for a separately stocked twin below -- it cannot unlock the
 * platform's own unit.
 */
function assertNotPlatformOwned($pdo, $config, $componentType, $componentUuid = null, $serialNumber = null) {
    $owned = platformOwnedComponents($pdo, $config);
    if (!$owned) {
        return;
    }

    // A board or chassis is single-instance: the type alone identifies it, and an ADD
    // of either is refused outright because the slot is already filled by the platform.
    // A NIC or an HBA, by contrast, is one of several the build may hold: only the
    // specific unit the platform supplied is locked, matched by its spec uuid.
    $lockedTypes = ['motherboard', 'chassis'];
    $byUuidTypes = ['nic', 'hbacard'];
    $isLocked = in_array($componentType, $lockedTypes, true)
        || (in_array($componentType, $byUuidTypes, true)
            && $componentUuid !== null
            && ($owned[$componentType] ?? null) === $componentUuid);

    if (!$isLocked) {
        return;
    }

    // Same model, different unit: a loose H745 bought as a spare can sit in a build
    // alongside the one bolted into the box, and removing THAT one is allowed. Only a
    // row backed by the platform's own box is untouchable, so the lock lifts as soon as
    // the build holds a separately stocked row of the same spec.
    if (in_array($componentType, $byUuidTypes, true)
        && configHasStockedUnitOf($pdo, $config->get('config_uuid'), $componentType, $componentUuid, $serialNumber)) {
        return;
    }

    $label = [
        'motherboard' => 'system board',
        'chassis'     => 'chassis',
        'nic'         => 'network card',
        'hbacard'     => 'storage controller',
    ][$componentType] ?? $componentType;

    $platformName = $config->get('platform_name') ?: 'compute platform';

    send_json_response(0, 1, 409, "The $label comes with the $platformName. Remove the compute platform to change it.", [
        'component_type'        => $componentType,
        'error_type'            => 'platform_owned',
        'platform_uuid'         => $config->get('platform_uuid'),
        'platform_version_uuid' => $config->get('platform_version_uuid'),
        'hint'                  => 'Use server-remove-platform, or install a different platform, which releases the whole build'
    ]);
}

/**
 * Install a server compute platform version into a configuration.
 *
 * A platform is a physical box we stock, and the VERSION is the stocked SKU. Installing
 * one consumes a serverplatforminventory unit and autofills the configuration's system
 * board and chassis from the specs that box carries. Those are then locked: they came
 * out of this product and cannot be swapped for loose spares.
 *
 * ON THE SINGLE-ADD-PATH INVARIANT: step 4 writes motherboard_uuid and chassis_uuid
 * directly instead of going through server-add-component. That is not a bypass of the
 * command/validation layer -- that invariant governs units DRAWN FROM INVENTORY, and a
 * platform's board and chassis are not stocked units, have no inventory row, and can
 * never be double-allocated. The physical unit here is the box, and it is locked in
 * step 3 with exactly the Status / status_v2 / ServerUUID discipline every other add
 * uses. An EMBEDDED included part -- one the box physically contains, flagged
 * `"embedded": true` in the platform spec -- is in the same position and is mirrored in
 * the same way. An included part WITHOUT that flag is a separately stocked card and goes
 * through the normal add path.
 *
 * Installing over an existing build releases the WHOLE build, not just the previous
 * platform's parts: a board and chassis out of a different product cannot be trusted to
 * fit the CPUs, DIMMs and drives that were chosen around the old ones. The client must
 * confirm that with confirm_wipe; without it this answers 409 and names what would go.
 */
/**
 * Can config_components hold BOTH rows a compute-platform unit backs?
 *
 * Backend code auto-deploys on save; seeders are run by hand afterwards. Between those
 * two moments uq_inventory_once is still (inventory_table, inventory_id), and inserting
 * the chassis row after the motherboard row would raise a duplicate-key error INSIDE the
 * install transaction -- which is fail-closed by design, so it would roll the whole
 * install back and break a feature that currently works.
 *
 * So the mirror is gated on the key actually being widened (seeder 2026_08_25_005).
 * Before the seeder: installs keep working exactly as they do today, with the known gap
 * logged. After it: the mirror switches itself on, no code change needed.
 *
 * Probed once per request. A probe that cannot run at all is treated as "not supported",
 * because guessing wrong in the other direction breaks installs.
 *
 * @return bool
 */
function platformRowsSupported($pdo) {
    static $supported = null;
    if ($supported !== null) {
        return $supported;
    }

    try {
        $stmt = $pdo->query("SHOW INDEX FROM config_components WHERE Key_name = 'uq_inventory_once'");
        $columns = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $columns[] = $row['Column_name'] ?? '';
        }
        $supported = in_array('component_type', $columns, true);
    } catch (\Throwable $e) {
        error_log('platformRowsSupported: index probe failed, assuming not widened: ' . $e->getMessage());
        $supported = false;
    }

    if (!$supported) {
        error_log('platformRowsSupported: uq_inventory_once is not widened yet -- '
            . 'run seeder 2026_08_25_005. Platform builds will not write board/chassis '
            . 'rows until then, and validation cannot see the platform board.');
    }

    return $supported;
}

function handleSetPlatform($serverBuilder, $user) {
    global $pdo;

    $configUuid  = $_POST['config_uuid'] ?? $_GET['config_uuid'] ?? '';
    $versionUuid = $_POST['version_uuid'] ?? $_GET['version_uuid'] ?? '';
    $confirmWipe = filter_var($_POST['confirm_wipe'] ?? false, FILTER_VALIDATE_BOOLEAN);

    if (empty($configUuid) || empty($versionUuid)) {
        send_json_response(0, 1, 400, "Configuration UUID and platform version UUID are required");
    }

    try {
        require_once __DIR__ . '/../../../core/models/server/ServerPlatformCatalog.php';
        require_once __DIR__ . '/../../../core/models/compatibility/OnboardNICHandler.php';

        $config = ServerConfiguration::loadByUuid($pdo, $configUuid);
        if (!$config) {
            send_json_response(0, 1, 404, "Server configuration not found");
        }

        if (!userCanActOnConfig($pdo, $config, $user['id'], 'server.edit_all')) {
            send_json_response(0, 1, 403, "Insufficient permissions to modify this configuration");
        }

        // The legacy `configuration_status === 3` test that used to sit here is
        // gone. [H-04 / M-09 / F-09] It read an UNLOCKED row before the
        // transaction, so it answered a question about a moment that had already
        // passed, and it enforced a different rule from the one every ordinary
        // component operation obeys: StateGuard decides whether a config's
        // contents may change, and a platform install changes them more than any
        // single add does — it releases everything in the box. The real check now
        // runs below, against the locked row, alongside the virtual and revision
        // checks it belongs with.

        $catalog = new ServerPlatformCatalog($pdo);
        $found = $catalog->getVersion($versionUuid);
        if ($found === null) {
            send_json_response(0, 1, 404, "Server platform version not found");
        }
        $platform = $found['platform'];
        $version  = $found['version'];

        // A Compatibility Bench build installs the catalog entry, not a box: no unit is
        // claimed and stock is not asked about. This first reading only picks which
        // selectability rule to apply; the locked row below is what decides, and it is
        // what gates the install.
        $benchBuild = !empty($config->get('is_sandbox')) && !empty($config->get('is_virtual'));

        // The exact box, when the person chose one. Optional: see claimUnit().
        $inventoryId = trim((string)($_POST['inventory_id'] ?? ''));
        if ($inventoryId !== '' && !ctype_digit($inventoryId)) {
            send_json_response(0, 1, 400, "inventory_id must be a whole number");
        }

        // Selectability is computed by the catalog, the same way the picker computed it.
        // A second rule here is how a greyed-out version becomes installable through a
        // hand-crafted request.
        $described = $catalog->describeVersionByUuid($versionUuid, $benchBuild);
        if (!$described['selectable']) {
            send_json_response(0, 1, 409, $described['unavailable_reason'] ?: "This platform version cannot be installed", [
                'version_uuid'    => $versionUuid,
                'available_units' => $described['available_units']
            ]);
        }

        $board   = $version['system_board'] ?? null;
        $chassis = $version['chassis'] ?? null;
        if (empty($board['uuid']) || empty($chassis['uuid'])) {
            send_json_response(0, 1, 500, "This platform version is missing its system board or chassis specification");
        }

        // What the box comes with, keyed by the component type each entry defaults to.
        // Whether a part is EMBEDDED decides which of the two routes below it takes, and
        // ServerPlatformCatalog::isEmbedded() is the only place that question is asked.
        $includedParts = array_filter([
            'nic'     => $version['included_nic'] ?? null,
            'hbacard' => $version['included_storage_controller'] ?? null,
        ]);
        $embeddedIncluded = (bool)array_filter($includedParts, ['ServerPlatformCatalog', 'isEmbedded']);

        // EVERYTHING BELOW READS THE LOCKED ROW. [H-04 / M-09 / F-09]
        //
        // This used to read the config unlocked, decide, and only then open a
        // transaction — so a platform install and a concurrent component add each
        // saw a config the other was about to change, and the "is it finalized?"
        // answer was already stale by the time it was acted on. The lock comes
        // first now, and the three gates below are the ones the component
        // commands apply, applied to the same row in the same transaction.
        require_once __DIR__ . '/../../../core/models/state/StateGuard.php';

        $pdo->beginTransaction();

        $stmt = $pdo->prepare("SELECT * FROM server_configurations WHERE config_uuid = ? FOR UPDATE");
        $stmt->execute([$configUuid]);
        $configRow = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$configRow) {
            $pdo->rollBack();
            send_json_response(0, 1, 404, "Server configuration not found");
        }

        // A platform install claims a REAL box out of serverplatforminventory —
        // it marks a physical unit in_use and binds it to this config. A virtual
        // build reserves nothing by definition; letting it through here was the
        // one route by which a design could consume hardware. Every component
        // command refuses this; so does this one now.
        //
        // The one virtual build that IS given a platform is a Compatibility Bench build:
        // it takes the catalog entry with no unit behind it (config_components rows with
        // no inventory identity, the same shape a virtual add writes), so nothing is
        // reserved. It needs the same relaxed columns a virtual add does, and is refused
        // 503 until they exist rather than falling back to claiming real stock.
        $benchBuild = !empty($configRow['is_virtual']) && !empty($configRow['is_sandbox']);
        if (!empty($configRow['is_virtual']) && !$benchBuild) {
            $pdo->rollBack();
            send_json_response(0, 1, 409, "This is a virtual configuration, so it cannot be given a physical "
                . "compute platform. It has to be converted into a real configuration first — ask an "
                . "administrator to import it.");
        }
        if ($benchBuild) {
            require_once __DIR__ . '/../../../core/models/commands/AddComponentCommand.php';
            if (!is_callable(['AddComponentCommand', 'unitlessPlacementSupported'])
                || !AddComponentCommand::unitlessPlacementSupported($pdo)) {
                $pdo->rollBack();
                send_json_response(0, 1, 503, "Test builds cannot hold a platform until seeder "
                    . "2026_09_01_001_nullable-config-components-inventory.sql has been run.");
            }
        }

        $guardVerdict = StateGuard::checkMutation($pdo, $configRow);
        if ($guardVerdict !== null) {
            $pdo->rollBack();
            send_json_response(0, 1, 409, $guardVerdict['message'] ?? "This server's contents can no longer be changed.");
        }

        // Optimistic concurrency, offered rather than required — the same shape
        // the component endpoints expose. A caller that read the config and wants
        // to be sure nothing moved since sends the revision it saw.
        $expectedRevision = $_POST['expected_revision'] ?? $_GET['expected_revision'] ?? null;
        if ($expectedRevision !== null && $expectedRevision !== ''
            && (int)$expectedRevision !== (int)($configRow['revision'] ?? 0)) {
            $pdo->rollBack();
            send_json_response(0, 1, 409, "This server changed while you were working on it (expected revision "
                . (int)$expectedRevision . ", it is now " . (int)($configRow['revision'] ?? 0) . "). Reload and try again.");
        }

        // What is in the build right now, read under the lock that will hold
        // until the wipe below commits.
        $installed = $serverBuilder->summarizeInstalledComponents($configUuid, $configRow);

        if ($installed['total'] > 0 && !$confirmWipe) {
            $pdo->rollBack();
            send_json_response(0, 1, 409, "Installing a compute platform releases everything currently in this server ("
                . $installed['summary'] . "). Confirm to continue.", [
                'error_type'            => 'confirm_wipe_required',
                'installed_total'       => $installed['total'],
                'installed_components'  => $installed['by_type'],
                'installed_summary'     => $installed['summary'],
                'version_uuid'          => $versionUuid,
                'hint'                  => 'Retry with confirm_wipe=true'
            ]);
        }

        $releasedCount = 0;
        if ($installed['total'] > 0) {
            $releasedCount = $serverBuilder->clearConfigurationComponents($configUuid, $user['id']);
        }

        if ($benchBuild) {
            // Nothing to claim: a bench build holds the catalog entry, not a box. The
            // null identity is what the rows below are written with.
            $unit = ['ID' => null, 'SerialNumber' => null, 'AssetTag' => null];
        } else {
            $claimed = $catalog->claimUnit($configRow, $versionUuid, $inventoryId === '' ? null : (int)$inventoryId);
            if (isset($claimed['error'])) {
                $pdo->rollBack();
                send_json_response(0, 1, 409, $claimed['error'], $claimed['data']);
            }
            $unit = $claimed['unit'];

            // The box and the server are one machine, so a box without a serial takes the server's.
            $claimValues = ['Status' => 2, 'status_v2' => 'installed', 'ServerUUID' => $configUuid];
            if (trim((string)$unit['SerialNumber']) === '' && trim((string)$configRow['serial_number']) !== '') {
                $claimValues['SerialNumber'] = trim((string)$configRow['serial_number']);
            }
            $pdo->prepare('UPDATE serverplatforminventory SET ' . implode(' = ?, ', array_keys($claimValues))
                . ' = ?, InstallationDate = NOW(), UpdatedAt = NOW() WHERE ID = ?')
                ->execute(array_merge(array_values($claimValues), [(int)$unit['ID']]));
            recordStockEdit($pdo, $user['id'], 'serverplatform', $unit, $claimValues);
            $unit = $claimValues + $unit;
        }

        $platformName = $catalog->displayName($platform, $version);

        $stampStmt = $pdo->prepare("
            UPDATE server_configurations
               SET platform_uuid = ?, platform_version_uuid = ?, platform_name = ?,
                   motherboard_uuid = ?, chassis_uuid = ?, updated_at = NOW()
             WHERE config_uuid = ?
        ");
        $stampStmt->execute([
            $platform['platform_uuid'] ?? null,
            $versionUuid,
            $platformName,
            $board['uuid'],
            $chassis['uuid'],
            $configUuid
        ]);

        // Mirror the board and the chassis into config_components, in this same
        // transaction, BEFORE the onboard NICs are attached.
        //
        // WHY THIS IS NOT OPTIONAL (2026-08-25): at READ_FROM_ROWS=on -- production's
        // setting -- ConfigReadRouter answers ONLY from these rows, and
        // TargetStateBuilder::fromCurrent() switches to the rows path the moment ANY live
        // row exists for the config. Without these two rows a platform build reported
        // `components: []` to the builder AND, worse, silently lost its board during
        // validation: cpu.socket_match took its "No motherboard to check against" branch
        // and passed vacuously, so an LGA2011-3 CPU installed cleanly into an LGA3647
        // board (reproduced in production before this fix).
        //
        // Both rows point at the SAME serverplatforminventory unit, because that box IS
        // the physical thing -- its board and chassis are not separately stocked. That is
        // what seeder 2026_08_25_005 widened uq_inventory_once to allow.
        //
        // Motherboard FIRST: ConfigComponentWriter::resolveParentId() parents board-hosted
        // types (the onboard NICs below included) to the config's motherboard ROW, looked
        // up from the motherboard_uuid just stamped above.
        //
        // An EMBEDDED included part rides the same mirror, for the same reason and off
        // the same unit: a front PERC is bolted into the box, is never stocked as a
        // loose hbacard, and cannot be added to inventory by hand -- so there is no unit
        // to draw and nothing to consume. It is written AFTER the board because
        // ConfigComponentWriter parents board-hosted types (hbacard among them) to the
        // motherboard row. uq_inventory_once carries component_type, so a third row on
        // the same box is exactly as legal as the second.
        $rowsMirrored = false;
        $embeddedRows = [];
        $benchOnboardCount = 0;
        if ($benchBuild) {
            // A bench build has no box, so its board, chassis and embedded parts are rows
            // naming the platform table with NO unit id -- "part of the platform, nothing
            // behind it". That keeps every reader of the platform lock working
            // (configHasStockedUnitOf, RemoveComponentCommand, SystemInventoryStateRule all
            // key on the table name) while uq_inventory_once cannot fire on a NULL id, so
            // the widened key of seeder 2026_08_25_005 is not needed here.
            require_once __DIR__ . '/../../../core/models/config/ConfigComponentRepository.php';
            require_once __DIR__ . '/../../../core/models/config/ConfigComponentWriter.php';
            $benchRepo = new ConfigComponentRepository($pdo);

            $benchRows = [['motherboard', $board], ['chassis', $chassis]];
            foreach ($includedParts as $defaultType => $partSpec) {
                if (!ServerPlatformCatalog::isEmbedded($partSpec) || empty($partSpec['uuid'])) {
                    continue;
                }
                $benchRows[] = [$partSpec['component_type'] ?? $defaultType, $partSpec];
                $embeddedRows[$defaultType] = true;
            }

            // Board first: board-hosted parts (an embedded controller) parent to its row.
            $boardRowId = null;
            foreach ($benchRows as list($rowType, $rowSpec)) {
                $rowId = $benchRepo->insert($configUuid, [
                    'component_type'  => $rowType,
                    'inventory_table' => 'serverplatforminventory',
                    'inventory_id'    => null,
                    'spec_uuid'       => $rowSpec['uuid'],
                    'serial_number'   => null,
                    'parent_id'       => in_array($rowType, ConfigComponentWriter::BOARD_HOSTED_TYPES, true) ? $boardRowId : null,
                    'slot_ref'        => null,
                ], (int)$user['id']);
                if ($rowType === 'motherboard') {
                    $boardRowId = $rowId;
                }
            }

            // The board's onboard ports are rows too: a real board mints nicinventory stock
            // for them, which a what-if build must not. Absent only for the instant a
            // deploy lands this file before ConfigComponentWriter.
            if (method_exists('ConfigComponentWriter', 'attachVirtualOnboardNics')) {
                $benchOnboardCount = ConfigComponentWriter::attachVirtualOnboardNics(
                    $pdo, $configUuid, $board['uuid'], $boardRowId, (int)$user['id']
                );
            }
        } elseif (platformRowsSupported($pdo)) {
            require_once __DIR__ . '/../../../core/models/config/ConfigComponentWriter.php';
            // A list, not a map: two entries could name the same component type only
            // through a malformed spec, and one silently overwriting the other is a
            // worse outcome than the duplicate-row error that would follow.
            $platformRows = [['motherboard', $board], ['chassis', $chassis]];
            foreach ($includedParts as $defaultType => $partSpec) {
                if (!ServerPlatformCatalog::isEmbedded($partSpec) || empty($partSpec['uuid'])) {
                    continue;
                }
                $platformRows[] = [$partSpec['component_type'] ?? $defaultType, $partSpec];
                $embeddedRows[$defaultType] = true;
            }

            foreach ($platformRows as list($rowType, $rowSpec)) {
                ConfigComponentWriter::afterLegacyAdd(
                    $pdo,
                    $configUuid,
                    $rowType,
                    $rowSpec['uuid'],
                    $unit['SerialNumber'],
                    null,                        // none of them occupies a PCIe slot or bay
                    'serverplatforminventory',   // the box is the unit behind every one of these rows
                    (int)$unit['ID'],
                    (int)$user['id']
                );
            }
            $rowsMirrored = true;
        } elseif ($embeddedIncluded) {
            error_log('handleSetPlatform: uq_inventory_once is not widened yet -- the embedded '
                . 'part(s) of this platform version were not recorded on config ' . $configUuid);
        }

        // The ports on this physical box. Identity is keyed on the platform unit, which
        // is what those ports are physically attached to.
        //
        // Not for a bench build: autoAddOnboardNICs() would mint real nicinventory rows
        // (and, handed a unit id of 0, key them to a unit that does not exist). Its ports
        // were written as rows above.
        $onboard = $benchBuild
            ? ['count' => $benchOnboardCount, 'nics' => []]
            : (new OnboardNICHandler($pdo))->autoAddOnboardNICs($configUuid, $board['uuid'], (int)$unit['ID']);
        if (isset($onboard['error'])) {
            $pdo->rollBack();
            error_log("handleSetPlatform: onboard NIC attach failed for $configUuid: " . $onboard['error']);
            send_json_response(0, 1, 500, "The platform could not be installed: its onboard network ports could not be attached.");
        }

        // autoAddOnboardNICs() does NOT dual-write; the mirror for onboard ports lives in
        // ServerBuilder::addComponent()'s motherboard branch (fix F-13), which this path
        // does not go through. Mirroring here keeps the two stores in step: with the board
        // now in rows, leaving the NICs out would make the rows path -- which the engine
        // has just switched to -- see a board with no network at all.
        if ($rowsMirrored && !empty($onboard['nics'])) {
            foreach ($onboard['nics'] as $onboardNic) {
                if (empty($onboardNic['inventory_id'])) {
                    // A 'replaced' port is skipped by the handler and carries no identity.
                    continue;
                }
                ConfigComponentWriter::afterLegacyAdd(
                    $pdo,
                    $configUuid,
                    'nic',
                    $onboardNic['uuid'],
                    $onboardNic['serial_number'] ?? null,
                    null,                        // onboard ports occupy no PCIe slot
                    $onboardNic['inventory_table'] ?? 'nicinventory',
                    $onboardNic['inventory_id'],
                    (int)$user['id'],
                    null                         // parent resolves via motherboard_uuid
                );
            }
        }

        // The chassis came with the box, so the server's height in the rack follows it, and
        // the box takes the server's address.
        if (!$benchBuild) {
            require_once __DIR__ . '/../../../core/models/rack/RackPlacement.php';
            require_once __DIR__ . '/../../../core/models/location/LocationResolver.php';
            $height = RackPlacement::syncHeightFromChassis($pdo, $configUuid);
            if (!$height['success']) {
                $pdo->rollBack();
                send_json_response(0, 1, 409, $height['message']);
            }
            LocationResolver::syncConfig($pdo, $configUuid);
        }

        $pdo->commit();

        // The included NIC IS a stocked unit, so it goes in through the ordinary add
        // path with its own validation and slot assignment -- after the board is
        // committed, because that is what the slot check reads.
        //
        // 2026-08-29: this call had NO CommandLayer::mode() gate, so at enforce it ran
        // the legacy addComponent() unconditionally -- the same class of bypass fixed in
        // handleImportVirtual() on 2026-08-21 (compute-platform support post-dates that
        // fix, 2026-08-25, which is how a fourth ungated call site reappeared). P9 then
        // removed the flag and the legacy branch with it.
        //
        // An EMBEDDED part does NOT come this way: it was mirrored in above, against the
        // platform unit, because it has no inventory row of its own to draw. Only a
        // separately stocked included card reaches the command layer here.
        $includedResults = ['nic' => null, 'hbacard' => null];
        foreach ($embeddedRows as $embeddedType => $_written) {
            $includedResults[$embeddedType] = ['success' => true, 'embedded' => true];
        }

        $includedUnits = [];
        foreach ($includedParts as $includedType => $partSpec) {
            if (!ServerPlatformCatalog::isEmbedded($partSpec) && !empty($partSpec['uuid'])) {
                $includedUnits[$includedType] = $partSpec['uuid'];
            }
        }

        if ($includedUnits) {
            require_once __DIR__ . '/../../../core/models/commands/AddComponentCommand.php';
            foreach ($includedUnits as $includedType => $includedUuid) {
                try {
                    (new AddComponentCommand($pdo, $configUuid, $includedType, $includedUuid, [], (int)$user['id']))->execute();
                    $includedResults[$includedType] = ['success' => true];
                } catch (CommandFailed $includedFailure) {
                    $includedResults[$includedType] = ['success' => false, 'message' => $includedFailure->getMessage()];
                }
            }
        }

        // The platform is in, but a card that ships with it may not be: say which and why.
        $warnings = [];
        foreach ($includedResults as $includedType => $includedResult) {
            if ($includedResult !== null && empty($includedResult['success'])) {
                $warnings[] = 'The included ' . ($includedType === 'nic' ? 'network card' : 'storage controller')
                    . ' was not added: ' . ($includedResult['message'] ?? 'no reason given');
            }
        }

        $nicResult = $includedResults['nic'];
        $controllerResult = $includedResults['hbacard'];

        logActivity($pdo, $user['id'], 'Compute platform installed', 'server', $config->get('id'),
            "Installed $platformName (" . ($benchBuild ? 'test build, no stock used' : "unit {$unit['ID']}")
            . ") on server config $configUuid");

        send_json_response(1, 1, 200, "$platformName installed", [
            'config_uuid'           => $configUuid,
            'platform_uuid'         => $platform['platform_uuid'] ?? null,
            'platform_version_uuid' => $versionUuid,
            'platform_name'         => $platformName,
            'motherboard_uuid'      => $board['uuid'],
            'chassis_uuid'          => $chassis['uuid'],
            'serial_number'         => $unit['SerialNumber'],
            'asset_tag'             => $unit['AssetTag'],
            'onboard_nics_attached' => $onboard['count'] ?? 0,
            'components_released'   => $releasedCount,
            'warnings'              => $warnings,
            'included_nic_installed' => $nicResult === null ? null : (bool)($nicResult['success'] ?? false),
            'included_storage_controller_installed' => $controllerResult === null ? null : (bool)($controllerResult['success'] ?? false)
        ]);

    } catch (\Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log("Error installing server platform: " . $e->getMessage());
        send_json_response(0, 1, 500, "Failed to install the compute platform");
    }
}

/**
 * Remove the compute platform from a configuration.
 *
 * Releases the platform box back to stock AND releases the whole build with it, for the
 * same reason installing over an existing build does: every other component was chosen
 * against this board's sockets and slots and this chassis' bays.
 */
function handleRemovePlatform($serverBuilder, $user) {
    global $pdo;

    $configUuid  = $_POST['config_uuid'] ?? $_GET['config_uuid'] ?? '';
    $confirmWipe = filter_var($_POST['confirm_wipe'] ?? false, FILTER_VALIDATE_BOOLEAN);

    if (empty($configUuid)) {
        send_json_response(0, 1, 400, "Configuration UUID is required");
    }

    try {
        $config = ServerConfiguration::loadByUuid($pdo, $configUuid);
        if (!$config) {
            send_json_response(0, 1, 404, "Server configuration not found");
        }

        if (!userCanActOnConfig($pdo, $config, $user['id'], 'server.edit_all')) {
            send_json_response(0, 1, 403, "Insufficient permissions to modify this configuration");
        }

        // Lock first, then decide — the same order and the same three gates as
        // handleSetPlatform, for the same reasons. [H-04 / M-09 / F-09] Removal
        // releases a physical unit back to stock, so it is exactly as much a
        // content change as the install was.
        require_once __DIR__ . '/../../../core/models/state/StateGuard.php';

        $pdo->beginTransaction();

        $stmt = $pdo->prepare("SELECT * FROM server_configurations WHERE config_uuid = ? FOR UPDATE");
        $stmt->execute([$configUuid]);
        $configRow = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$configRow) {
            $pdo->rollBack();
            send_json_response(0, 1, 404, "Server configuration not found");
        }

        $guardVerdict = StateGuard::checkMutation($pdo, $configRow);
        if ($guardVerdict !== null) {
            $pdo->rollBack();
            send_json_response(0, 1, 409, $guardVerdict['message'] ?? "This server's contents can no longer be changed.");
        }

        $expectedRevision = $_POST['expected_revision'] ?? $_GET['expected_revision'] ?? null;
        if ($expectedRevision !== null && $expectedRevision !== ''
            && (int)$expectedRevision !== (int)($configRow['revision'] ?? 0)) {
            $pdo->rollBack();
            send_json_response(0, 1, 409, "This server changed while you were working on it (expected revision "
                . (int)$expectedRevision . ", it is now " . (int)($configRow['revision'] ?? 0) . "). Reload and try again.");
        }

        $versionUuid = (string)($configRow['platform_version_uuid'] ?? '');
        if ($versionUuid === '') {
            $pdo->rollBack();
            send_json_response(0, 1, 400, "This server has no compute platform installed");
        }

        $installed = $serverBuilder->summarizeInstalledComponents($configUuid, $configRow);

        if (!$confirmWipe) {
            $pdo->rollBack();
            send_json_response(0, 1, 409, "Removing the compute platform releases everything in this server ("
                . $installed['summary'] . "). Confirm to continue.", [
                'error_type'           => 'confirm_wipe_required',
                'installed_total'      => $installed['total'],
                'installed_components' => $installed['by_type'],
                'installed_summary'    => $installed['summary'],
                'hint'                 => 'Retry with confirm_wipe=true'
            ]);
        }

        $platformName = $configRow['platform_name'] ?: 'compute platform';

        // clearConfigurationComponents releases serverplatforminventory too, so the box
        // goes back on the shelf by the same ServerUUID-driven statement as everything
        // else -- one release path, not two.
        $releasedCount = $serverBuilder->clearConfigurationComponents($configUuid, $user['id']);

        $stmt = $pdo->prepare("
            UPDATE server_configurations
               SET platform_uuid = NULL, platform_version_uuid = NULL, platform_name = NULL,
                   updated_at = NOW()
             WHERE config_uuid = ?
        ");
        $stmt->execute([$configUuid]);

        $pdo->commit();

        logActivity($pdo, $user['id'], 'Compute platform removed', 'server', $config->get('id'),
            "Removed $platformName from server config $configUuid, released $releasedCount unit(s)");

        send_json_response(1, 1, 200, "$platformName removed and $releasedCount component(s) released", [
            'config_uuid'         => $configUuid,
            'components_released' => $releasedCount
        ]);

    } catch (\Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log("Error removing server platform: " . $e->getMessage());
        send_json_response(0, 1, 500, "Failed to remove the compute platform");
    }
}

/**
 * Recorded IP addresses for a set of servers, keyed by config_uuid.
 *
 * Records only -- see seeder 2026_09_24_001. Every caller treats this as
 * decoration: the table arrives by hand after this file deploys, and an
 * unreadable table must not take a server read down, so any failure is [].
 *
 * @return array<string, array<int, array{ip_address:string, ip_type:string, label:?string}>>
 */
function serverIpAddressesByConfig($pdo, array $configUuids) {
    $configUuids = array_values(array_filter(array_unique($configUuids)));
    if (empty($configUuids) || !SchemaHelper::hasTable($pdo, 'server_ip_addresses')) {
        return [];
    }

    $byConfig = [];
    try {
        $inClause = implode(',', array_fill(0, count($configUuids), '?'));
        $stmt = $pdo->prepare("
            SELECT config_uuid, ip_address, ip_type, label
            FROM server_ip_addresses
            WHERE config_uuid IN ($inClause)
            ORDER BY FIELD(ip_type, 'public', 'private'), id
        ");
        $stmt->execute($configUuids);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $byConfig[$row['config_uuid']][] = [
                'ip_address' => $row['ip_address'],
                'ip_type' => $row['ip_type'],
                'label' => $row['label'] !== null && $row['label'] !== '' ? $row['label'] : null,
            ];
        }
    } catch (Throwable $e) {
        error_log("Server IP address lookup failed: " . $e->getMessage());
        return [];
    }
    return $byConfig;
}

/**
 * Replace the whole set of IP addresses recorded against one server.
 *
 * POST config_uuid + ip_addresses (a JSON array of {ip_address, ip_type, label});
 * an empty array clears them. IPs are optional, so a server with none is normal.
 *
 * Deliberately NOT blocked on a finalized server, unlike server-update-config:
 * these are records about where a machine is reachable, and a deployed server is
 * exactly the one that has addresses to record. The same address on two servers
 * is allowed -- private ranges repeat across sites, and nothing here routes.
 */
function handleUpdateServerIps($user) {
    global $pdo;

    $configUuid = trim((string)($_POST['config_uuid'] ?? ''));
    if ($configUuid === '') {
        send_json_response(0, 1, 400, "Configuration UUID is required");
    }

    if (!SchemaHelper::hasTable($pdo, 'server_ip_addresses')) {
        send_json_response(0, 1, 503,
            "IP addresses cannot be saved yet -- seeder 2026_09_24_001 has not been run.");
    }

    $config = ServerConfiguration::loadByUuid($pdo, $configUuid);
    if (!$config) {
        send_json_response(0, 1, 404, "Server configuration not found");
    }
    if (!userCanActOnConfig($pdo, $config, $user['id'], 'server.edit_all')) {
        send_json_response(0, 1, 403, "Insufficient permissions to modify this configuration");
    }

    $raw = $_POST['ip_addresses'] ?? '[]';
    $entries = is_array($raw) ? $raw : json_decode((string)$raw, true);
    if (!is_array($entries)) {
        send_json_response(0, 1, 400, "ip_addresses must be a JSON array");
    }
    if (count($entries) > 50) {
        send_json_response(0, 1, 400, "A server can record at most 50 IP addresses");
    }

    $clean = [];
    foreach (array_values($entries) as $i => $entry) {
        if (!is_array($entry)) {
            send_json_response(0, 1, 400, "IP address entry " . ($i + 1) . " is not an object");
        }

        $ip = trim((string)($entry['ip_address'] ?? ''));
        if ($ip === '') {
            continue; // a blank row in the form is "not entered", not an error
        }
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            send_json_response(0, 1, 400, "'{$ip}' is not a valid IPv4 or IPv6 address");
        }
        // Canonical form, so 2001:DB8::1 and 2001:db8:0::1 are one address.
        $ip = inet_ntop(inet_pton($ip));

        $type = strtolower(trim((string)($entry['ip_type'] ?? '')));
        if ($type === '') {
            $type = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false
                ? 'private' : 'public';
        }
        if (!in_array($type, ['public', 'private'], true)) {
            send_json_response(0, 1, 400, "IP type for {$ip} must be 'public' or 'private'");
        }

        $label = trim((string)($entry['label'] ?? ''));
        if (mb_strlen($label) > 100) {
            send_json_response(0, 1, 400, "The label for {$ip} is longer than 100 characters");
        }

        if (isset($clean[$ip])) {
            send_json_response(0, 1, 400, "{$ip} is listed twice");
        }
        $clean[$ip] = ['ip_address' => $ip, 'ip_type' => $type, 'label' => $label === '' ? null : $label];
    }

    try {
        $before = serverIpAddressesByConfig($pdo, [$configUuid])[$configUuid] ?? [];

        $pdo->beginTransaction();
        $pdo->prepare("DELETE FROM server_ip_addresses WHERE config_uuid = ?")->execute([$configUuid]);
        $insert = $pdo->prepare("
            INSERT INTO server_ip_addresses (config_uuid, ip_address, ip_type, label, created_by)
            VALUES (?, ?, ?, ?, ?)
        ");
        foreach ($clean as $row) {
            $insert->execute([$configUuid, $row['ip_address'], $row['ip_type'], $row['label'], (int)$user['id']]);
        }
        $pdo->commit();

        $describe = function (array $rows) {
            return empty($rows) ? 'none' : implode(', ', array_map(function ($r) {
                return $r['ip_address'] . ' (' . $r['ip_type'] . ')';
            }, $rows));
        };
        logActivity($pdo, $user['id'], 'Server IPs updated', 'server', $config->get('id'),
            "IP addresses on $configUuid: " . $describe($before) . " -> " . $describe(array_values($clean)));

        send_json_response(1, 1, 200, "IP addresses saved", [
            'config_uuid' => $configUuid,
            'ip_addresses' => array_values($clean),
        ]);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        error_log("Error saving server IP addresses: " . $e->getMessage());
        send_json_response(0, 1, 500, "Failed to save IP addresses");
    }
}

?>
