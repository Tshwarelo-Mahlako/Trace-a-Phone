<?php
require dirname(__DIR__) . '/app/bootstrap.php';

if (current_user()) {
    redirect('dashboard.php');
}

$errors = [];
$fullName = '';
$email = '';
$phone = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $fullName = trim((string) ($_POST['full_name'] ?? ''));
    $email = strtolower(trim((string) ($_POST['email'] ?? '')));
    $password = (string) ($_POST['password'] ?? '');
    $phone = trim((string) ($_POST['phone'] ?? ''));

    if (mb_strlen($fullName) < 2) {
        $errors[] = 'Enter your full name.';
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'Enter a valid email.';
    }
    if ($phone !== '' && !preg_match('/^[0-9+\-\s()]{7,30}$/', $phone)) {
        $errors[] = 'Enter a valid contact phone number (or leave it blank).';
    }
    if (strlen($password) < 10) {
        $errors[] = 'Password must be at least 10 characters.';
    }

    if (!$errors) {
        try {
            $stmt = $pdo->prepare(
                'INSERT INTO users (full_name, email, phone, password_hash) VALUES (?, ?, ?, ?)'
            );
            $stmt->execute([
                $fullName,
                $email,
                $phone !== '' ? $phone : null,
                password_hash($password, PASSWORD_DEFAULT),
            ]);
            $stmt = $pdo->prepare('SELECT * FROM users WHERE id = ?');
            $stmt->execute([(int) $pdo->lastInsertId()]);
            $user = $stmt->fetch();

            login_user($user);
            audit($pdo, (int) $user['id'], null, 'register', 'success', ['ip_hash' => client_ip_hash()]);
            flash('success', 'Your account has been created.');
            redirect('dashboard.php');
        } catch (PDOException $e) {
            if ($e->getCode() === '23000') {
                $errors[] = 'That email is already registered.';
            } else {
                throw $e;
            }
        }
    }
}

page_header('Create account');
?>
<div class="auth">
    <div class="authbox">
        <div class="eyebrow">JOIN PHONETRACE</div>
        <h1>Create your account</h1>
        <p class="muted">Start a secure lost or stolen phone report.</p>

        <?php foreach ($errors as $error): ?>
            <div class="error"><?= e($error) ?></div>
        <?php endforeach; ?>

        <form method="post" class="stack">
            <?= csrf_field() ?>
            <label>Full name
                <input name="full_name" required maxlength="120" autocomplete="name" value="<?= e($fullName) ?>">
            </label>
            <label>Email
                <input type="email" name="email" required maxlength="190" autocomplete="email" value="<?= e($email) ?>">
            </label>
            <label>Phone <small>(optional)</small>
                <input name="phone" maxlength="30" autocomplete="tel" value="<?= e($phone) ?>">
            </label>
            <label>Password
                <input type="password" name="password" minlength="10" required autocomplete="new-password">
                <small>At least 10 characters.</small>
            </label>
            <button class="btn full">Create account →</button>
        </form>
        <p class="switch">Already registered? <a href="<?= e(url('login.php')) ?>">Sign in</a></p>
    </div>
</div>
<?php page_footer(); ?>
