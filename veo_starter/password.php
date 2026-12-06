<?php
// Supplied setup helper. Changing demo passwords is not an assessed project feature.
require_once __DIR__ . '/auth.php';
$user = require_login();
$error = '';
$success = false;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $current = is_string($_POST['current_password'] ?? null) ? $_POST['current_password'] : '';
    $new = is_string($_POST['new_password'] ?? null) ? $_POST['new_password'] : '';
    $confirmation = is_string($_POST['confirm_password'] ?? null) ? $_POST['confirm_password'] : '';
    if ($current === '' || strlen($current) > 200) {
        $error = 'Enter your current application password.';
    } elseif (strlen($new) < 12 || strlen($new) > 72) {
        $error = 'Choose a new password of 12 to 72 bytes. Plain letters, numbers, and symbols use one byte each.';
    } elseif (strpos($new, "\0") !== false) {
        $error = 'The password contains an unsupported character.';
    } elseif ($new !== $confirmation) {
        $error = 'The new password and confirmation do not match.';
    } else {
        try {
            $query = db()->prepare('SELECT password_hash FROM a3_users WHERE user_id = ?');
            $query->execute([(int)$user['user_id']]);
            $saved = $query->fetch();
            if (!$saved || !password_verify($current, $saved['password_hash'])) {
                $error = 'The current application password is incorrect.';
            } elseif (password_verify($new, $saved['password_hash'])) {
                $error = 'Choose a password different from the current password.';
            } else {
                $hash = password_hash($new, PASSWORD_DEFAULT);
                if (!is_string($hash)) {
                    throw new RuntimeException('Password hashing was unavailable.');
                }
                // The old hash protects against two simultaneous password changes.
                $update = db()->prepare('UPDATE a3_users SET password_hash = ? WHERE user_id = ? AND password_hash = ?');
                $update->execute([$hash, (int)$user['user_id'], $saved['password_hash']]);
                if ($update->rowCount() !== 1) {
                    $error = 'The account changed during this request. Reload and try again.';
                } else {
                    session_regenerate_id(true);
                    unset($_SESSION['csrf']);
                    csrf_token();
                    // Redirect so refreshing does not resubmit the password form.
                    $_SESSION['password_changed'] = true;
                    header('Location: password.php');
                    exit;
                }
            }
        } catch (Throwable $failure) {
            $error = 'The password could not be changed. Check the database connection and try again.';
        }
    }
}
if (!empty($_SESSION['password_changed'])) {
    $success = true;
    unset($_SESSION['password_changed']);
}
page_start('Change application password', $user);
?>
<p>Change the password for <strong><?= h($user['username']) ?></strong>. This changes only this project's application login; it does not change a Purdue or MySQL password.</p>
<p>Use a unique project-only password, not a personal account password. If the PHP application is hosted later, change all five demo accounts before sharing application access through the approved private channel. For current local testing, use the documented local accounts.</p>
<?php if ($error !== ''): ?><p class="notice" role="alert"><?= h($error) ?></p><?php endif; ?>
<?php if ($success): ?><p class="success" role="status">Your application password was changed. Log out and sign in with the new password to verify it.</p><?php endif; ?>
<form method="post" action="password.php" class="card">
    <?php csrf_field(); ?>
    <label for="current_password">Current application password</label>
    <input id="current_password" name="current_password" type="password" required autocomplete="current-password">
    <label for="new_password">New application password</label>
    <input id="new_password" name="new_password" type="password" required minlength="12" maxlength="72" autocomplete="new-password" aria-describedby="password_hint">
    <p id="password_hint">Use 12 to 72 ASCII characters, or an equivalent password within the server's 72-byte limit.</p>
    <label for="confirm_password">Confirm new password</label>
    <input id="confirm_password" name="confirm_password" type="password" required autocomplete="new-password">
    <button type="submit">Change password</button>
</form>
<?php page_end(); ?>
