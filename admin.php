<?php
require dirname(__DIR__) . '/app/bootstrap.php';

$user = require_role(['admin', 'investigator']);

$allStatuses = ['submitted', 'under_review', 'verified', 'resolved', 'rejected', 'disputed'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $reportId = (int) ($_POST['report_id'] ?? 0);
    $status = (string) ($_POST['status'] ?? '');

    if ($reportId > 0 && in_array($status, $allStatuses, true)) {
        $check = $pdo->prepare('SELECT id FROM reports WHERE id = ?');
        $check->execute([$reportId]);
        if ($check->fetchColumn()) {
            $upd = $pdo->prepare(
                'UPDATE reports
                 SET status = ?, reviewed_by = ?, reviewed_at = NOW(),
                     assigned_investigator_id = COALESCE(assigned_investigator_id, ?)
                 WHERE id = ?'
            );
            $upd->execute([$status, $user['id'], $user['id'], $reportId]);
            audit($pdo, (int) $user['id'], $reportId, 'report_status_updated', 'success', ['status' => $status]);
            flash('success', 'Case status updated.');
        } else {
            flash('error', 'Case not found.');
        }
    }
    redirect('admin.php');
}

$filterStatus = (string) ($_GET['status'] ?? '');
$search = trim((string) ($_GET['q'] ?? ''));

$stats = $pdo->query(
    "SELECT COUNT(*) AS total,
            SUM(status = 'submitted') AS submitted,
            SUM(status = 'under_review') AS reviewing,
            SUM(status = 'verified') AS verified,
            SUM(status = 'disputed') AS disputed
     FROM reports"
)->fetch();

$where = [];
$params = [];
if (in_array($filterStatus, $allStatuses, true)) {
    $where[] = 'r.status = ?';
    $params[] = $filterStatus;
}
if ($search !== '') {
    $like = '%' . $search . '%';
    $where[] = '(r.case_reference LIKE ? OR u.full_name LIKE ? OR u.email LIKE ? OR d.imei_last4 LIKE ? OR r.police_case_reference LIKE ?)';
    array_push($params, $like, $like, $like, $like, $like);
}

$sql = 'SELECT r.*, u.full_name, u.email, d.imei_last4, d.manufacturer, d.model,
               (SELECT COUNT(*) FROM evidence ev WHERE ev.report_id = r.id) AS evidence_count,
               (SELECT COUNT(*) FROM device_locations dl
                WHERE dl.report_id = r.id
                   OR dl.enrolled_device_id IN (
                       SELECT ed.id FROM enrolled_devices ed
                       WHERE ed.device_id = r.device_id AND ed.user_id = r.owner_user_id
                   )) AS location_count
        FROM reports r
        JOIN users u ON u.id = r.owner_user_id
        JOIN devices d ON d.id = r.device_id';
if ($where) {
    $sql .= ' WHERE ' . implode(' AND ', $where);
}
$sql .= ' ORDER BY r.created_at DESC LIMIT 200';

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$rows = $stmt->fetchAll();

