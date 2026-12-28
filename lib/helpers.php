<?php
declare(strict_types=1);

function cfg(string $key, $default = null)
{
    $v = $GLOBALS['CFG'];
    foreach (explode('.', $key) as $k) {
        if (!is_array($v) || !array_key_exists($k, $v)) return $default;
        $v = $v[$k];
    }
    return $v;
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $dsn = sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', cfg('db.host'), cfg('db.name'));
        $pdo = new PDO($dsn, cfg('db.user'), cfg('db.pass'), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    }
    return $pdo;
}

function q(string $sql, array $params = []): PDOStatement
{
    $st = db()->prepare($sql);
    $st->execute($params);
    return $st;
}

function e($s): string
{
    return htmlspecialchars((string)($s ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function url(string $path = ''): string
{
    return rtrim((string)cfg('base_url'), '/') . '/' . ltrim($path, '/');
}

function redirect(string $to): void
{
    header('Location: ' . $to);
    exit;
}

/* ---------- CSRF ---------- */
function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf'];
}
function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . e(csrf_token()) . '">';
}
function csrf_check(): void
{
    if (!hash_equals($_SESSION['csrf'] ?? '', (string)($_POST['csrf'] ?? ''))) {
        http_response_code(419);
        exit('Session expired. Go back, refresh the page and try again.');
    }
}

/* ---------- Flash ---------- */
function flash(string $msg, string $type = 'ok'): void
{
    $_SESSION['flash'][] = [$type, $msg];
}
function flashes(): array
{
    $f = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $f;
}

/* ---------- Settings ---------- */
function setting(string $k, $default = null)
{
    static $cache = null;
    if ($cache === null) {
        $cache = [];
        foreach (q('SELECT k, v FROM hm_settings')->fetchAll() as $r) $cache[$r['k']] = $r['v'];
    }
    return $cache[$k] ?? $default;
}
function set_setting(string $k, string $v): void
{
    q('INSERT INTO hm_settings (k, v) VALUES (?, ?) ON DUPLICATE KEY UPDATE v = VALUES(v)', [$k, $v]);
}

/* ---------- Auth ---------- */
function current_user(): ?array
{
    static $u = false;
    if ($u === false) {
        $u = null;
        if (!empty($_SESSION['uid'])) {
            $u = q('SELECT id, name, email, role FROM hm_users WHERE id = ?', [$_SESSION['uid']])->fetch() ?: null;
        }
    }
    return $u;
}
function is_admin(): bool
{
    return (current_user()['role'] ?? '') === 'admin';
}
function require_login(): array
{
    $u = current_user();
    if (!$u) redirect('login.php');
    return $u;
}
function require_admin(): array
{
    $u = require_login();
    if ($u['role'] !== 'admin') {
        http_response_code(403);
        exit('Main admins only.');
    }
    return $u;
}
/** Activity IDs the current user may see. Admins: all. */
function allowed_activity_ids(): array
{
    $u = current_user();
    if (!$u) return [];
    if ($u['role'] === 'admin') {
        return array_map('intval', q('SELECT id FROM hm_activities')->fetchAll(PDO::FETCH_COLUMN));
    }
    return array_map('intval', q('SELECT activity_id FROM hm_user_activity WHERE user_id = ?', [$u['id']])->fetchAll(PDO::FETCH_COLUMN));
}
function can_access_activity(int $activityId): bool
{
    return in_array($activityId, allowed_activity_ids(), true);
}
function require_activity(int $activityId): void
{
    if (!can_access_activity($activityId)) {
        http_response_code(403);
        exit('You do not have access to this activity.');
    }
}

/* ---------- Domain helpers ---------- */
function activities(bool $onlyOpen = false): array
{
    $sql = 'SELECT a.*,
              (SELECT COUNT(*) FROM hm_signups s WHERE s.activity_id = a.id AND s.status = \'accepted\') AS accepted_count
            FROM hm_activities a' . ($onlyOpen ? ' WHERE a.is_open = 1' : '') . ' ORDER BY a.sort_order, a.id';
    return q($sql)->fetchAll();
}
function activity(int $id): ?array
{
    $r = q('SELECT a.*, (SELECT COUNT(*) FROM hm_signups s WHERE s.activity_id = a.id AND s.status = \'accepted\') AS accepted_count
            FROM hm_activities a WHERE a.id = ?', [$id])->fetch();
    return $r ?: null;
}
function has_room(array $a): bool
{
    return (int)$a['capacity'] === 0 || (int)$a['accepted_count'] < (int)$a['capacity'];
}
function capacity_label(array $a): string
{
    return (int)$a['capacity'] === 0
        ? $a['accepted_count'] . ' / ∞'
        : $a['accepted_count'] . ' / ' . $a['capacity'];
}
function status_link(array $signup): string
{
    return url('status.php?t=' . $signup['token']);
}
function full_name(array $s): string
{
    return trim($s['first_name'] . ' ' . $s['last_name']);
}

/* ---------- Activity images ---------- */
/** Public URL for an activity image (uploaded file or external https URL), or null. */
function activity_image(?array $a, bool $admin = false): ?string
{
    $img = trim((string)($a['image'] ?? ''));
    if ($img === '') return null;
    if (preg_match('#^https://#i', $img)) return $img;
    return ($admin ? '../' : '') . ltrim($img, '/');
}

/* ---------- Schema upgrades for databases created by an older install.sql ---------- */
function migrate(): void
{
    $v = (int)setting('schema_version', '1');
    if ($v < 2) {
        $has = q("SHOW COLUMNS FROM hm_activities LIKE 'image'")->fetch();
        if (!$has) q('ALTER TABLE hm_activities ADD COLUMN image VARCHAR(500) NULL AFTER results_published');
        $U = 'https://images.unsplash.com/photo-%s?w=1200&h=675&fit=crop&q=80&auto=format';
        $defaults = [
            'Shooting range 1 (Barutana)' => '1577905027675-fcbe1521b1c8',
            'Shooting range 2 (Mus)' => '1687384475723-6a1c70a91920',
            'Padel by GRID' => '1657704358775-ed705c7388d2',
            'Football tournament' => '1431324155629-1a6deb1dec8d',
            'Karting' => '1640084347692-e8f6b84caa7c',
            'Pilates' => '1747239685045-fcbcf98985db',
        ];
        foreach ($defaults as $name => $id) {
            q("UPDATE hm_activities SET image = ? WHERE name = ? AND (image IS NULL OR image = '')", [sprintf($U, $id), $name]);
        }
        set_setting('schema_version', '2');
        $v = 2;
    }
    if ($v < 3) {
        if (!q("SHOW COLUMNS FROM hm_signups LIKE 'discord'")->fetch()) {
            q('ALTER TABLE hm_signups ADD COLUMN discord VARCHAR(64) NULL AFTER phone');
        }
        set_setting('schema_version', '3');
        $v = 3;
    }
    if ($v < 4) {
        if (!q("SHOW COLUMNS FROM hm_signups LIKE 'company'")->fetch()) {
            q('ALTER TABLE hm_signups ADD COLUMN company VARCHAR(160) NULL AFTER discord');
        }
        if (!q("SHOW COLUMNS FROM hm_signups LIKE 'notified'")->fetch()) {
            q('ALTER TABLE hm_signups ADD COLUMN notified VARCHAR(16) NULL AFTER status');
            // decisions made so far were emailed immediately (old behaviour)
            q("UPDATE hm_signups SET notified = status WHERE status IN ('accepted','declined')");
        }
        set_setting('schema_version', '4');
        $v = 4;
    }
    if ($v < 5) {
        q("CREATE TABLE IF NOT EXISTS hm_password_tokens (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL,
            token_hash CHAR(64) NOT NULL UNIQUE,
            purpose ENUM('reset','invite') NOT NULL,
            expires_at DATETIME NOT NULL,
            used_at DATETIME NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (user_id) REFERENCES hm_users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        set_setting('schema_version', '5');
    }
}

/* ---------- Password reset / invite links ---------- */
/** Creates a one-time link token for a user and returns the raw token (only its hash is stored). */
function create_password_token(int $userId, string $purpose): string
{
    $token = bin2hex(random_bytes(32));
    $hours = $purpose === 'invite' ? 24 * 7 : 1;
    // one live link per user: older unused links stop working
    q('UPDATE hm_password_tokens SET used_at = NOW() WHERE user_id = ? AND used_at IS NULL', [$userId]);
    q('INSERT INTO hm_password_tokens (user_id, token_hash, purpose, expires_at) VALUES (?, ?, ?, DATE_ADD(NOW(), INTERVAL ? HOUR))',
      [$userId, hash('sha256', $token), $purpose, $hours]);
    return $token;
}

/** Returns the token row joined with its user if the token is valid, else null. */
function find_password_token(string $token): ?array
{
    if (!preg_match('/^[a-f0-9]{64}$/', $token)) return null;
    $r = q('SELECT t.*, u.name, u.email FROM hm_password_tokens t JOIN hm_users u ON u.id = t.user_id
            WHERE t.token_hash = ? AND t.used_at IS NULL AND t.expires_at > NOW()', [hash('sha256', $token)])->fetch();
    return $r ?: null;
}

function send_password_link(array $user, string $purpose): bool
{
    $link = url('admin/reset.php?t=' . create_password_token((int)$user['id'], $purpose));
    if ($purpose === 'invite') {
        return send_mail($user['email'], 'You have been added to HLTV Awards Mingle', [
            'Hi ' . e($user['name']) . ',',
            'You have been given access to the HLTV Awards Mingle admin panel. Click the button below to choose your password and log in.',
            'This link works once and is valid for 7 days.',
        ], ['Set my password', $link]);
    }
    return send_mail($user['email'], 'Reset your HLTV Awards Mingle password', [
        'Hi ' . e($user['name']) . ',',
        'Someone (hopefully you) asked to reset the password for your HLTV Awards Mingle admin account. Click the button below to choose a new one.',
        'This link works once and is valid for 1 hour. If you did not ask for this, you can ignore this email and your password stays the same.',
    ], ['Choose a new password', $link]);
}

/** Accepted/declined guests whose current decision has not been emailed yet. */
function unsent_decisions(): array
{
    return q("SELECT * FROM hm_signups WHERE status IN ('accepted','declined') AND (notified IS NULL OR notified <> status) ORDER BY id")->fetchAll();
}

/** Normalise a Discord handle: trims, drops a leading @. Returns null if it doesn't look like one. */
function clean_discord(string $s): ?string
{
    $s = ltrim(trim($s), '@');
    // new usernames: 2-32 chars a-z 0-9 _ . ; legacy: Name#1234
    if (preg_match('/^[A-Za-z0-9_.]{2,32}$/', $s) || preg_match('/^[^@#:`\s][^@#:`]{0,30}[^@#:`\s]#\d{4}$/u', $s)) return $s;
    return null;
}
