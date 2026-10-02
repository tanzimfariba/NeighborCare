<?php
/**
 * Tab-isolated NeighborCare user authentication.
 * The browser stores the signed token in sessionStorage, which is unique per tab.
 */

const NC_USER_AUTH_SECRET = 'neighborcare-local-tab-auth-2026-change-this-secret';
const NC_USER_TOKEN_TTL = 43200; // 12 hours

function nc_b64url_encode(string $value): string {
    return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
}

function nc_b64url_decode(string $value): string|false {
    $padding = strlen($value) % 4;
    if ($padding) $value .= str_repeat('=', 4 - $padding);
    return base64_decode(strtr($value, '-_', '+/'), true);
}

function nc_create_user_token(int $userId): string {
    $payload = json_encode([
        'uid' => $userId,
        'iat' => time(),
        'exp' => time() + NC_USER_TOKEN_TTL,
        'nonce' => bin2hex(random_bytes(16)),
    ], JSON_UNESCAPED_SLASHES);

    $encoded = nc_b64url_encode($payload);
    $signature = hash_hmac('sha256', $encoded, NC_USER_AUTH_SECRET, true);
    return $encoded . '.' . nc_b64url_encode($signature);
}

function nc_user_id_from_token(?string $token): ?int {
    if (!$token || !str_contains($token, '.')) return null;

    [$encoded, $signature] = explode('.', $token, 2);
    if ($encoded === '' || $signature === '') return null;

    $provided = nc_b64url_decode($signature);
    if ($provided === false) return null;

    $expected = hash_hmac('sha256', $encoded, NC_USER_AUTH_SECRET, true);
    if (!hash_equals($expected, $provided)) return null;

    $payloadJson = nc_b64url_decode($encoded);
    if ($payloadJson === false) return null;

    $payload = json_decode($payloadJson, true);
    if (!is_array($payload)) return null;

    $uid = (int)($payload['uid'] ?? 0);
    $exp = (int)($payload['exp'] ?? 0);
    if ($uid <= 0 || $exp <= time()) return null;

    return $uid;
}

function nc_get_user_token(): ?string {
    $header = $_SERVER['HTTP_X_USER_TOKEN'] ?? '';
    if ($header !== '') return trim($header);

    $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if (preg_match('/^Bearer\s+(.+)$/i', $auth, $matches)) {
        return trim($matches[1]);
    }

    return null;
}

function nc_current_user_id(mysqli $conn, bool $json = true): ?int {
    $tokenUserId = nc_user_id_from_token(nc_get_user_token());

    // Temporary backwards compatibility for older pages/session-based requests.
    if ($tokenUserId === null && !empty($_SESSION['user_id'])) {
        $tokenUserId = (int)$_SESSION['user_id'];
    }

    if (!$tokenUserId) {
        if ($json) {
            http_response_code(401);
            echo json_encode(['error' => 'You must be logged in.']);
            exit;
        }
        return null;
    }

    $stmt = $conn->prepare("SELECT user_id, first_name, last_name, email, role, status FROM users WHERE user_id = ? LIMIT 1");
    $stmt->bind_param('i', $tokenUserId);
    $stmt->execute();
    $account = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$account || $account['role'] !== 'resident' || $account['status'] !== 'active') {
        if ($json) {
            http_response_code(403);
            echo json_encode(['error' => 'This account is not active.']);
            exit;
        }
        return null;
    }

    return (int)$account['user_id'];
}
