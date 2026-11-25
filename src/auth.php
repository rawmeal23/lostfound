<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/helpers.php';

// CHANGE: Add session-backed account lookup and admin access checks.
function current_user(): ?array
{
    $user_id = $_SESSION['user_id'] ?? null;
    if (!is_int($user_id)) {
        return null;
    }

    $statement = db()->prepare(
        'SELECT id, school_id, full_name, email, role
         FROM users
         WHERE id = :id'
    );
    $statement->execute(['id' => $user_id]);
    $user = $statement->fetch();

    if (!$user) {
        unset($_SESSION['user_id']);
        return null;
    }

    return $user;
}

function require_login(): void
{
    if (current_user() === null) {
        redirect('login.php');
    }
}

function require_admin(): void
{
    $user = current_user();
    if ($user === null) {
        redirect('login.php');
    }

    if ($user['role'] !== 'admin') {
        http_response_code(403);
        $page_title = 'Admin access only | LSPU Lost and Found';
        require __DIR__ . '/../templates/header.php';
        ?>
<main>
  <section><div class="container"><div class="panel notice-card">
    <h1>Admin access only</h1>
    <p>This page is for the Lost and Found office. Your account does not have permission to open it.</p>
    <a class="btn" href="index.php">Back to home</a>
  </div></div></section>
</main>
<?php
        require __DIR__ . '/../templates/footer.php';
        exit;
    }
}

function login_user(string $id_or_email, string $password): bool
{
    $statement = db()->prepare(
        'SELECT id, password_hash
         FROM users
         WHERE school_id = :school_id OR email = :email
         LIMIT 1'
    );
    $statement->execute([
        'school_id' => $id_or_email,
        'email' => $id_or_email,
    ]);
    $user = $statement->fetch();

    if (!$user || !password_verify($password, $user['password_hash'])) {
        return false;
    }

    session_regenerate_id(true);
    $_SESSION['user_id'] = (int) $user['id'];
    return true;
}

function logout_user(): void
{
    $_SESSION = [];

    if (ini_get('session.use_cookies')) {
        $cookie = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires' => time() - 42000,
            'path' => $cookie['path'],
            'domain' => $cookie['domain'],
            'secure' => $cookie['secure'],
            'httponly' => $cookie['httponly'],
            'samesite' => 'Lax',
        ]);
    }

    session_destroy();
}

/*
 * Limit wrong password guesses (needs the login_attempts table from
 * sql/upgrade_privacy_moderation.sql; without it, a per-browser limit is used).
 * 5 wrong tries for the same school ID/email, or 60 from the same computer,
 * lock the login for 15 minutes.
 */
const LOGIN_MAX_PER_ID = 5;
const LOGIN_MAX_PER_IP = 60;
const LOGIN_LOCK_SECONDS = 900;

function login_throttle_key(string $identifier): string
{
    return mb_substr(mb_strtolower(trim($identifier)), 0, 120);
}

// Seconds the person must still wait (0 = allowed to try).
function login_throttle_wait(string $identifier): int
{
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    try {
        $wait = 0;
        $checks = [
            ['identifier', login_throttle_key($identifier), LOGIN_MAX_PER_ID],
            ['ip_address', $ip, LOGIN_MAX_PER_IP],
        ];
        foreach ($checks as [$column, $value, $limit]) {
            $statement = db()->prepare(
                "SELECT COUNT(*) AS tries, TIMESTAMPDIFF(SECOND, MIN(attempted_at), NOW()) AS age
                 FROM login_attempts
                 WHERE $column = :value AND attempted_at > DATE_SUB(NOW(), INTERVAL 15 MINUTE)"
            );
            $statement->execute(['value' => $value]);
            $row = $statement->fetch();
            if ($row && (int) $row['tries'] >= $limit) {
                $wait = max($wait, LOGIN_LOCK_SECONDS - (int) $row['age']);
            }
        }

        return max(0, $wait);
    } catch (PDOException $exception) {
        // Table not created yet: fall back to a limit kept in the session.
        return max(0, (int) ($_SESSION['login_locked_until'] ?? 0) - time());
    }
}

function login_throttle_fail(string $identifier): void
{
    try {
        $insert = db()->prepare('INSERT INTO login_attempts (identifier, ip_address) VALUES (:identifier, :ip)');
        $insert->execute([
            'identifier' => login_throttle_key($identifier),
            'ip' => mb_substr((string) ($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45),
        ]);
        // Keep the table small.
        db()->exec('DELETE FROM login_attempts WHERE attempted_at < DATE_SUB(NOW(), INTERVAL 1 DAY)');
    } catch (PDOException $exception) {
        $_SESSION['login_fails'] = (int) ($_SESSION['login_fails'] ?? 0) + 1;
        if ($_SESSION['login_fails'] >= LOGIN_MAX_PER_ID) {
            $_SESSION['login_fails'] = 0;
            $_SESSION['login_locked_until'] = time() + LOGIN_LOCK_SECONDS;
        }
    }
}

function login_throttle_reset(string $identifier): void
{
    unset($_SESSION['login_fails'], $_SESSION['login_locked_until']);
    try {
        $delete = db()->prepare('DELETE FROM login_attempts WHERE identifier = :identifier');
        $delete->execute(['identifier' => login_throttle_key($identifier)]);
    } catch (PDOException $exception) {
        // Table not created yet: nothing to clear.
    }
}
