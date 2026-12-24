<?php
/**
 * Dashboard handler — aggregate counts and activity logs.
 *
 * Included by api/api.php for the `dashboard` module.
 */

function handleDashboardOperations($operation, $user) {
    global $pdo;

    if (!hasPermission($pdo, 'dashboard.view', $user['id'])) {
        send_json_response(0, 1, 403, "Insufficient permissions for dashboard access");
    }

    switch ($operation) {
        case 'get_data':
            try {
                $dashboardData = getDashboardData($pdo, $user);
            } catch (Exception $e) {
                // getDashboardData throws on DB failure so an outage is a 500,
                // not a 200 with an error payload the frontend renders as data.
                error_log("Error getting dashboard data: " . $e->getMessage());
                send_json_response(0, 1, 500, "Unable to fetch dashboard data");
            }
            send_json_response(1, 1, 200, "Dashboard data retrieved", $dashboardData);
            break;

        case 'type-manifest':
            // JSON-009: the one place both stacks can read the component-type vocabulary
            // from, instead of each retyping it. Gated on the dashboard.view check already
            // performed above -- it carries no inventory data, only the static vocabulary,
            // so it needs no permission of its own and therefore no ACL seeder.
            //
            // Lives on the dashboard module because the vocabulary is not type-scoped: the
            // 'component' module's actions are all {type}-{op}, and a manifest of all types
            // has no single {type} to be addressed by.
            send_json_response(1, 1, 200, "Component type manifest", [
                'types' => getComponentTypeManifest(),
                'count' => count(VALID_COMPONENT_TYPES),
            ]);
            break;

        // Do the stock, build and rack records still agree? Read only, admins only.
        case 'check-records':
            $acl = $GLOBALS['acl'] ?? null;
            if (!$acl instanceof ACL) {
                $acl = new ACL($pdo);
            }
            if (!$acl->hasRole($user['id'], ['admin', 'super_admin'])) {
                send_json_response(0, 1, 403, "Insufficient permissions: admin role required");
            }
            $checkFile = __DIR__ . '/../../../core/helpers/StockCheck.php';
            if (!is_readable($checkFile)) {
                send_json_response(0, 1, 503, "The records check is not available on this deployment");
            }
            require_once $checkFile;
            try {
                $report = StockCheck::run($pdo);
            } catch (Throwable $e) {
                error_log("check-records error: " . $e->getMessage());
                send_json_response(0, 1, 500, "The records check failed");
            }
            send_json_response(1, 1, 200, $report['agree'] ? "All records agree" : "Some records do not agree", $report);
            break;

        case 'get-logs':
            // Admin/super admin only
            if (!hasPermission($pdo, 'acl.manage', $user['id']) && !hasPermission($pdo, 'users.view', $user['id'])) {
                send_json_response(0, 1, 403, "Insufficient permissions to view activity logs");
            }
            $limit = max(1, min(200, (int)(($_GET['limit'] ?? $_POST['limit'] ?? 50))));
            $offset = max(0, (int)(($_GET['offset'] ?? $_POST['offset'] ?? 0)));

            $filterParams = [
                'search' => $_GET['search'] ?? $_POST['search'] ?? '',
                'user_id' => $_GET['user_id'] ?? $_POST['user_id'] ?? '',
                'date_from' => $_GET['date_from'] ?? $_POST['date_from'] ?? '',
                'date_to' => $_GET['date_to'] ?? $_POST['date_to'] ?? '',
                // installs | moves | access | changes — the activity page's chips
                'category' => $_GET['category'] ?? $_POST['category'] ?? '',
            ];
            [$where, $bindings] = buildInventoryLogFilters($filterParams);
            $whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

            // Server rows carry the server's name, for the servers server-list-configs would show this user.
            $serverJoin = "LEFT JOIN server_configurations sc ON il.component_type = 'server' AND sc.id = il.component_id"
                . (SchemaHelper::hasColumn($pdo, 'server_configurations', 'is_sandbox') ? ' AND sc.is_sandbox = 0' : '');
            if (!hasPermission($pdo, 'server.view', $user['id'])) {
                $serverJoin .= ' AND 1 = 0';
            } elseif (!hasPermission($pdo, 'server.view_all', $user['id'])) {
                $serverJoin .= ' AND sc.created_by = ' . (int)$user['id'];
            }

            $stmt = $pdo->prepare("
                SELECT il.id, il.user_id, u.username, il.component_type, il.component_id,
                       il.action, il.notes, il.ip_address, il.created_at,
                       sc.server_name, sc.config_uuid AS server_uuid
                FROM inventory_log il
                LEFT JOIN users u ON il.user_id = u.id
                $serverJoin
                $whereSql
                ORDER BY il.created_at DESC
                LIMIT :limit OFFSET :offset
            ");
            foreach ($bindings as $key => $value) {
                $stmt->bindValue($key, $value);
            }
            $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
            $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
            $stmt->execute();
            $logs = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $countStmt = $pdo->prepare("
                SELECT COUNT(*) FROM inventory_log il
                LEFT JOIN users u ON il.user_id = u.id
                $whereSql
            ");
            foreach ($bindings as $key => $value) {
                $countStmt->bindValue($key, $value);
            }
            $countStmt->execute();
            $total = (int)$countStmt->fetchColumn();

            send_json_response(1, 1, 200, "Activity logs retrieved", [
                'logs' => $logs,
                'pagination' => ['total' => $total, 'limit' => $limit, 'offset' => $offset]
            ]);
            break;

        default:
            send_json_response(0, 1, 400, "Invalid dashboard operation: $operation");
    }
}
