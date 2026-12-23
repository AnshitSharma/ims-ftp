<?php
/**
 * JWT Helper Class
 * Create this as includes/JWTHelper.php
 */

class JWTHelper {
    private static $secret = null;
    private static $algorithm = 'HS256';
    
    /**
     * Initialize JWT with secret key
     */
    public static function init($secret) {
        self::$secret = $secret;
    }
    
    /**
     * Base64 URL encode
     */
    private static function base64UrlEncode($data) {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
    
    /**
     * Base64 URL decode
     */
    private static function base64UrlDecode($data) {
        // str_pad's 2nd argument is a TARGET length, not a number of pad characters.
        // The old expression passed strlen($data) % 4 -- a value of 0..3, always at
        // or below the current length -- so str_pad returned the string untouched and
        // no padding was ever added. It only worked because PHP's base64_decode
        // tolerates missing padding; a stricter decoder would have broken every token.
        $padding = (4 - (strlen($data) % 4)) % 4;
        return base64_decode(str_pad(strtr($data, '-_', '+/'), strlen($data) + $padding, '=', STR_PAD_RIGHT));
    }
    
    /**
     * Generate JWT token
     */
    public static function generateToken($payload, $expiresIn = null) {
        if (!self::$secret) {
            throw new Exception('JWT secret not initialized');
        }

        // Use configured JWT expiry if not specified
        if ($expiresIn === null) {
            $expiresIn = JWT_EXPIRY_HOURS * 3600;
        }

        // Header
        $header = json_encode([
            'typ' => 'JWT',
            'alg' => self::$algorithm
        ]);

        // Payload with standard claims.
        // `jti` is a per-token unique id used by the revocation path
        // (handleLogout inserts it into revoked_tokens).
        $now = time();
        $issuer = defined('JWT_ISSUER') ? JWT_ISSUER : 'bdc-ims';
        $audience = defined('JWT_AUDIENCE') ? JWT_AUDIENCE : null;
        $payload = array_merge($payload, [
            'iat' => $now,              // Issued at
            'exp' => $now + $expiresIn, // Expires at
            'iss' => $issuer,           // Issuer
            'aud' => $audience,         // Audience
            'jti' => bin2hex(random_bytes(16)), // Unique token id for revocation
        ]);
        
        $payloadJson = json_encode($payload);
        
        // Encode header and payload
        $headerEncoded = self::base64UrlEncode($header);
        $payloadEncoded = self::base64UrlEncode($payloadJson);
        
        // Create signature
        $signature = hash_hmac('sha256', $headerEncoded . '.' . $payloadEncoded, self::$secret, true);
        $signatureEncoded = self::base64UrlEncode($signature);
        
        return $headerEncoded . '.' . $payloadEncoded . '.' . $signatureEncoded;
    }
    
    /**
     * Verify and decode JWT token.
     *
     * When $pdo is supplied the token is additionally checked against the
     * revocation store (revoked_tokens table + users.password_changed_at
     * cutoff). Callers that already hold a $pdo (e.g. authenticateWithJWT)
     * MUST pass it; otherwise logout/password-reset revocation is bypassed.
     *
     * @param string   $token The JWT string
     * @param PDO|null $pdo   Optional PDO for revocation checks
     * @return array Decoded payload
     */
    public static function verifyToken($token, $pdo = null) {
        if (!self::$secret) {
            throw new Exception('JWT secret not initialized');
        }

        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            throw new Exception('Invalid token format');
        }

        list($headerEncoded, $payloadEncoded, $signatureEncoded) = $parts;

        // Verify header algorithm matches what we use to sign.
        // Prevents `alg:none` and algorithm-confusion attacks.
        $header = json_decode(self::base64UrlDecode($headerEncoded), true);
        if (!is_array($header) || !isset($header['alg']) || $header['alg'] !== self::$algorithm) {
            throw new Exception('Invalid token algorithm');
        }

        // Verify signature
        $signature = self::base64UrlDecode($signatureEncoded);
        $expectedSignature = hash_hmac('sha256', $headerEncoded . '.' . $payloadEncoded, self::$secret, true);

        if (!hash_equals($signature, $expectedSignature)) {
            throw new Exception('Invalid token signature');
        }

        // Decode payload
        $payload = json_decode(self::base64UrlDecode($payloadEncoded), true);

        if (!$payload) {
            throw new Exception('Invalid token payload');
        }

        // REQUIRED, AND TYPED. A missing claim is not a waiver.
        //
        // Every one of these was previously guarded by isset()/!empty(), so a
        // token that simply did not carry the claim skipped the check it exists
        // for — no `exp` meant a token that never expired, no `jti` meant logout
        // could not revoke it, no `iat` meant a password change could not cut it
        // off. The signature is what makes a token ours; it is not what makes the
        // token's CONTENTS complete, and a forger who can strip a claim does not
        // need to forge a signature to benefit from its absence.
        //
        // Typed, too: `exp` as a numeric string would still compare, but
        // "0"/false/"" would compare as an expiry in 1970 or as absent, and this
        // is the wrong place to be lenient about what a number is.
        foreach (['exp', 'iat'] as $claim) {
            if (!isset($payload[$claim]) || !is_int($payload[$claim])) {
                throw new Exception('Token is missing its ' . $claim . ' claim');
            }
        }
        if (!isset($payload['jti']) || !is_string($payload['jti']) || $payload['jti'] === '') {
            throw new Exception('Token is missing its jti claim');
        }

        // Check expiration
        if ($payload['exp'] < time()) {
            throw new Exception('Token has expired');
        }

        // Verify issuer claim
        $expectedIssuer = defined('JWT_ISSUER') ? JWT_ISSUER : 'bdc-ims';
        if (!isset($payload['iss']) || $payload['iss'] !== $expectedIssuer) {
            throw new Exception('Invalid token issuer');
        }

        // Verify audience claim (only if JWT_AUDIENCE is configured)
        $expectedAudience = defined('JWT_AUDIENCE') ? JWT_AUDIENCE : null;
        if ($expectedAudience && (!isset($payload['aud']) || $payload['aud'] !== $expectedAudience)) {
            throw new Exception('Invalid token audience');
        }

        // Revocation checks require a database handle. Skipping them silently
        // would leave logout broken, so tokens verified without $pdo only
        // remain legal for code paths that don't hit protected resources.
        //
        // Error handling strategy: distinguish between "the revocation
        // migration hasn't been applied yet" (MySQL error 1146 table missing
        // / 1054 column missing) and any other DB error.
        //   - Schema-missing → USED to log and fail OPEN, so operators could
        //     deploy the code before running the migration. That migration
        //     (2026_06_11_001) has been applied since June: revocation was
        //     verified working against production on 2026-09-13 — a logged-out
        //     token was refused on its very next call, which it could only be if
        //     revoked_tokens exists. The branch was dead, and a dead fail-open
        //     branch on an auth path is a trapdoor waiting for the day someone
        //     restores a database without that table. It now fails CLOSED like
        //     every other error, and the log says which seeder to run.
        //   - Any other error → fail CLOSED. A real DB problem should not
        //     be silently ignored on an auth path.
        if ($pdo !== null) {
            // 1. Per-token blacklist (handleLogout path). jti is required above,
            //    so there is no "no jti, no check" path left.
            {
                try {
                    $stmt = $pdo->prepare("SELECT 1 FROM revoked_tokens WHERE jti = ? LIMIT 1");
                    $stmt->execute([$payload['jti']]);
                    if ($stmt->fetchColumn()) {
                        throw new Exception('Token has been revoked');
                    }
                } catch (PDOException $e) {
                    if (self::isMissingSchemaError($e)) {
                        error_log("JWT revocation UNAVAILABLE: revoked_tokens table missing — run seeder "
                            . "2026_06_11_001_jwt-revocation-schema-and-token-hashing-cleanup.sql. "
                            . "Tokens are refused until it is applied.");
                    } else {
                        error_log("JWT revocation check failed: " . $e->getMessage());
                    }
                    throw new Exception('Token revocation check unavailable');
                }
            }

            // 2. Global cutoff per user (handleResetPassword path).
            // Any token issued before users.password_changed_at is rejected.
            if (!empty($payload['user_id'])) {
                try {
                    $stmt = $pdo->prepare("SELECT password_changed_at FROM users WHERE id = ?");
                    $stmt->execute([$payload['user_id']]);
                    $changedAt = $stmt->fetchColumn();
                    if ($changedAt && strtotime($changedAt) > (int)$payload['iat']) {
                        throw new Exception('Token invalidated by password change');
                    }
                } catch (PDOException $e) {
                    if (self::isMissingSchemaError($e)) {
                        error_log("JWT revocation UNAVAILABLE: users.password_changed_at missing — run seeder "
                            . "2026_06_11_001_jwt-revocation-schema-and-token-hashing-cleanup.sql. "
                            . "Tokens are refused until it is applied.");
                    } else {
                        error_log("JWT password-cutoff check failed: " . $e->getMessage());
                    }
                    throw new Exception('Token revocation check unavailable');
                }
            }
        }

        return $payload;
    }

