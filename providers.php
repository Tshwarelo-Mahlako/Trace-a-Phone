<?php
require dirname(__DIR__) . '/app/bootstrap.php';

$user = require_role(['admin', 'investigator']);
$isAdmin = $user['role'] === 'admin';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    if (!$isAdmin) {
        http_response_code(403);
        exit('Only administrators can modify provider connections or user accounts.');
    }

    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'save_provider') {
        $providerId = (int) ($_POST['provider_id'] ?? 0);
        $env = (string) ($_POST['environment'] ?? 'sandbox');
        $status = (string) ($_POST['connection_status'] ?? 'not_requested');
        $agreementRef = trim((string) ($_POST['agreement_reference'] ?? ''));
        $secretRef = trim((string) ($_POST['secret_reference'] ?? ''));
        $caps = is_array($_POST['capabilities'] ?? null) ? $_POST['capabilities'] : [];
        $healthCheck = isset($_POST['mark_health_check']);

        try {
            save_provider_connection(
                $pdo,
                $providerId,
                $env,
                $status,
                $agreementRef !== '' ? mb_substr($agreementRef, 0, 150) : null,
                $secretRef !== '' ? mb_substr($secretRef, 0, 255) : null,
                $caps,
                (int) $user['id'],
                $healthCheck
            );
            flash('success', 'Provider connection settings updated.');
        } catch (Throwable $e) {
            flash('error', $e->getMessage());
        }
        redirect('providers.php');
    }

    if ($action === 'update_user') {
        $targetUserId = (int) ($_POST['target_user_id'] ?? 0);
        $newRole = (string) ($_POST['role'] ?? 'user');
        $newStatus = (string) ($_POST['account_status'] ?? 'active');

        if ($targetUserId === (int) $user['id'] && ($newRole !== 'admin' || $newStatus !== 'active')) {
            flash('error', 'You cannot demote or suspend your own active admin account.');
        } elseif (
            $targetUserId > 0
            && in_array($newRole, ['user', 'investigator', 'admin'], true)
            && in_array($newStatus, ['active', 'suspended'], true)
        ) {
            $upd = $pdo->prepare('UPDATE users SET role = ?, account_status = ? WHERE id = ?');
            $upd->execute([$newRole, $newStatus, $targetUserId]);
            audit($pdo, (int) $user['id'], null, 'user_account_updated', 'success', [
                'target_user_id' => $targetUserId,
                'role' => $newRole,
                'account_status' => $newStatus,
            ]);
            flash('success', 'User role/status updated.');
        }
        redirect('providers.php');
    }
}

$providers = get_providers_with_connections($pdo);
$users = $pdo->query(
    'SELECT id, full_name, email, role, account_status, created_at FROM users ORDER BY created_at DESC LIMIT 100'
)->fetchAll();
$auditEvents = $pdo->query(
    'SELECT ae.*, u.full_name AS actor_name, r.case_reference
     FROM audit_events ae
     LEFT JOIN users u ON u.id = ae.actor_user_id
     LEFT JOIN reports r ON r.id = ae.report_id
     ORDER BY ae.created_at DESC, ae.id DESC
     LIMIT 40'
)->fetchAll();

