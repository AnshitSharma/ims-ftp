<?php
/**
 * ACL handler — user permission/role assignment operations.
 *
 * Included by api/api.php for the `acl` module. All operations require the
 * acl.manage permission (checked here, since every operation shares it).
 */

function handleACLOperations($operation, $user) {
    global $pdo;

    error_log("ACL operation: $operation");

    // Check if user has ACL management permissions
    if (!hasPermission($pdo, 'acl.manage', $user['id'])) {
        send_json_response(0, 1, 403, "Insufficient permissions for ACL operations");
    }

    switch ($operation) {
        case 'get_user_permissions':
            $targetUserId = $_GET['user_id'] ?? $_POST['user_id'] ?? '';
            if (empty($targetUserId)) {
                send_json_response(0, 1, 400, "User ID is required");
            }

            if (!is_scalar($targetUserId) || !ctype_digit((string)$targetUserId)) {
                send_json_response(0, 1, 400, "User ID must be a whole number");
            }
            if (!getUserById($pdo, (int)$targetUserId)) {
                send_json_response(0, 1, 404, "User not found");
            }

            $permissions = getUserPermissions($pdo, $targetUserId);
            $roles = getUserRoles($pdo, $targetUserId);

            send_json_response(1, 1, 200, "User permissions retrieved", [
                'user_id' => (int)$targetUserId,
                'permissions' => $permissions,
                'roles' => $roles
            ]);
            break;

        case 'assign_permission':
            $targetUserId = $_POST['user_id'] ?? '';
            $permission = $_POST['permission'] ?? '';

            if (empty($targetUserId) || empty($permission)) {
                send_json_response(0, 1, 400, "User ID and permission are required");
            }

            if (!ctype_digit((string)$targetUserId)) {
                send_json_response(0, 1, 400, "User ID must be a whole number");
            }
            $targetUserId = (int)$targetUserId;
            if (!getUserById($pdo, $targetUserId)) {
                send_json_response(0, 1, 404, "User not found");
            }

            // Same two rules as everywhere else: not on a more senior account, and not
            // a permission the actor does not hold.
            $stmt = $pdo->prepare("SELECT id FROM permissions WHERE name = ?");
            $stmt->execute([$permission]);
            $permissionId = (int)$stmt->fetchColumn();
            if (!$permissionId) {
                send_json_response(0, 1, 400, "Failed to assign permission");
            }
            requireGrantPolicy();
            GrantPolicy::assertMayEditUser($pdo, $user, $targetUserId, []);
            GrantPolicy::assertMayGrantPermissions($pdo, $user, [$permissionId => true]);

            $success = assignPermissionToUser($pdo, $targetUserId, $permission);

            if ($success) {
                logActivity($pdo, $user['id'], 'assign_permission', 'user', $targetUserId, "Assigned permission: $permission");
                send_json_response(1, 1, 200, "Permission assigned successfully");
            } else {
                send_json_response(0, 1, 400, "Failed to assign permission");
            }
            break;

        // E.3 (audit §4.1): five acl-* operations removed — revoke_permission,
        // assign_role, revoke_role, check_permission, get_all_permissions. Zero
        // occurrences across all IMS-Frontend JS and HTML, re-verified 2026-09-21, and
        // every one of them duplicated something that IS called: roles-assign /
        // roles-remove_user own role assignment (with the GrantPolicy guards),
        // permissions-get_all owns the catalogue, and a permission check is not
        // something a client should be asking the server to perform one at a time.
        //
        // KEPT deliberately: assign_permission above, because user_permissions is still
        // read for non-admins and this is now the ONLY lever that can write a direct
        // per-user grant; and get_user_permissions, which the frontend does call.

        // E.2 (audit §3.5): acl-get_all_roles is gone. It was one of two API
        // surfaces answering "what roles exist", and the narrower one: roles-list
        // returns the same seven roles with the same display_name and
        // description, plus user_count and permission_count, and names the slug
        // `name` where this said `role_name` — the third distinct shape for two
        // entities that §3.5 counted.
        //
        // The frontend was moved to roles-list FIRST and that was confirmed live
        // before this was removed, because the two watchers deploy independently
        // and the reverse order would have broken the ACL page for the gap.

        // D.1 (audit §2.2/§10 of the 2026-09-21 backend audit) — READ ONLY.
        //
        // The temporary/scoped-access subsystem has no writer left: the only
        // three INSERTs into user_permissions are inside TemporaryAccessManager::
        // grant(), which has no caller, and assignPermissionToUser(), reached
        // only by acl-assign_permission, which no client calls. But the READING
        // half is wired into the hot path of every request, and a previous
        // session recorded that leftover GLOBAL grants from before the
        // retirement silently satisfy permission checks and cannot be revoked
        // through any UI.
        //
        // There is no shell on this host and the database is not reachable
        // remotely, so this is the only way to see those rows before deciding
        // what to do with them. It lists; it never writes. Revocation is a
        // seeder, reviewed and run by hand.
        case 'list_scoped_grants':
            // Every column below is guarded: this handler deploys ~20s after
            // save while a schema change is applied by hand whenever the
            // operator gets to it, so a column may legitimately not be there.
            if (!SchemaHelper::hasTable($pdo, 'user_permissions')) {
                send_json_response(1, 1, 200, "No user_permissions table on this database", [
                    'supported' => false, 'grants' => [], 'total' => 0,
                ]);
            }

            $hasExpires = SchemaHelper::hasColumn($pdo, 'user_permissions', 'expires_at');
            $hasScope   = SchemaHelper::hasColumn($pdo, 'user_permissions', 'scope_type');
            $hasScopeId = SchemaHelper::hasColumn($pdo, 'user_permissions', 'scope_id');
            $hasGranted = SchemaHelper::hasColumn($pdo, 'user_permissions', 'granted_at');

            if (!$hasExpires && !$hasScope) {
                send_json_response(1, 1, 200, "No temporary or scoped columns on this database", [
                    'supported' => false, 'grants' => [], 'total' => 0,
                ]);
            }

            $cols = ['up.id', 'up.user_id', 'u.username', 'p.name AS permission'];
            $conds = [];
            if ($hasExpires) {
                $cols[] = 'up.expires_at';
                $conds[] = 'up.expires_at IS NOT NULL';
            }
            if ($hasScope) {
                $cols[] = 'up.scope_type';
                $conds[] = 'up.scope_type IS NOT NULL';
            }
            if ($hasScopeId) { $cols[] = 'up.scope_id'; }
            if ($hasGranted) { $cols[] = 'up.granted_at'; }

            // A GLOBAL grant — one with no scope and no expiry — is the dangerous
            // shape, so it is reported too rather than filtered out. The whole
            // table is small enough that listing all of it is the honest answer.
            $sql = 'SELECT ' . implode(', ', $cols) . '
                      FROM user_permissions up
                      LEFT JOIN users u ON u.id = up.user_id
                      LEFT JOIN permissions p ON p.id = up.permission_id
                  ORDER BY up.id';

            $stmt = $pdo->query($sql);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

            // scope_type is NOT NULL and empty on a global grant.
            $scoped = [];
            $global = [];
            foreach ($rows as $row) {
                $isScoped = ($hasExpires && $row['expires_at'] !== null)
                         || ($hasScope && (string)$row['scope_type'] !== '');
                if ($isScoped) {
                    $scoped[] = $row;
                } else {
                    $global[] = $row;
                }
            }

            send_json_response(1, 1, 200, "Scoped and temporary grants listed", [
                'supported'           => true,
                'grants'              => $scoped,
                'total'               => count($scoped),
                'all_rows'            => count($rows),
                'global_direct_grants' => count($global),
                'global_grants'       => $global,
            ]);
            break;

        default:
            send_json_response(0, 1, 400, "Invalid ACL operation: $operation");
    }
}