    /**
     * Detect "table missing" (1146) / "column missing" (1054) PDO errors
     * so verifyToken() can fail open only when the revocation migration
     * hasn't been applied yet.
     */
    private static function isMissingSchemaError(PDOException $e) {
        // errorInfo[1] is the driver-specific code. For MySQL:
        //   1146 — base table or view not found
        //   1054 — unknown column
        $driverCode = isset($e->errorInfo[1]) ? (int)$e->errorInfo[1] : 0;
        if ($driverCode === 1146 || $driverCode === 1054) {
            return true;
        }
        // Fallback: some drivers only surface the message
        $msg = $e->getMessage();
        return stripos($msg, "doesn't exist") !== false
            || stripos($msg, "unknown column") !== false;
    }
    
    /**
     * Get token from Authorization header
     */
    public static function getTokenFromHeader() {
        // Header names are case-insensitive per RFC 7230, and getallheaders() does
        // not normalise casing consistently across SAPIs -- several FastCGI setups
        // return 'authorization' lowercased. Matching the exact key 'Authorization'
        // therefore dropped valid credentials on those servers and produced 401s
        // that looked like expired tokens.
        $headers = function_exists('getallheaders') ? getallheaders() : [];
        $headers = is_array($headers) ? array_change_key_case($headers, CASE_LOWER) : [];

        $candidates = [];
        if (isset($headers['authorization'])) {
            $candidates[] = $headers['authorization'];
        }
        // Some configurations strip the header before it reaches getallheaders();
        // mod_rewrite/CGI commonly re-expose it under these names instead.
        foreach (['HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION'] as $serverKey) {
            if (!empty($_SERVER[$serverKey])) {
                $candidates[] = $_SERVER[$serverKey];
            }
        }

        foreach ($candidates as $candidate) {
            if (preg_match('/Bearer\s+(.*)$/i', (string)$candidate, $matches)) {
                return trim($matches[1]);
            }
        }

        return null;
    }

