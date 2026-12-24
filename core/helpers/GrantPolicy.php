<?php
/**
 * GrantPolicy — the rules about who may hand out access, and to whom.
 *
 * Added 2026-09-13 for findings C-01/F-14/F-15/F-21 of the security and ACL
 * reviews. Those four are one problem seen from four endpoints: every place
 * that writes a role, a permission or a security-sensitive user field checked
 * only "does the actor hold users.edit / users.manage_roles", and nothing
 * checked WHAT was being handed out or WHOSE account was being changed. So a
 * single narrow grant was enough to mint a super_admin, take over an admin
 * account by changing its email, or strip a user's last role.
 *
 * Every method either returns normally or ends the request via
 * send_json_response(), so callers read as assertions.
 *
 * These checks are DELIBERATELY conservative: they close privilege escalation
 * without narrowing anything an admin can do today. hasPermission() returns
 * true unconditionally for admin and super_admin (BaseFunctions.php), so the
 * "must hold what you grant" rules below are no-ops for them and bite only the
 * roles that could actually escalate. The rank rules (RESTRICTED_ROLES) do bind
 * an admin: an admin cannot give, take or edit super_admin.
 */
final class GrantPolicy
{
    /** Roles only certain roles may hand out. */
    const RESTRICTED_ROLES = [
        'super_admin' => ['super_admin'],
        'admin' => ['super_admin', 'admin'],
    ];

    /** Refuse with a 403 and leave a row in the activity log saying who tried what. */
    private static function refuse($pdo, array $actor, $objectType, $objectId, $message)
    {
        logActivity($pdo, $actor['id'], 'access_refused', $objectType, $objectId, $message);
        send_json_response(0, 1, 403, $message);
    }

    /**
     * May $actor grant or revoke role $roleId?
     *
     * Any other role may be given only by someone who holds everything it grants;
     * taking one away needs no more than the endpoint's own permission.
     *
     * super_admin is grantable only by a super_admin; admin only by an admin or
     * a super_admin. Without this, users.create plus a role_id was a complete
     * privilege-escalation path: create an account, assign it super_admin, log
     * in as it.
     */
    public static function assertMayAssignRole($pdo, array $actor, $roleId, $verb = 'assign')
    {
        $stmt = $pdo->prepare("SELECT id, name FROM roles WHERE id = ?");
        $stmt->execute([$roleId]);
        $role = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$role) {
            send_json_response(0, 1, 404, "Role not found");
        }

        $allowedHolders = self::RESTRICTED_ROLES[$role['name']] ?? null;
        if ($allowedHolders === null) {
            if ($verb === 'assign') {
                $stmt = $pdo->prepare("SELECT p.id FROM role_permissions rp JOIN permissions p ON p.id = rp.permission_id
                                       WHERE rp.role_id = ? AND rp.granted = 1");
                $stmt->execute([$roleId]);
                self::assertMayGrantPermissions($pdo, $actor, array_fill_keys($stmt->fetchAll(PDO::FETCH_COLUMN), true));
            }
            return;
        }

        foreach ($allowedHolders as $holder) {
            if (userHasRole($pdo, $actor['id'], $holder)) {
                return;
            }
        }

        self::refuse($pdo, $actor, 'role', $role['id'], "You cannot $verb the {$role['name']} role");
    }

    /**
     * May $actor modify the account $targetUserId, given the fields being written?
     *
     * Two separate protections:
     *  - a privileged TARGET may only be edited by someone at least as
     *    privileged, so users.edit alone cannot be turned on an admin account;
     *  - email and status are security-sensitive, not profile text. Changing an
     *    account's email hands over its password-reset channel, and changing
     *    status is an access decision. Nobody may apply either to their own
     *    account through this endpoint.
     *
     * @param array $fields the update payload keys being written
     */
    public static function assertMayEditUser($pdo, array $actor, $targetUserId, array $fields)
    {
        $securitySensitive = array_intersect(array_keys($fields), ['email', 'status', 'username']);

        if ((string)$targetUserId === (string)$actor['id']) {
            if (!empty($securitySensitive)) {
                send_json_response(0, 1, 400,
                    "You cannot change your own " . implode(' or ', $securitySensitive)
                    . " here. Ask another administrator.");
            }
            return; // editing your own name is always fine
        }

        foreach (array_keys(self::RESTRICTED_ROLES) as $protectedRole) {
            if (!userHasRole($pdo, $targetUserId, $protectedRole)) {
                continue;
            }
            $allowedHolders = self::RESTRICTED_ROLES[$protectedRole];
            foreach ($allowedHolders as $holder) {
                if (userHasRole($pdo, $actor['id'], $holder)) {
                    return;
                }
            }
            self::refuse($pdo, $actor, 'user', $targetUserId, "You cannot modify a $protectedRole account");
        }
    }

