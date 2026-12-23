<?php
require dirname(__DIR__) . '/app/bootstrap.php';

$user = require_login();
$selectedReportId = (int) ($_GET['id'] ?? $_POST['report_id'] ?? 0);

$stmt = $pdo->prepare(
    "SELECT r.id, r.case_reference, r.status, d.manufacturer, d.model, d.imei_last4
     FROM reports r
     JOIN devices d ON d.id = r.device_id
     WHERE r.owner_user_id = ?
       AND r.status IN ('submitted', 'under_review', 'verified', 'disputed')
     ORDER BY r.created_at DESC"
);
$stmt->execute([$user['id']]);
$openCases = $stmt->fetchAll();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $isAjax = ($_POST['ajax'] ?? '') === '1';
    $reportId = (int) ($_POST['report_id'] ?? 0);

    $chk = $pdo->prepare('SELECT id, owner_user_id FROM reports WHERE id = ?');
    $chk->execute([$reportId]);
    $targetReport = $chk->fetch();

    if (!$targetReport || (int) $targetReport['owner_user_id'] !== (int) $user['id']) {
        if ($isAjax) {
            header('Content-Type: application/json');
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => 'Case not found or not owned by your account.']);
            exit;
        }
        flash('error', 'Case not found or not owned by your account.');
        redirect('checkin.php');
    }

    $coordCheck = validate_coordinates(
        $_POST['latitude'] ?? '',
        $_POST['longitude'] ?? '',
        $_POST['accuracy_meters'] ?? ''
    );
    if (!$coordCheck['provided'] || !$coordCheck['ok']) {
        $msg = $coordCheck['ok'] ? 'Capture GPS coordinates or enter latitude and longitude.' : $coordCheck['error'];
        if ($isAjax) {
            header('Content-Type: application/json');
            http_response_code(422);
            echo json_encode(['ok' => false, 'error' => $msg]);
            exit;
        }
        flash('error', $msg);
        redirect('checkin.php?id=' . $reportId);
    }

    $locId = record_device_location(
        $pdo,
        $reportId,
        'owner_checkin',
        $coordCheck['latitude'],
        $coordCheck['longitude'],
        $coordCheck['accuracy_meters'],
        (string) ($_POST['location_label'] ?? 'Browser GPS check-in'),
        (string) ($_POST['notes'] ?? ''),
        null,
        (int) $user['id']
    );

    if ($isAjax) {
        header('Content-Type: application/json');
        echo json_encode(['ok' => true, 'location_id' => $locId]);
        exit;
    }

    flash('success', 'Device GPS position recorded onto your case map.');
    redirect('case.php?id=' . $reportId);
}

page_header('Device GPS check-in', true);
?>
<div class="container formpage">
    <div class="eyebrow">DEVICE CHECK-IN</div>
    <h1>Record this device's GPS position.</h1>
    <p class="muted">When signed into PhoneTrace on the device you want to locate, you can record its browser GPS coordinates onto an open case—once or continuously while this tab remains open.</p>

    <div class="formcard">
        <?php if (!$openCases): ?>
            <div class="empty">
                <h3>No open cases available</h3>
                <p>Submit a lost or stolen phone report first, then use GPS check-in to record positions on that case.</p>
                <a class="btn" href="<?= e(url('report.php')) ?>">Report a phone</a>
            </div>
        <?php else: ?>
            <form method="post" action="<?= e(url('checkin.php')) ?>" class="stack" data-checkin-form data-location-picker>
                <?= csrf_field() ?>
                <label>Select open case
                    <select name="report_id" required>
                        <?php foreach ($openCases as $c): ?>
                            <option value="<?= (int) $c['id'] ?>" <?= $selectedReportId === (int) $c['id'] ? 'selected' : '' ?>>
                                <?= e($c['case_reference']) ?> — <?= e(trim(($c['manufacturer'] ?? '') . ' ' . ($c['model'] ?? '')) ?: 'Device') ?> (••••<?= e($c['imei_last4']) ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </label>

                <div class="actions-inline">
                    <button type="button" class="btn small" data-checkin-once>Record current GPS position now</button>
                    <button type="button" class="btn small ghost" data-checkin-watch>Start live tab check-in</button>
                    <span class="gps-status" data-checkin-status>Ready. Browser location permission is required.</span>
                </div>

                <div class="twocol">
                    <label>Location label (optional)
                        <input name="location_label" maxlength="160" placeholder="e.g. Device browser beacon">
                    </label>
                    <label>Note (optional)
                        <textarea name="notes" rows="1" maxlength="500" placeholder="Battery or context note"></textarea>
                    </label>
                </div>

                <details>
                    <summary class="caselink" style="cursor:pointer">Or submit coordinates manually</summary>
                    <div class="stack compact" style="margin-top:12px">
                        <div class="map-box" data-picker-map></div>
                        <input type="hidden" name="accuracy_meters" value="">
                        <div class="twocol">
                            <label>Latitude
                                <input name="latitude" inputmode="decimal" placeholder="-26.2041">
                            </label>
                            <label>Longitude
                                <input name="longitude" inputmode="decimal" placeholder="28.0473">
                            </label>
                        </div>
                        <button class="btn small">Save manual coordinates to case</button>
                    </div>
                </details>
            </form>

            <div class="spaced-top">
                <strong>Session check-in log</strong>
                <ul class="timeline spaced-top" data-checkin-log></ul>
            </div>
        <?php endif; ?>

        <div class="notice spaced-top">
            <b>i</b>
            <div>
                <strong>How browser check-in works</strong>
                <p>Web browsers only share GPS coordinates while this page is open and location permission is granted on the device. For locked/powered-on phones you don't hold, also use Google Find Hub or Apple Find My.</p>
            </div>
        </div>
    </div>
</div>
<?php page_footer(); ?>
