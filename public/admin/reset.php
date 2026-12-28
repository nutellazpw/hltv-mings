<?php
declare(strict_types=1);
require __DIR__ . '/../../lib/bootstrap.php';

$token = (string)($_GET['t'] ?? '');
$row = find_password_token($token);
$err = '';

if ($row && $_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $p1 = (string)($_POST['password'] ?? '');
    $p2 = (string)($_POST['password2'] ?? '');
    if (strlen($p1) < 10) {
        $err = 'Use at least 10 characters.';
    } elseif ($p1 !== $p2) {
        $err = 'The two passwords do not match.';
    } else {
        q('UPDATE hm_users SET pass_hash = ? WHERE id = ?', [password_hash($p1, PASSWORD_DEFAULT), $row['user_id']]);
        q('UPDATE hm_password_tokens SET used_at = NOW() WHERE user_id = ? AND used_at IS NULL', [$row['user_id']]);
        session_regenerate_id(true);
        $_SESSION['uid'] = (int)$row['user_id'];
        $_SESSION['login_tries'] = 0;
        flash('Password saved. You are now logged in.');
        redirect('index.php');
    }
}

$invite = $row && $row['purpose'] === 'invite';
page_header($invite ? 'Set your password' : 'Choose a new password', true);
?>
<div class="card form narrow">
  <?php if (!$row): ?>
    <h2>Link not valid</h2>
    <p>This link has expired or has already been used. Reset links are valid for 1 hour, invite links for 7 days.</p>
    <p><a class="btn btn-primary" href="forgot.php">Send a new link</a> <a class="btn btn-ghost" href="login.php">Back to login</a></p>
  <?php else: ?>
    <h2><?= $invite ? 'Welcome, ' . e($row['name']) : 'Choose a new password' ?></h2>
    <p class="small muted">Account: <strong><?= e($row['email']) ?></strong></p>
    <?php if ($err): ?><p class="err"><?= e($err) ?></p><?php endif; ?>
    <form method="post">
      <?= csrf_field() ?>
      <input type="email" name="username" value="<?= e($row['email']) ?>" autocomplete="username" hidden>
      <label class="field"><span>New password (min. 10 characters)</span><input type="password" name="password" minlength="10" required autofocus autocomplete="new-password"></label>
      <label class="field"><span>Repeat password</span><input type="password" name="password2" minlength="10" required autocomplete="new-password"></label>
      <button class="btn btn-primary" type="submit"><?= $invite ? 'Set password and log in' : 'Save and log in' ?></button>
    </form>
  <?php endif; ?>
</div>
<?php page_footer(true);