    /**
     * REMOVED (audit K): getUserIdFromToken() and refreshToken().
     *
     * Both called verifyToken($token) with no $pdo, which skips the revoked_tokens
     * blacklist and the users.password_changed_at cutoff (see the guard block in
     * verifyToken above). refreshToken() would therefore mint a fresh access token
     * from a token that had been logged out or invalidated by a password reset.
     *
     * Neither had any caller: their only wrappers -- getUserIdFromJWT(),
     * refreshJWTToken() and logoutJWT() in JWTAuthFunctions.php -- were themselves
     * unreachable and have been deleted alongside them. The live paths
     * (authenticateWithJWT, handleTokenRefresh, handleLogout) all pass $pdo.
     *
     * If a token-derived user id is ever needed again, call verifyToken($token, $pdo)
     * directly so revocation is enforced.
     */


    /**
     * Hash refresh token with SHA-256
     * Refresh tokens are high-entropy random bytes, so fast hash (not bcrypt) is appropriate
     */
    private static function hashRefreshToken($token) {
        return hash('sha256', $token);
    }

    /**
     * Generate refresh token
     */
    public static function generateRefreshToken() {
        return bin2hex(random_bytes(32));
    }

    /**
     * Store the refresh token of a new sign-in. Only its hash is stored.
     */
    public static function storeRefreshToken($pdo, $userId, $refreshToken, $expiresIn = 604800) {
        try {
            $family = self::rotationReady($pdo) ? bin2hex(random_bytes(16)) : null;
            return self::insertRefreshToken($pdo, $userId, $refreshToken, date('Y-m-d H:i:s', time() + $expiresIn), $family);
        } catch (PDOException $e) {
            error_log("Error storing refresh token: " . $e->getMessage());
            return false;
        }
    }

