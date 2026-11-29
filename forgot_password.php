<?php
/**
 * KISMEC Intern Task & Project Monitoring System
 * Forgot Password (Stateless Email Reset Request)
 */

declare(strict_types=1);

require_once __DIR__ . '/config/setting.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/auth.php';

if (!defined('MAIL_FROM_EMAIL')) {
    define('MAIL_FROM_EMAIL', 'kamal@kismec.org.my');
}
if (!defined('MAIL_FROM_NAME')) {
    define('MAIL_FROM_NAME', 'KISMEC Intern Operations');
}

if (isLoggedIn()) {
    header('Location: ' . BASE_URL . '/dashboard.php');
    exit;
}

$error = '';
$success = '';
$emailValue = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfToken = $_POST['csrf_token'] ?? '';
    $email = trim($_POST['email'] ?? '');
    $emailValue = $email;

    if (!verifyCsrfToken($csrfToken)) {
        $error = 'Invalid security token. Please refresh the page and try again.';
    } elseif (empty($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Please enter a valid official email address.';
    } else {
        $pdo = getDBConnection();
        $stmt = $pdo->prepare('SELECT user_id, full_name, email, password_hash, status FROM users WHERE email = :email LIMIT 1');
        $stmt->execute([':email' => $email]);
        $user = $stmt->fetch();

        if ($user && $user['status'] === 'active') {
            $expires = time() + 1800; // Valid for 30 minutes
            $sig = generatePasswordResetToken((int) $user['user_id'], $expires, $user['password_hash']);
            $resetUrl = BASE_URL . '/reset_password.php?uid=' . (int) $user['user_id']
                . '&exp=' . $expires
                . '&sig=' . urlencode($sig);

            $subject = 'Password Reset Request - ' . APP_NAME;
            $body = "Hello " . $user['full_name'] . ",\r\n\r\n"
                . "We received a request to reset your password for the " . APP_NAME . ".\r\n\r\n"
                . "Click the link below to set a new password (valid for 30 minutes):\r\n"
                . $resetUrl . "\r\n\r\n"
                . "If you did not request a password reset, please ignore this email. Your password will remain unchanged.\r\n\r\n"
                . "Regards,\r\n"
                . MAIL_FROM_NAME . "\r\n";

            $headers = implode("\r\n", [
                'MIME-Version: 1.0',
                'Content-Type: text/plain; charset=UTF-8',
                'From: ' . MAIL_FROM_NAME . ' <' . MAIL_FROM_EMAIL . '>',
                'Reply-To: ' . MAIL_FROM_EMAIL,
                'X-Mailer: PHP/' . phpversion(),
            ]);

            @mail($user['email'], $subject, $body, $headers);
        }

        // Always display a generic message to avoid exposing registered email addresses
        $success = 'If an active account exists for that email address, a password reset link has been sent from '
            . MAIL_FROM_EMAIL . '. Please check your inbox and spam/junk folder.';
        $emailValue = '';
    }
}

$csrfToken = generateCsrfToken();
?>
<!DOCTYPE html>
<html lang="en">

<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=5.0, viewport-fit=cover">
  <title>Forgot Password | <?= APP_NAME ?></title>

  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap"
    rel="stylesheet">
  <link rel="stylesheet" href="<?= BASE_URL ?>/assets/css/glass.css">

  <style>
    .login-container {
      min-height: 100vh;
      display: flex;
      align-items: center;
      justify-content: center;
      padding: 1.5rem;
    }

    .login-card {
      max-width: 460px;
      width: 100%;
      background: rgba(15, 23, 42, 0.75);
      backdrop-filter: blur(16px);
      -webkit-backdrop-filter: blur(16px);
      border: 1px solid rgba(255, 255, 255, 0.2);
      border-radius: 20px;
      box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.6);
      padding: 2.5rem;
    }

    @media (max-width: 480px) {
      .login-container {
        padding: 1rem;
      }

      .login-card {
        padding: 1.5rem 1.25rem;
        border-radius: 16px;
      }
    }
  </style>
</head>

<body>

  <div class="login-container">
    <div class="login-card">
      <div style="text-align:center;margin-bottom:2rem;">
        <div
          style="display:inline-flex;padding:0.75rem;border-radius:14px;background:linear-gradient(135deg, rgba(99,102,241,0.2), rgba(56,189,248,0.2));border:1px solid rgba(99,102,241,0.4);margin-bottom:1rem;">
          <svg width="36" height="36" fill="none" stroke="#6366f1" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
              d="M15 7a2 2 0 012 2m4 0a6 6 0 01-7.743 5.743L11 17H9v2H7v2H4a1 1 0 01-1-1v-2.586a1 1 0 01.293-.707l5.964-5.964A6 6 0 1121 9z" />
          </svg>
        </div>
        <h1 style="font-size:1.45rem;font-weight:800;letter-spacing:-0.02em;color:#fff;">Reset Your Password</h1>
        <p style="font-size:0.85rem;color:var(--text-muted);margin-top:0.35rem;">Enter your registered email to receive
          a 30-minute reset link.</p>
      </div>

      <?php if (!empty($error)): ?>
        <div class="glass-toast error" style="margin-bottom:1.5rem;animation:none;max-width:none;">
          <?= htmlspecialchars($error) ?>
        </div>
      <?php endif; ?>

      <?php if (!empty($success)): ?>
        <div class="glass-toast success" style="margin-bottom:1.5rem;animation:none;max-width:none;">
          <?= htmlspecialchars($success) ?>
        </div>
      <?php endif; ?>

      <form method="POST" action="<?= BASE_URL ?>/forgot_password.php">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">

        <div class="form-group" style="margin-bottom:1.5rem;">
          <label class="form-label" for="reset_email">Official Email Address</label>
          <input type="email" name="email" id="reset_email" class="glass-input" placeholder="e.g. name@kismec.org.my"
            value="<?= htmlspecialchars($emailValue) ?>" required autocomplete="email">
        </div>

        <button type="submit" class="glass-btn glass-btn-primary" style="width:100%;padding:0.75rem;font-size:0.95rem;">
          Send Reset Link
        </button>
      </form>

      <div style="margin-top:1.75rem;padding-top:1.25rem;border-top:1px solid rgba(255,255,255,0.1);text-align:center;">
        <a href="<?= BASE_URL ?>/index.php"
          style="font-size:0.85rem;color:#93c5fd;text-decoration:none;font-weight:600;">
          &larr; Back to Sign In
        </a>
      </div>
    </div>
  </div>

</body>

</html>
