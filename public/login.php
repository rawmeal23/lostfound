<?php
declare(strict_types=1);

require_once __DIR__ . '/../src/helpers.php';
require_once __DIR__ . '/../src/auth.php';

// CHANGE: Authenticate admin and campus accounts using the database session.
$error_message = '';
$page_title = 'Login | LSPU Lost and Found';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $identifier = $_POST['id_or_email'] ?? '';
    $password = $_POST['password'] ?? '';

    // Wrong guesses are limited: 5 wrong tries for one account (or 20 from one computer)
    // lock the login for 15 minutes. See login_throttle_wait() in src/auth.php.
    $identifier_text = is_string($identifier) ? trim($identifier) : '';
    $wait_seconds = login_throttle_wait($identifier_text);
    if ($wait_seconds > 0) {
        $error_message = 'Too many wrong tries. Please wait ' . (int) ceil($wait_seconds / 60) . ' minute(s) and try again.';
    } elseif (is_string($identifier) && is_string($password) && login_user($identifier_text, $password)) {
        login_throttle_reset($identifier_text);
        $user = current_user();
        redirect($user !== null && $user['role'] === 'admin' ? 'admin.php' : 'index.php');
    } else {
        login_throttle_fail($identifier_text);
        $error_message = 'The school ID/email or password was not recognized.';
    }
}

require __DIR__ . '/../templates/header.php';
?>
<link rel="stylesheet" href="assets/css/login.css">
<style>
  /* Styles for this page live here, so this one file is enough (no cached CSS can hide them). */

  /* White card: no colored bar on top */
  .login-page .panel::before{display:none}

  /* Forgot password: click the link to show the message */
  .forgot{margin-top:14px;text-align:center}
  .forgot summary{
    display:inline-block;cursor:pointer;list-style:none;
    color:#164a9e;font-weight:600;font-size:.95rem;
  }
  .forgot summary::-webkit-details-marker{display:none}
  .forgot summary:hover{text-decoration:underline}
  .forgot summary:focus-visible{outline:3px solid rgba(30,92,198,.35);outline-offset:3px;border-radius:4px}
  .forgot .msg{margin:12px 0 0;text-align:left}
</style>
<main class="login-page">
  <div class="page-head"><div class="container"><h1>Campus Login</h1><p>Use your campus account to continue.</p></div></div>
  <section><div class="container" style="max-width:520px">
    <div class="panel">
      <?php if ($error_message !== ''): ?>
        <p class="msg show" role="alert" style="background:#fde8e7;border-color:#e1aaa5;color:#8a1f17"><?= e($error_message) ?></p>
      <?php endif; ?>
      <form method="post" action="login.php">
        <?= csrf_field() ?>
        <div class="field">
          <label for="id_or_email">School ID or email</label>
          <input id="id_or_email" name="id_or_email" required autocomplete="username">
        </div>
        <div class="field" style="margin-top:12px">
          <label for="password">Password</label>
          <input type="password" id="password" name="password" required autocomplete="current-password">
        </div>
        <button class="btn" style="margin-top:16px">Login</button>
      </form>
      <!-- Forgot password: no reset page, the user is sent to the admin office. -->
      <details class="forgot">
        <summary>Forgot password?</summary>
        <p class="msg show" role="status">Go to the admin office to process your request.</p>
      </details>
      <p class="meta" style="margin:16px 0 0;text-align:center">No account yet? <a href="register.php">Register here</a>.</p>
    </div>
  </div></section>
</main>
<?php require __DIR__ . '/../templates/footer.php'; ?>
