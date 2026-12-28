<?php
declare(strict_types=1);
require __DIR__ . '/../../lib/bootstrap.php';

if (current_user()) redirect('index.php');

$sent = false;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    // Light rate limit per browser session.
    $_SESSION['reset_tries'] = ($_SESSION['reset_tries'] ?? 0) + 1;
    if ($_SESSION['reset_tries'] > 5) sleep(min(10, $_SESSION['reset_tries'] - 5));

    $email = mb_strtolower(trim((string)($_POST['email'] ?? '')));
    $u = filter_var($email, FILTER_VALIDATE_EMAIL) ? q('SELECT * FROM hm_users WHERE email = ?', [$email])->fetch() : null;
    if ($u) {
        // At most 3 reset emails per account per hour.
        $recent = (int)q("SELECT COUNT(*) FROM hm_password_tokens WHERE user_id = ? AND purpose = 'reset' AND created_at > DATE_SUB(NOW(), INTERVAL 1 HOUR)", [$u['id']])->fetchColumn();
        if ($recent < 3) send_password_link($u, 'reset');
    }
    // Same answer whether or not the address has an account.
    $sent = true;
}
page_header('Forgot password', true);
?>
<div class="card form narrow">
  <h2>Forgot password</h2>
  <?php if ($sent): ?>
    <p>If that address has an organiser account, we have sent it a link to choose a new password. The link is valid for 1 hour.</p>
    <p class="small muted">Nothing arrived after a few minutes? Check spam, or ask a main admin to send you a new link from Team.</p>
    <p><a class="btn" href="login.php">Back to login</a></p>
  <?php else: ?>
    <p class="small muted">Enter the email you log in with and we'll send you a link to choose a new password.</p>
    <form method="post">
      <?= csrf_field() ?>
      <label class="field"><span>Email</span><input type="email" name="email" required autofocus autocomplete="username"></label>
      <div class="form-actions">
        <button class="btn btn-primary" type="submit">Send reset link</button>
        <a class="btn btn-ghost" href="login.php">Back to login</a>
      </div>
    </form>
  <?php endif; ?>
</div>
<?php page_footer(true);
