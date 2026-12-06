<?php
require_once __DIR__ . '/auth.php';
if (isset($_SESSION['user_id'])) {
    header('Location: index.php');
    exit;
}
$error = '';
$username = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $username = is_string($_POST['username'] ?? null) ? trim($_POST['username']) : '';
    $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
    if ($username === '' || $password === '' || strlen($username) > 100 || strlen($password) > 200) {
        $error = 'Enter a valid username and password.';
    } else {
        try {
            $query = db()->prepare('SELECT user_id, password_hash, role FROM a3_users WHERE username = ?');
            $query->execute([$username]);
            $user = $query->fetch();
            if ($user && password_verify($password, $user['password_hash']) &&
                in_array($user['role'], ['manager', 'technician', 'customer'], true)) {
                session_regenerate_id(true);
                $_SESSION = ['user_id' => (int)$user['user_id']];
                csrf_token();
                header('Location: index.php');
                exit;
            }
            $error = 'The username or password is incorrect.';
        } catch (Throwable $failure) {
            $error = 'Login is unavailable. Check config.php, import veo_setup.sql, and confirm PHP has PDO MySQL enabled.';
        }
    }
}
page_start('Project login');
?>
<p>Use a project application account. Do not enter your Purdue or group MySQL password here.</p>
<?php if ($error !== ''): ?><p class="notice" role="alert"><?= h($error) ?></p><?php endif; ?>
<form method="post" action="login.php" class="card">
    <?php csrf_field(); ?>
    <label for="username">Username</label>
    <input id="username" name="username" required maxlength="100" autocomplete="username" value="<?= h($username) ?>">
    <label for="password">Password</label>
    <input id="password" name="password" type="password" required autocomplete="current-password">
    <button type="submit">Log in</button>
</form>
<?php page_end(); ?>
