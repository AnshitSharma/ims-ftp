<?php
/**
 * ActivityLog.php — split out of BaseFunctions.php (audit Phase 4, roadmap item 23).
 *
 * Audit-trail writing and the shared filter-building helper the activity log's list/count
 * queries both use. Mechanical split: function bodies unchanged, still global functions.
 */


/**
 * Log activity for audit trail. Never throws: a failed row does not undo what it describes.
 * A change that must not happen unrecorded uses recordActivity() inside its transaction.
 */
function logActivity($pdo, $userId, $action, $module, $objectId = null, $description = '', $old = null, $new = null) {
    try {
        return recordActivity($pdo, $userId, $action, $module, $objectId, $description, $old, $new);
    } catch (Throwable $e) {
        error_log("[logActivity] Error: " . $e->getMessage());
        return false;
    }
}

/**
 * Write one activity row, or throw. Called inside a transaction, the change and its record
 * land together or not at all.
 *
 * @param array|null $old values before the change
 * @param array|null $new values after it
 */
function recordActivity($pdo, $userId, $action, $module, $objectId, $description, ?array $old = null, ?array $new = null) {
    $stmt = $pdo->prepare("
        INSERT INTO inventory_log (user_id, component_type, component_id, action, old_data, new_data, notes, ip_address, user_agent, created_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
    ");
    $json = function ($values) {
        return $values === null ? null : json_encode($values, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    };

    return $stmt->execute([
        (int)$userId > 0 ? (int)$userId : null, $module, $objectId, $action, $json($old), $json($new),
        activityText($description),
        $_SERVER['REMOTE_ADDR'] ?? null,
        activityText($_SERVER['HTTP_USER_AGENT'] ?? null)
    ]);
}

/**
 * notes and user_agent are latin1 columns. Strict SQL refuses any other character, which would
 * undo a valid change over its log text, so such a character becomes '?'. The JSON columns keep it.
 */
function activityText($text) {
    if ($text === null) {
        return null;
    }
    return mb_convert_encoding(
        mb_convert_encoding(mb_substr((string)$text, 0, 8000, 'UTF-8'), 'ISO-8859-1', 'UTF-8'), 'UTF-8', 'ISO-8859-1');
}

/** "CPU BDC-CPU-000012, SN ABC": the physical unit, not its model. */
function stockUnitLabel($type, array $row) {
    $label = strtoupper($type) . ' ' . (!empty($row['AssetTag']) ? $row['AssetTag'] : '#' . (int)($row['ID'] ?? 0));
    $serial = trim((string)($row['SerialNumber'] ?? ''));
    return $serial === '' ? $label : "$label, SN $serial";
}

/**
 * Record one part going into or out of a server, naming the physical unit. Throws, so call it
 * inside the transaction that moves the part.
 *
 * The dashboard reads the type and the server out of these notes: keep the wording up to the
 * config UUID as it is.
 *
 * @param string $action 'Component added' or 'Component removed'
 * @param array  $part   component_type, spec_uuid, inventory_table, inventory_id, slot_ref
 * @param string $why    why, when it was not somebody picking this part
 */
function recordServerPart($pdo, $userId, $action, $configUuid, array $part, $why = '') {
    $stmt = $pdo->prepare("SELECT id, server_name FROM server_configurations WHERE config_uuid = ?");
    $stmt->execute([$configUuid]);
    $server = $stmt->fetch(PDO::FETCH_ASSOC) ?: ['id' => null, 'server_name' => ''];

    $table = $part['inventory_table'] ?? null;
    $unitId = isset($part['inventory_id']) ? (int)$part['inventory_id'] : null;
    $unit = null;
    if ($unitId !== null && preg_match('/^[a-z]+inventory$/', (string)$table)) {
        $stmt = $pdo->prepare("SELECT * FROM `$table` WHERE ID = ?");
        $stmt->execute([$unitId]);
        $unit = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    $added = $action === 'Component added';
    $facts = [
        'config_uuid' => $configUuid,
        'server_name' => $server['server_name'],
        'component_type' => $part['component_type'],
        'spec_uuid' => $part['spec_uuid'],
        'inventory_table' => $table,
        'inventory_id' => $unitId,
        'asset_tag' => $unit['AssetTag'] ?? null,
        'serial_number' => $unit['SerialNumber'] ?? null,
        'slot_ref' => $part['slot_ref'] ?? null,
    ];
    recordActivity($pdo, $userId, $action, 'server', $server['id'],
        ($added ? 'Added ' : 'Removed ') . "{$part['component_type']} ({$part['spec_uuid']}) "
        . ($added ? 'to' : 'from') . " server config $configUuid ({$server['server_name']}): "
        . ($unit !== null ? stockUnitLabel($part['component_type'], $unit) : 'no stock unit')
        . ($why !== '' ? ". $why" : ''),
        $added ? null : $facts, $added ? $facts : null);
}

/** Rows are stamped in UTC, and the day somebody filters by is a day in India. */
function indiaDayToUtc($day, $time) {
    $moment = DateTime::createFromFormat('!Y-m-d H:i:s', trim((string)$day) . " $time", new DateTimeZone('Asia/Kolkata'));
    return $moment ? $moment->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s') : trim((string)$day) . " $time";
}

/**
 * Build WHERE clauses + bindings for filtering inventory_log listings
 * (search keyword, user, date range). Shared by any handler that lists
 * activity logs so filtering stays consistent across them.
 *
 * @return array [string[] $where, array $bindings]
 */
function buildInventoryLogFilters(array $params) {
    $where = [];
    $bindings = [];

    if (!empty($params['search'])) {
        // One placeholder per occurrence: PDO runs with ATTR_EMULATE_PREPARES=false,
        // and native prepares reject a named placeholder reused across the statement
        // (SQLSTATE HY093), which turned any search into a 500.
        $where[] = "(u.username LIKE :search_username OR il.action LIKE :search_action"
            . " OR il.notes LIKE :search_notes OR CAST(il.component_id AS CHAR) LIKE :search_component)";
        $term = '%' . $params['search'] . '%';
        $bindings[':search_username'] = $term;
        $bindings[':search_action'] = $term;
        $bindings[':search_notes'] = $term;
        $bindings[':search_component'] = $term;
    }
    if (!empty($params['user_id'])) {
        $where[] = "il.user_id = :user_id";
        $bindings[':user_id'] = (int)$params['user_id'];
    }
    if (!empty($params['date_from'])) {
        $where[] = "il.created_at >= :date_from";
        $bindings[':date_from'] = indiaDayToUtc($params['date_from'], '00:00:00');
    }
    if (!empty($params['date_to'])) {
        $where[] = "il.created_at <= :date_to";
        $bindings[':date_to'] = indiaDayToUtc($params['date_to'], '23:59:59');
    }

    // The activity page's chips. Matched on the exact action text the writers
    // use (the distinct values in inventory_log as of 2026-10-06); 'changes' is
    // everything the other three do not claim. An unknown category is ignored
    // rather than returning nothing.
    $categories = [
        'installs' => ['Component added', 'Component removed', 'Compute platform installed',
            'Compute platform removed', 'Enclosure installed', 'Enclosure removed'],
        'moves' => ['Server relocated', 'Server placed in rack', 'Server location set',
            'Server removed from rack', 'Component relocated'],
        'access' => ['User login', 'User logout', 'Login failed', 'User created', 'User updated', 'User deleted',
            'Password changed', 'assign_role', 'remove_role', 'assign_permission', 'access_refused',
            'Role assigned', 'Role removed', 'update_permissions', 'reset_password'],
    ];
    $category = $params['category'] ?? '';
    if ($category !== '' && ($category === 'changes' || isset($categories[$category]))) {
        $actions = $category === 'changes' ? array_merge(...array_values($categories)) : $categories[$category];
        $holders = [];
        foreach ($actions as $i => $action) {
            $holders[] = ":cat_{$i}";
            $bindings[":cat_{$i}"] = $action;
        }
        $in = 'il.action IN (' . implode(', ', $holders) . ')';
        $where[] = $category === 'changes' ? "NOT ($in)" : "($in)";
    }

    return [$where, $bindings];
}
