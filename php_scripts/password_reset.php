<?php
function ensurePasswordResetSchema(mysqli $link): void {
    $link->query('CREATE TABLE IF NOT EXISTS password_reset_tokens (id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NOT NULL, token_hash CHAR(64) NOT NULL UNIQUE, expires_at DATETIME NOT NULL, used_at DATETIME NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, KEY idx_reset_user (user_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
}

function findPasswordResetUser(mysqli $link, string $identifier): ?array
{
    $stmt = $link->prepare('SELECT ID, LOGIN_ID, EMAIL FROM ' . tn('TBL_USERS') .
        " WHERE (LOGIN_ID = ? OR EMAIL = ?) AND STATUS = 'Active' ORDER BY (LOGIN_ID = ?) DESC LIMIT 1");
    $stmt->bind_param('sss', $identifier, $identifier, $identifier);
    $stmt->execute();
    $user = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $user;
}

function sendPasswordResetMessage(mysqli $link, array $user, string $token, int $validFor, string $subject, string $body, bool $replacePrior = false): bool
{
    $address = trim((string)($user['EMAIL'] ?? ''));
    if (!filter_var($address, FILTER_VALIDATE_EMAIL)) {
        $address = trim((string)($user['LOGIN_ID'] ?? ''));
    }
    if (!filter_var($address, FILTER_VALIDATE_EMAIL)) {
        error_log('[Password reset] The account has no valid recovery email address.');
        return false;
    }

    ensurePasswordResetSchema($link);
    $userId = (int)$user['ID'];
    $hash = hash('sha256', $token);
    $expiresAt = date('Y-m-d H:i:s', time() + $validFor);
    $stmt = $link->prepare('INSERT INTO password_reset_tokens (user_id, token_hash, expires_at) VALUES (?, ?, ?)');
    if (!$stmt) {
        error_log('[Password reset] Could not prepare reset request.');
        return false;
    }
    $stmt->bind_param('iss', $userId, $hash, $expiresAt);
    $saved = $stmt->execute();
    $requestId = (int)$stmt->insert_id;
    $stmt->close();
    if (!$saved || $requestId === 0) {
        error_log('[Password reset] Could not save reset request.');
        return false;
    }

    require_once __DIR__ . '/mailer.php';
    $accepted = sendSystemEmail($address, $subject, $body);
    if (!$accepted) {
        $stmt = $link->prepare('DELETE FROM password_reset_tokens WHERE id = ? AND used_at IS NULL');
        $stmt->bind_param('i', $requestId);
        $stmt->execute();
        $stmt->close();
    } elseif ($replacePrior) {
        $stmt = $link->prepare('UPDATE password_reset_tokens SET used_at = NOW() WHERE user_id = ? AND id < ? AND used_at IS NULL');
        $stmt->bind_param('ii', $userId, $requestId);
        $stmt->execute();
        $stmt->close();
    }
    return $accepted;
}

function consumePasswordReset(mysqli $link, string $token, string $password): bool {
    if (!preg_match('/^[a-f0-9]{64}$/', $token) || strlen($password) < 8) return false;
    ensurePasswordResetSchema($link);
    $hash = hash('sha256', $token);
    $link->begin_transaction();
    try {
        $stmt = $link->prepare("SELECT r.id, r.user_id FROM password_reset_tokens r JOIN " . tn('TBL_USERS') . " u ON u.ID = r.user_id WHERE r.token_hash = ? AND r.used_at IS NULL AND r.expires_at > NOW() AND u.STATUS = 'Active' FOR UPDATE");
        $stmt->bind_param('s', $hash);
        $stmt->execute(); $reset = $stmt->get_result()->fetch_assoc(); $stmt->close();
        if (!$reset) { $link->rollback(); return false; }
        $passwordHash = password_hash($password, PASSWORD_DEFAULT);
        $stmt = $link->prepare('UPDATE ' . tn('TBL_USERS') . ' SET PASSWORD = ? WHERE ID = ?');
        $stmt->bind_param('si', $passwordHash, $reset['user_id']);
        if (!$stmt->execute()) throw new RuntimeException('Password update failed');
        $stmt->close();
        $stmt = $link->prepare('UPDATE password_reset_tokens SET used_at = NOW() WHERE user_id = ? AND used_at IS NULL');
        $stmt->bind_param('i', $reset['user_id']);
        if (!$stmt->execute()) throw new RuntimeException('Token update failed');
        $stmt->close();
        $stmt = $link->prepare('UPDATE ' . tn('TBL_API_TOKENS') . ' SET is_active = 0 WHERE user_id = ?');
        $stmt->bind_param('i', $reset['user_id']);
        if (!$stmt->execute()) throw new RuntimeException('Session update failed');
        $stmt->close(); $link->commit();
        return true;
    } catch (Throwable $e) { $link->rollback(); error_log('Password reset failed: ' . $e->getMessage()); return false; }
}