    /**
     * Refuse to remove a user's last role.
     *
     * roles-remove_user already had this check; acl-revoke_role did not, which is
     * why this guard was extracted here so both could share it. acl-revoke_role
     * and the global revokeRoleFromUser() it called are both gone as of
     * 2026-09-21 (E.3) — the live revoker is ACL::removeRole(), reached only
     * through roles-remove_user, which calls this first.
     *
     * A user with no roles is not "restricted" — they hold no grants at all,
     * cannot be repaired through the UI's role editor, and look identical to a
     * misconfigured account.
     */
    public static function assertNotLastRole($pdo, $userId)
    {
        $stmt = $pdo->prepare("SELECT COUNT(*) AS role_count FROM user_roles WHERE user_id = ?");
        $stmt->execute([$userId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if ((int)($row['role_count'] ?? 0) <= 1) {
            send_json_response(0, 1, 409, "Cannot remove the last role from a user");
        }
    }

    /**
     * Refuse to write permissions into a role that the actor does not hold.
     *
     * You cannot grant what you do not have. A no-op for admin/super_admin,
     * whose hasPermission() bypass means they hold everything; it stops a role
     * holding only roles.edit from writing acl.* into a role and then assigning
     * that role to itself.
     *
     * @param array $permissions permission_id => granted, as roles-update_permissions sends it
     */
    public static function assertMayGrantPermissions($pdo, array $actor, array $permissions)
    {
        $wanted = [];
        foreach ($permissions as $permissionId => $granted) {
            // PHP turns every plain whole-number key into an int. Anything else, such as
            // '4.6', could be checked here as one ID and rounded to another by the database.
            if (!is_int($permissionId) || $permissionId < 1) {
                send_json_response(0, 1, 400, "Permission IDs must be whole numbers");
            }
            if ($granted) {
                $wanted[] = $permissionId;
            }
        }
        if (empty($wanted)) {
            return;
        }

        $placeholders = implode(',', array_fill(0, count($wanted), '?'));
        $stmt = $pdo->prepare("SELECT id, name FROM permissions WHERE id IN ($placeholders)");
        $stmt->execute($wanted);

        $found = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (count($found) !== count($wanted)) {
            send_json_response(0, 1, 400, "Unknown permission ID");
        }

        $missing = [];
        foreach ($found as $permission) {
            if (!hasPermission($pdo, $permission['name'], $actor['id'])) {
                $missing[] = $permission['name'];
            }
        }

        if (!empty($missing)) {
            sort($missing);
            self::refuse($pdo, $actor, 'permission', null,
                "You cannot grant permissions you do not hold yourself: " . implode(', ', $missing));
        }
    }

    /**
     * Cut off an account that has just been deactivated.
     *
     * Access tokens are now rejected by authenticateWithJWT()'s status filter,
     * but the refresh tokens and outstanding password-reset tokens in the
     * database are independent credentials and survived deactivation untouched.
     */
    public static function revokeCredentials($pdo, $userId)
    {
        try {
            $pdo->prepare("DELETE FROM auth_tokens WHERE user_id = ?")->execute([$userId]);
        } catch (Exception $e) {
            error_log("GrantPolicy: could not clear auth_tokens for user $userId: " . $e->getMessage());
        }

        try {
            $pdo->prepare("DELETE FROM password_resets WHERE user_id = ?")->execute([$userId]);
        } catch (Exception $e) {
            error_log("GrantPolicy: could not clear password_resets for user $userId: " . $e->getMessage());
        }
    }
}
