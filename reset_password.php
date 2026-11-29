<?php
/**
 * KISMEC Intern Task & Project Monitoring System
 * Reset Password (Verify Stateless HMAC Token & Update Password)
 */

declare(strict_types=1);

require_once __DIR__ . '/config/setting.php';
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/includes/auth.php';

if (isLoggedIn()) {
    header('Location: ' . BASE_URL . '/dashboard.php');
    exit;
}

$uid = (int) ($_POST['uid'] ?? $_GET['uid'] ?? 0);
$exp = (int) ($_POST['exp'] ?? $_GET['exp'] ?? 0);
$sig = trim((string) ($_POST['sig'] ?? $_GET['sig'] ?? ''));

$error = '';
$success = '';
$tokenValid = false;
$user = null;

$pdo = getDBConnection();
if ($uid > 0 && $exp >= time() && $sig !== '') {
    $stmt = $pdo->prepare('SELECT user_id, full_name, email, password_hash, status FROM users WHERE user_id = :uid LIMIT 1');
    $stmt->execute([':uid' => $uid]);
    $user = $stmt->fetch();

    if ($user && $user['status'] === 'active' && verifyPasswordResetToken($uid, $exp, $user['password_hash'], $sig)) {
        $tokenValid = true;
    }
}

if (!$tokenValid && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    $error = 'This password reset link is invalid or has expired. Please request a new one.';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrfToken = $_POST['csrf_token'] ?? '';
    $newPassword = $_POST['new_password'] ?? '';
    $confirmPassword = $_POST['confirm_password'] ?? '';

    if (!$tokenValid) {
        $error = 'This password reset link is invalid or has expired. Please request a new one.';
    } elseif (!verifyCsrfToken($csrfToken)) {
        $error = 'Invalid security token. Please refresh the page and try again.';
    } elseif (strlen($newPassword) < 8) {
        $error = 'New password must be at least 8 characters long.';
    } elseif ($newPassword !== $confirmPassword) {
        $error = 'Passwords do not match. Please re-enter them.';
    } else {
        $newHash = password_hash($newPassword, PASSWORD_DEFAULT);
        $updateStmt = $pdo->prepare('UPDATE users SET password_hash = :hash WHERE user_id = :uid LIMIT 1');
        $updateStmt->execute([
            ':hash' => $newHash,
            ':uid'  => $uid,
        ]);

        $success = 'Your password has been updated successfully. You can now sign in with your new password.';
        $tokenValid = false;
    }
}

$csrfToken = generateCsrfToken();
?>
<!DOCTYPE html>
<html lang="en">

<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=5.0, viewport-fit=cover">
  <title>Set New Password | <?= APP_NAME ?></title>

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
              d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z" />
          </svg>
        </div>
        <h1 style="font-size:1.45rem;font-weight:800;letter-spacing:-0.02em;color:#fff;">Set New Password</h1>
        <p style="font-size:0.85rem;color:var(--text-muted);margin-top:0.35rem;">
          <?= $user && $tokenValid ? 'Account: ' . htmlspecialchars($user['email']) : 'Password recovery' ?>
        </p>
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
        <a href="<?= BASE_URL ?>/index.php" class="glass-btn glass-btn-primary"
          style="display:block;text-align:center;width:100%;padding:0.75rem;font-size:0.95rem;text-decoration:none;">
          Sign In to Portal
        </a>
      <?php elseif ($tokenValid): ?>
        <form method="POST" action="<?= BASE_URL ?>/reset_password.php">
          <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrfToken) ?>">
          <input type="hidden" name="uid" value="<?= (int) $uid ?>">
          <input type="hidden" name="exp" value="<?= (int) $exp ?>">
          <input type="hidden" name="sig" value="<?= htmlspecialchars($sig) ?>">

          <div class="form-group">
            <label class="form-label" for="new_password">New Password (min. 8 characters)</label>
            <input type="password" name="new_password" id="new_password" class="glass-input" placeholder="••••••••••••"
              minlength="8" required autocomplete="new-password">
          </div>

          <div class="form-group" style="margin-bottom:1.5rem;">
            <label class="form-label" for="confirm_password">Confirm New Password</label>
            <input type="password" name="confirm_password" id="confirm_password" class="glass-input"
              placeholder="••••••••••••" minlength="8" required autocomplete="new-password">
          </div>

          <button type="submit" class="glass-btn glass-btn-primary" style="width:100%;padding:0.75rem;font-size:0.95rem;">
            Update Password
          </button>
        </form>
      <?php else: ?>
        <a href="<?= BASE_URL ?>/forgot_password.php" class="glass-btn glass-btn-primary"
          style="display:block;text-align:center;width:100%;padding:0.75rem;font-size:0.95rem;text-decoration:none;">
          Request New Reset Link
        </a>
      <?php endif; ?>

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
