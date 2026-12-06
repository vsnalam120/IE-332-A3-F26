<?php
require_once __DIR__ . '/db.php';
date_default_timezone_set('America/Indiana/Indianapolis');
ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
$isHttps = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
$scriptDirectory = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/'));
$cookiePath = ($scriptDirectory === '/' || $scriptDirectory === '.') ? '/' : rtrim($scriptDirectory, '/') . '/';
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_name('ie332_veo_starter');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => $cookiePath,
        'secure' => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax'
    ]);
    session_start();
}
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');

// AUTH-01: Escape browser output; SQL parameters solve a different problem.
function h($value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
function csrf_token(): string
{
    if (!isset($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}
function csrf_field(): void
{
    echo '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">';
}
// AUTH-03: Anti-forgery token; it does not replace authorization.
function require_csrf(): void
{
    $posted = $_POST['csrf'] ?? null;
    if (!is_string($posted) || !hash_equals(csrf_token(), $posted)) {
        http_response_code(403);
        exit('The form session expired or its token was invalid. Reload the page and try again.');
    }
}
function require_login(): array
{
    if (!isset($_SESSION['user_id'])) {
        header('Location: login.php');
        exit;
    }
    // AUTH-02: Re-read the role so changing a role in the database takes effect promptly.
    try {
        $query = db()->prepare('SELECT user_id, username, role, rider_id FROM a3_users WHERE user_id = ?');
        $query->execute([(int)$_SESSION['user_id']]);
        $user = $query->fetch();
    } catch (Throwable $error) {
        http_response_code(503);
        exit('The application cannot check access right now. Check the database connection and imported tables.');
    }
    if (!$user || !in_array($user['role'], ['manager', 'technician', 'customer'], true)) {
        $_SESSION = [];
        header('Location: login.php');
        exit;
    }
    return $user;
}
function require_role(array $user, string $role): void
{
    if ($user['role'] !== $role) {
        http_response_code(403);
        page_start('Access denied', $user);
        echo '<p class="notice">Your role cannot access this action.</p><p><a href="index.php">Return to home</a></p>';
        page_end();
        exit;
    }
}
function page_start(string $title, ?array $user = null): void
{
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">';
    echo '<title>' . h($title) . ' | IE332 A3</title><link rel="stylesheet" href="styles.css"><script src="app.js" defer></script></head><body>';
    echo '<header><div class="brand">VEO Campus Operations <span>IE332 teaching prototype</span></div>';
    if ($user) {
        echo '<p>Signed in as ' . h($user['username']) . ' (' . h($user['role']) . ')</p><nav aria-label="Main">';
        echo '<a href="index.php">Home</a>';
        if ($user['role'] === 'customer') {
            echo '<a href="rides.php">My ride orders</a>';
        } else {
            echo '<a href="dashboard.php">Dashboard</a>';
            if ($user['role'] === 'manager') echo '<a href="procurement.php">Parts receipt</a>';
            echo '<a href="maintenance.php">Maintenance</a><a href="charging.php">Charging</a><a href="allocation.php">Relocation</a><a href="history.php">Bicycle history</a><a href="extension.php">Extension</a>';
        }
        echo '<a href="password.php">Change password</a></nav><form class="logout" action="logout.php" method="post">';
        csrf_field();
        echo '<button type="submit">Log out</button></form>';
    }
    echo '</header><main><h1>' . h($title) . '</h1>';
}
function page_end(): void
{
    echo '</main><footer>Synthetic educational data. Not an official VEO service.</footer></body></html>';
}

// AUTH-04: Supplied generic replay protection. Use a literal purpose per write workflow.
function submission_token(string $purpose): string
{
    if (!isset($_SESSION['submission_tokens'][$purpose])) {
        $_SESSION['submission_tokens'][$purpose] = bin2hex(random_bytes(32));
    }
    return $_SESSION['submission_tokens'][$purpose];
}
function submission_field(string $purpose): void
{
    echo '<input type="hidden" name="submission_nonce" value="' . h(submission_token($purpose)) . '">';
}
function require_submission_token(string $purpose): void
{
    $posted = $_POST['submission_nonce'] ?? null;
    if (!is_string($posted) || !hash_equals(submission_token($purpose), $posted)) {
        throw new InvalidArgumentException('This form was already used or is outdated. Reload it before saving.');
    }
}
function rotate_submission_token(string $purpose): void
{
    $_SESSION['submission_tokens'][$purpose] = bin2hex(random_bytes(32));
}

// AUTH-05: assignment ownership is checked using a value read from the database.
// Never pass a posted assigned_to value here as the authority for access.
// Early/read-only guard only: inside transactions recheck saved ownership and
// throw on rejection so your transaction handler can explicitly roll back.
function require_technician_assignment(array $user, int $assignedUserId): void
{
    require_role($user, 'technician');
    if ((int)$user['user_id'] !== $assignedUserId) {
        http_response_code(403);
        page_start('Access denied', $user);
        echo '<p class="notice">This job is assigned to a different technician.</p>';
        page_end();
        exit;
    }
}

// Deny customer access at the endpoint, not only by hiding navigation links.
function require_staff(array $user): void
{
    if (!in_array($user['role'], ['manager', 'technician'], true)) {
        http_response_code(403);
        page_start('Access denied', $user);
        echo '<p class="notice">This page is for staff accounts.</p>';
        page_end();
        exit;
    }
}