    /** $family is null until seeder 2026_12_24_005 has added the column. */
    private static function insertRefreshToken($pdo, $userId, $refreshToken, $expiresAt, $family) {
        $row = [$userId, self::hashRefreshToken($refreshToken), $expiresAt];
        if ($family === null) {
            return $pdo->prepare("INSERT INTO auth_tokens (user_id, token, created_at, expires_at) VALUES (?, ?, NOW(), ?)")->execute($row);
        }
        $row[] = $family;
        return $pdo->prepare("INSERT INTO auth_tokens (user_id, token, created_at, expires_at, family_id) VALUES (?, ?, NOW(), ?, ?)")->execute($row);
    }

    private static function rotationReady($pdo) {
        require_once __DIR__ . '/../helpers/SchemaHelper.php';
        return SchemaHelper::hasColumn($pdo, 'auth_tokens', 'family_id') && SchemaHelper::hasColumn($pdo, 'auth_tokens', 'rotated_at');
    }

    /** Seconds an exchanged token still works, for tabs that refresh at the same moment. */
    const ROTATION_GRACE_SECONDS = 60;

    /**
     * Exchange a refresh token for the next one of the same sign-in, with the same end date.
     *
     * An exchanged token presented again after the grace time means two holders, so the whole
     * sign-in ends. The one exception is a lost answer: if the newer token was never used, the
     * caller did not receive it. It is retired and another one is issued.
     *
     * @return array|null ['user' => row, 'refresh_token' => string|null]; null = refused. The new
     *                    token is null while the rotation columns are missing.
     * @throws PDOException when the database cannot answer: that is not a refusal.
     */
    public static function useRefreshToken($pdo, $refreshToken) {
        $rotate = self::rotationReady($pdo);
        $stmt = $pdo->prepare("
            SELECT u.id, u.username, u.email, u.firstname, u.lastname, at.id AS token_id, at.expires_at, NOW() AS db_now"
                . ($rotate ? ", at.family_id, at.rotated_at" : "") . "
            FROM auth_tokens at
            JOIN users u ON at.user_id = u.id
            WHERE at.token = ? AND at.expires_at > NOW() AND u.status = 'active'
        ");
        $stmt->execute([self::hashRefreshToken($refreshToken)]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        $user = array_intersect_key($row, array_flip(['id', 'username', 'email', 'firstname', 'lastname']));

        if (!$rotate) {
            $pdo->prepare("UPDATE auth_tokens SET last_used_at = NOW() WHERE id = ?")->execute([$row['token_id']]);
            return ['user' => $user, 'refresh_token' => null];
        }

        $family = $row['family_id'];
        if ($row['rotated_at'] !== null
            && strtotime($row['db_now']) - strtotime($row['rotated_at']) > self::ROTATION_GRACE_SECONDS) {
            $newer = $pdo->prepare("SELECT COUNT(*) FROM auth_tokens WHERE family_id = ? AND id > ? AND last_used_at IS NOT NULL");
            $newer->execute([$family, $row['token_id']]);
            if ((int)$newer->fetchColumn() > 0) {
                $pdo->prepare("DELETE FROM auth_tokens WHERE family_id = ?")->execute([$family]);
                error_log("Refresh token used twice: session ended for user {$row['id']}");
                return null;
            }
            $pdo->prepare("UPDATE auth_tokens SET rotated_at = NOW() WHERE family_id = ? AND id > ? AND rotated_at IS NULL")
                ->execute([$family, $row['token_id']]);
        }

        // Tokens from before the columns existed get their family here. Two tabs doing this at
        // once agree on it, because it is derived from the row.
        if ($family === null) {
            $family = md5('session-' . $row['token_id'] . '-' . self::hashRefreshToken($refreshToken));
        }
        $next = self::generateRefreshToken();
        self::insertRefreshToken($pdo, $row['id'], $next, $row['expires_at'], $family);
        $pdo->prepare("UPDATE auth_tokens SET last_used_at = NOW(), family_id = ?, rotated_at = COALESCE(rotated_at, NOW()) WHERE id = ?")
            ->execute([$family, $row['token_id']]);

        return ['user' => $user, 'refresh_token' => $next];
    }

    /**
     * End the sign-in a refresh token belongs to. @return int|null its user id, null if unknown
     */
    public static function endSession($pdo, $refreshToken) {
        $rotate = self::rotationReady($pdo);
        $stmt = $pdo->prepare("SELECT id, user_id" . ($rotate ? ", family_id" : "") . " FROM auth_tokens WHERE token = ?");
        $stmt->execute([self::hashRefreshToken($refreshToken)]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        if (!empty($row['family_id'])) {
            $pdo->prepare("DELETE FROM auth_tokens WHERE family_id = ?")->execute([$row['family_id']]);
        }
        $pdo->prepare("DELETE FROM auth_tokens WHERE id = ?")->execute([$row['id']]);
        return (int)$row['user_id'];
    }

    /**
     * Clean up expired tokens
     */
    /**
     * Opportunistic prune of the three session tables. Called on a successful
     * login, which is the only regular event this host has — there is no cron.
     *
     * I.3 (audit §12.3). Nothing pruned any of these. auth_tokens gained a row
     * per login and lost one only on logout or password change; revoked_tokens
     * kept every logout row forever, past expires_at; password_resets never
     * deleted a USED row. This method existed for auth_tokens alone and had no
     * caller at all.
     *
     * Modelled on auth-microsoft_start's sweep of oauth_login_states, which is
     * the one table that already did this correctly: bounded with LIMIT so a
     * large backlog can never turn a login into a long-running delete, and
     * best-effort so a housekeeping failure never costs anyone their session.
     */
    public static function cleanupExpiredTokens($pdo) {
        try {
            $pdo->exec("DELETE FROM auth_tokens WHERE expires_at <= NOW() LIMIT 200");
        } catch (Throwable $e) {
            error_log("Session sweep (auth_tokens) skipped: " . $e->getMessage());
        }

        try {
            $pdo->exec("DELETE FROM revoked_tokens WHERE expires_at <= NOW() LIMIT 200");
        } catch (Throwable $e) {
            error_log("Session sweep (revoked_tokens) skipped: " . $e->getMessage());
        }

        // Used reset tokens only. An UNUSED one is still live until it expires,
        // and handleResetPassword()'s single-use arbitration reads it.
        try {
            $pdo->exec("DELETE FROM password_resets WHERE used_at IS NOT NULL AND used_at < NOW() - INTERVAL 7 DAY LIMIT 200");
        } catch (Throwable $e) {
            error_log("Session sweep (password_resets) skipped: " . $e->getMessage());
        }

        return true;
    }
}
?>