page_header('Providers & system');
?>
<div class="container dashboard">
    <div class="dashhead">
        <div>
            <div class="eyebrow">SYSTEM OPERATIONS</div>
            <h1>Providers, users &amp; audit</h1>
            <p class="muted">Track South African network provider authorisation status, manage staff roles, and review audit activity.</p>
        </div>
        <div class="actions-inline">
            <a class="btn ghost" href="<?= e(url('admin.php')) ?>">← Investigation desk</a>
        </div>
    </div>

    <section class="panel pad">
        <div class="panelhead flush">
            <h2>Network provider connections</h2>
            <span class="muted"><?= $isAdmin ? 'Admin editable' : 'Read-only for investigators' ?></span>
        </div>
        <div class="provider-grid">
            <?php foreach ($providers as $prov): ?>
                <?php foreach (['sandbox', 'production'] as $env): ?>
                    <?php
                    $conn = $prov['connections'][$env];
                    $status = $conn['connection_status'] ?? 'not_requested';
                    $caps = [];
                    if (!empty($conn['approved_capabilities'])) {
                        $decoded = json_decode((string) $conn['approved_capabilities'], true);
                        if (is_array($decoded)) {
                            $caps = $decoded;
                        }
                    }
                    ?>
                    <div class="provider-card">
                        <div class="provider-head">
                            <div>
                                <strong><?= e($prov['display_name']) ?></strong>
                                <small class="muted"><?= e(ucfirst($env)) ?></small>
                            </div>
                            <span class="<?= e(status_badge_class($status)) ?>"><?= e(status_label($status)) ?></span>
                        </div>
                        <?php if ($isAdmin): ?>
                            <form method="post" class="stack compact">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="save_provider">
                                <input type="hidden" name="provider_id" value="<?= (int) $prov['id'] ?>">
                                <input type="hidden" name="environment" value="<?= e($env) ?>">
                                <label>Connection status
                                    <select name="connection_status">
                                        <?php foreach (PROVIDER_CONNECTION_STATUSES as $st): ?>
                                            <option value="<?= e($st) ?>" <?= $status === $st ? 'selected' : '' ?>><?= e(status_label($st)) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </label>
                                <label>Agreement reference
                                    <input name="agreement_reference" maxlength="150" value="<?= e($conn['agreement_reference'] ?? '') ?>" placeholder="Written authorisation / NDA ref">
                                </label>
                                <label>Secret reference (never raw secrets)
                                    <input name="secret_reference" maxlength="255" value="<?= e($conn['secret_reference'] ?? '') ?>" placeholder="e.g. env:VODACOM_API_KEY">
                                </label>
                                <div class="cap-checks">
                                    <?php foreach (PROVIDER_CHECK_TYPES as $cap): ?>
                                        <label class="checkline">
                                            <input type="checkbox" name="capabilities[]" value="<?= e($cap) ?>" <?= in_array($cap, $caps, true) ? 'checked' : '' ?>>
                                            <span><?= e(ucfirst($cap)) ?></span>
                                        </label>
                                    <?php endforeach; ?>
                                </div>
                                <label class="checkline">
                                    <input type="checkbox" name="mark_health_check" value="1">
                                    <span>Record health check timestamp now</span>
                                </label>
                                <small class="muted">Last health check: <?= e(format_date($conn['last_health_check'] ?? null, 'd M Y H:i')) ?></small>
                                <button class="btn tiny">Save <?= e($env) ?></button>
                            </form>
                        <?php else: ?>
                            <p class="muted">
                                Agreement: <?= e($conn['agreement_reference'] ?? 'None') ?><br>
                                Last health check: <?= e(format_date($conn['last_health_check'] ?? null, 'd M Y H:i')) ?>
                            </p>
                        <?php endif; ?>
                    </div>
                <?php endforeach; ?>
            <?php endforeach; ?>
        </div>
    </section>

    <section class="panel spaced-top">
        <div class="panelhead">
            <h2>Accounts (<?= count($users) ?>)</h2>
            <span class="muted"><?= $isAdmin ? 'Manage roles &amp; status' : 'Read-only' ?></span>
        </div>
        <div class="tablewrap">
            <table>
                <tr>
                    <th>Name</th>
                    <th>Email</th>
                    <th>Joined</th>
                    <th>Role / status</th>
                </tr>
                <?php foreach ($users as $account): ?>
                    <tr>
                        <td><?= e($account['full_name']) ?></td>
                        <td><?= e($account['email']) ?></td>
                        <td><?= e(format_date($account['created_at'])) ?></td>
                        <td>
                            <?php if ($isAdmin): ?>
                                <form method="post" class="statusform">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="update_user">
                                    <input type="hidden" name="target_user_id" value="<?= (int) $account['id'] ?>">
                                    <select name="role">
                                        <?php foreach (['user', 'investigator', 'admin'] as $roleOpt): ?>
                                            <option value="<?= e($roleOpt) ?>" <?= $account['role'] === $roleOpt ? 'selected' : '' ?>><?= e(ucfirst($roleOpt)) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                    <select name="account_status">
                                        <?php foreach (['active', 'suspended'] as $accSt): ?>
                                            <option value="<?= e($accSt) ?>" <?= $account['account_status'] === $accSt ? 'selected' : '' ?>><?= e(ucfirst($accSt)) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                    <button class="btn tiny">Save</button>
                                </form>
                            <?php else: ?>
                                <span class="pill"><?= e(ucfirst($account['role'])) ?></span>
                                <span class="<?= e(status_badge_class($account['account_status'])) ?>"><?= e(ucfirst($account['account_status'])) ?></span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </table>
        </div>
    </section>

    <section class="panel spaced-top">
        <div class="panelhead">
            <h2>Recent audit events</h2>
            <span class="muted">Latest 40</span>
        </div>
        <div class="tablewrap">
            <table>
                <tr>
                    <th>Timestamp</th>
                    <th>Event</th>
                    <th>Outcome</th>
                    <th>Actor</th>
                    <th>Case</th>
                </tr>
                <?php foreach ($auditEvents as $ae): ?>
                    <tr>
                        <td><?= e(format_date($ae['created_at'], 'd M Y H:i')) ?></td>
                        <td><?= e(status_label($ae['event_type'])) ?></td>
                        <td><span class="<?= e(status_badge_class($ae['outcome'])) ?>"><?= e(status_label($ae['outcome'])) ?></span></td>
                        <td><?= e($ae['actor_name'] ?: 'System / Guest') ?></td>
                        <td>
                            <?php if (!empty($ae['report_id']) && !empty($ae['case_reference'])): ?>
                                <a class="caselink" href="<?= e(url('case.php?id=' . (int) $ae['report_id'])) ?>"><?= e($ae['case_reference']) ?></a>
                            <?php else: ?>
                                —
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </table>
        </div>
    </section>
</div>
<?php page_footer(); ?>
