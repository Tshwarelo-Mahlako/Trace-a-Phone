<?php
require dirname(__DIR__) . '/app/bootstrap.php';

if (current_user()) {
    redirect('dashboard.php');
}

$err = '';
$email = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $email = strtolower(trim((string) ($_POST['email'] ?? '')));
    $password = (string) ($_POST['password'] ?? '');

    if (is_login_throttled($pdo, $email)) {
        $err = 'Too many failed sign-in attempts. Please wait 15 minutes and try again.';
        audit($pdo, null, null, 'login', 'throttled', [
            'email_hash' => hash_hmac('sha256', $email, IMEI_HMAC_KEY),
            'ip_hash' => client_ip_hash(),
        ]);
    } else {
        $stmt = $pdo->prepare('SELECT * FROM users WHERE email = ?');
        $stmt->execute([$email]);
        $user = $stmt->fetch();

        if ($user && $user['account_status'] === 'active' && password_verify($password, $user['password_hash'])) {
            login_user($user);
            audit($pdo, (int) $user['id'], null, 'login', 'success', ['ip_hash' => client_ip_hash()]);
            redirect('dashboard.php');
        }

        $outcome = ($user && $user['account_status'] !== 'active') ? 'blocked' : 'failed';
        audit($pdo, $user ? (int) $user['id'] : null, null, 'login', $outcome, [
            'email_hash' => hash_hmac('sha256', $email, IMEI_HMAC_KEY),
            'ip_hash' => client_ip_hash(),
        ]);
        $err = 'Email or password was not recognised.';
    }
}

page_header('Sign in');
?>
<div class="auth">
    <div class="authbox">
        <div class="eyebrow">WELCOME BACK</div>
        <h1>Sign in</h1>
        <p class="muted">Access your PhoneTrace cases and updates.</p>

        <?php if ($err): ?>
            <div class="error"><?= e($err) ?></div>
        <?php endif; ?>

        <form method="post" class="stack">
            <?= csrf_field() ?>
            <label>Email
                <input type="email" name="email" required autocomplete="email" value="<?= e($email) ?>">
            </label>
            <label>Password
                <input type="password" name="password" required autocomplete="current-password">
            </label>
            <button class="btn full">Sign in →</button>
        </form>
        <p class="switch">New to PhoneTrace? <a href="<?= e(url('register.php')) ?>">Create an account</a></p>
    </div>
</div>
<?php page_footer(); ?>