page_header('Investigation desk');
?>
<div class="container dashboard">
    <div class="dashhead">
        <div>
            <div class="eyebrow">OPERATIONS</div>
            <h1>Investigation desk</h1>
            <p class="muted">Review reports, verify ownership evidence, and maintain accurate case statuses.</p>
        </div>
        <div class="actions-inline">
            <a class="btn ghost" href="<?= e(url('providers.php')) ?>">Providers &amp; system</a>
            <span class="pill pill-verified"><?= e(ucfirst($user['role'])) ?> access</span>
        </div>
    </div>

    <div class="stats stats-5">
        <div><small>Total reports</small><strong><?= (int) ($stats['total'] ?? 0) ?></strong></div>
        <div><small>Submitted</small><strong><?= (int) ($stats['submitted'] ?? 0) ?></strong></div>
        <div><small>Under review</small><strong><?= (int) ($stats['reviewing'] ?? 0) ?></strong></div>
        <div><small>Verified</small><strong><?= (int) ($stats['verified'] ?? 0) ?></strong></div>
        <div><small>Disputed</small><strong><?= (int) ($stats['disputed'] ?? 0) ?></strong></div>
    </div>

    <form method="get" class="filterbar">
        <input type="search" name="q" placeholder="Search case ref, owner, email, SAPS ref, or last 4 IMEI..." value="<?= e($search) ?>">
        <select name="status">
            <option value="">All statuses</option>
            <?php foreach ($allStatuses as $st): ?>
                <option value="<?= e($st) ?>" <?= $filterStatus === $st ? 'selected' : '' ?>><?= e(status_label($st)) ?></option>
            <?php endforeach; ?>
        </select>
        <button class="btn small">Filter</button>
        <?php if ($filterStatus !== '' || $search !== ''): ?>
            <a class="btn small ghost" href="<?= e(url('admin.php')) ?>">Reset</a>
        <?php endif; ?>
    </form>

    <section class="panel">
        <div class="panelhead">
            <h2>Submitted cases (<?= count($rows) ?>)</h2>
            <span class="muted">IMEIs masked by default</span>
        </div>
        <?php if (!$rows): ?>
            <div class="empty">
                <h3>No matching cases</h3>
                <p>Adjust your search or status filter to see more reports.</p>
            </div>
        <?php else: ?>
            <div class="tablewrap">
                <table>
                    <tr>
                        <th>Case</th>
                        <th>Owner</th>
                        <th>Device</th>
                        <th>Incident</th>
                        <th>Locations</th>
                        <th>Evidence</th>
                        <th>Quick status</th>
                        <th></th>
                    </tr>
                    <?php foreach ($rows as $r): ?>
                        <tr>
                            <td>
                                <a class="caselink" href="<?= e(url('case.php?id=' . (int) $r['id'])) ?>">
                                    <?= e($r['case_reference']) ?>
                                </a>
                                <small><?= e(format_date($r['created_at'])) ?></small>
                            </td>
                            <td>
                                <?= e($r['full_name']) ?>
                                <small><?= e($r['email']) ?></small>
                            </td>
                            <td>
                                <?= e(trim(($r['manufacturer'] ?? '') . ' ' . ($r['model'] ?? '')) ?: 'Device') ?>
                                <small>••••<?= e($r['imei_last4']) ?></small>
                            </td>
                            <td>
                                <?= e(ucfirst($r['incident_type'])) ?>
                                <small><?= e($r['province'] ?? '—') ?></small>
                            </td>
                            <td><?= (int) $r['location_count'] ?> pin<?= (int) $r['location_count'] === 1 ? '' : 's' ?></td>
                            <td><?= (int) $r['evidence_count'] ?> file<?= (int) $r['evidence_count'] === 1 ? '' : 's' ?></td>
                            <td>
                                <form method="post" class="statusform">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="report_id" value="<?= (int) $r['id'] ?>">
                                    <select name="status">
                                        <?php foreach ($allStatuses as $st): ?>
                                            <option value="<?= e($st) ?>" <?= $r['status'] === $st ? 'selected' : '' ?>><?= e(status_label($st)) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                    <button class="btn tiny">Save</button>
                                </form>
                            </td>
                            <td>
                                <a class="btn tiny ghost" href="<?= e(url('case.php?id=' . (int) $r['id'])) ?>">Open</a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </table>
            </div>
        <?php endif; ?>
    </section>

    <div class="notice spaced-top">
        <b>i</b>
        <div>
            <strong>Network integrations require provider authorisation.</strong>
            <p>Manage Vodacom, MTN, Telkom and Cell C placeholder connections on the <a href="<?= e(url('providers.php')) ?>">Providers &amp; system</a> page.</p>
        </div>
    </div>
</div>
<?php page_footer(); ?>
