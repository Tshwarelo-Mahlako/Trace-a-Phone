<?php
require dirname(__DIR__) . '/app/bootstrap.php';

$user = require_login();
$newTokenInfo = $_SESSION['new_device_token'] ?? null;
unset($_SESSION['new_device_token']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'enroll_device') {
        $label = (string) ($_POST['device_label'] ?? '');
        $imei = normalize_imei((string) ($_POST['imei'] ?? ''));
        $make = trim((string) ($_POST['manufacturer'] ?? ''));
        $model = trim((string) ($_POST['model'] ?? ''));
        $consent = isset($_POST['location_consent']);

        try {
            $res = enroll_user_device($pdo, (int) $user['id'], $label, $imei !== '' ? $imei : null, $make, $model, $consent);
            $_SESSION['new_device_token'] = [
                'id' => $res['enrolled_device_id'],
                'token' => $res['plain_token'],
                'label' => trim($label),
            ];
            flash('success', 'Device enrolled. Save the tracking token shown below if you connect a background GPS app.');
        } catch (Throwable $e) {
            flash('error', $e->getMessage());
        }
        redirect('devices.php');
    }

    if ($action === 'toggle_consent') {
        $edId = (int) ($_POST['enrolled_device_id'] ?? 0);
        $grant = ($_POST['grant'] ?? '0') === '1';
        $upd = $pdo->prepare(
            'UPDATE enrolled_devices
             SET location_consent = ?,
                 consent_granted_at = CASE WHEN ? = 1 THEN COALESCE(consent_granted_at, NOW()) ELSE NULL END
             WHERE id = ? AND user_id = ? AND active = 1'
        );
        $upd->execute([$grant ? 1 : 0, $grant ? 1 : 0, $edId, $user['id']]);
        audit($pdo, (int) $user['id'], null, 'device_consent_updated', 'success', [
            'enrolled_device_id' => $edId,
            'location_consent' => $grant,
        ]);
        flash('success', $grant ? 'Location permission enabled for this device.' : 'Location permission paused for this device.');
        redirect('devices.php');
    }

    if ($action === 'ping_browser_gps') {
        $isAjax = ($_POST['ajax'] ?? '') === '1';
        $edId = (int) ($_POST['enrolled_device_id'] ?? 0);

        $chk = $pdo->prepare('SELECT id FROM enrolled_devices WHERE id = ? AND user_id = ? AND active = 1');
        $chk->execute([$edId, $user['id']]);
        if (!$chk->fetchColumn()) {
            if ($isAjax) {
                header('Content-Type: application/json');
                http_response_code(404);
                echo json_encode(['ok' => false, 'error' => 'Enrolled device not found.']);
                exit;
            }
            flash('error', 'Enrolled device not found.');
            redirect('devices.php');
        }

        $coordCheck = validate_coordinates(
            $_POST['latitude'] ?? '',
            $_POST['longitude'] ?? '',
            $_POST['accuracy_meters'] ?? ''
        );
        if (!$coordCheck['provided'] || !$coordCheck['ok']) {
            $msg = $coordCheck['ok'] ? 'GPS coordinates are required.' : $coordCheck['error'];
            if ($isAjax) {
                header('Content-Type: application/json');
                http_response_code(422);
                echo json_encode(['ok' => false, 'error' => $msg]);
                exit;
            }
            flash('error', $msg);
            redirect('devices.php');
        }

        try {
            $res = record_enrolled_device_ping(
                $pdo,
                $edId,
                $coordCheck['latitude'],
                $coordCheck['longitude'],
                $coordCheck['accuracy_meters'],
                null,
                null,
                'Browser location permission check-in',
                (int) $user['id']
            );
            if ($isAjax) {
                header('Content-Type: application/json');
                echo json_encode(['ok' => true, 'location_id' => $res['location_id'], 'report_id' => $res['report_id']]);
                exit;
            }
            flash('success', 'Current browser GPS location recorded for your device.');
        } catch (Throwable $e) {
            if ($isAjax) {
                header('Content-Type: application/json');
                http_response_code(400);
                echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
                exit;
            }
            flash('error', $e->getMessage());
        }
        redirect('devices.php');
    }

    if ($action === 'revoke_device') {
        $edId = (int) ($_POST['enrolled_device_id'] ?? 0);
        $upd = $pdo->prepare('UPDATE enrolled_devices SET active = 0, location_consent = 0 WHERE id = ? AND user_id = ?');
        $upd->execute([$edId, $user['id']]);
        audit($pdo, (int) $user['id'], null, 'device_revoked', 'success', ['enrolled_device_id' => $edId]);
        flash('success', 'Device removed and tracking token revoked.');
        redirect('devices.php');
    }
}

$devices = get_user_enrolled_devices($pdo, (int) $user['id']);
$mapMarkers = [];
foreach ($devices as $dev) {
    if ($dev['last_latitude'] !== null && $dev['last_longitude'] !== null) {
        $mapMarkers[] = [
            'latitude' => (float) $dev['last_latitude'],
            'longitude' => (float) $dev['last_longitude'],
            'accuracy_meters' => $dev['last_accuracy_meters'] !== null ? (int) $dev['last_accuracy_meters'] : null,
            'source_type' => 'enrolled_ping',
            'source_label' => $dev['device_label'],
            'location_label' => $dev['imei_last4'] ? 'IMEI ••••' . $dev['imei_last4'] : 'Enrolled device',
            'notes' => $dev['last_battery_percent'] !== null ? ('Battery ' . (int) $dev['last_battery_percent'] . '%') : null,
            'recorded_at' => $dev['last_seen_at'],
            'recorded_at_formatted' => format_date($dev['last_seen_at'], 'd M Y H:i'),
        ];
    }
}

page_header('My devices & location permission', true);
?>
<div class="container dashboard">
    <div class="dashhead">
        <div>
            <div class="eyebrow">DEVICE LOCATION PERMISSIONS</div>
            <h1>My enrolled devices</h1>
            <p class="muted">Enroll your devices, grant location permission when signed in, or connect a background GPS app with a device token.</p>
        </div>
        <div class="actions-inline">
            <a class="btn ghost" href="<?= e(url('checkin.php')) ?>">Live GPS Check-in</a>
            <a class="btn ghost" href="<?= e(url('dashboard.php')) ?>">Dashboard</a>
        </div>
    </div>

    <?php if ($newTokenInfo): ?>
        <div class="panel pad" style="border-color:#b7d0ff;background:#f4f8ff;margin-bottom:20px">
            <strong>New tracking token for <?= e($newTokenInfo['label']) ?> (copy now — shown once)</strong>
            <p class="muted" style="margin:6px 0 10px">Use this Bearer token in a mobile Shortcut, Tasker, or companion app posting JSON to <code><?= e(url('api/location.php')) ?></code>:</p>
            <code style="display:block;padding:10px 12px;word-break:break-all"><?= e($newTokenInfo['token']) ?></code>
        </div>
    <?php endif; ?>

    <div class="case-grid">
        <div class="case-main">
            <section class="panel pad">
                <div class="panelhead flush">
                    <h2>Live device positions (<?= count($mapMarkers) ?>)</h2>
                    <span class="muted">Latest position per consented device</span>
                </div>
                <div class="map-box tall" data-location-map data-locations="<?= e(json_encode($mapMarkers, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) ?>"></div>
            </section>

            <section class="panel spaced-top">
                <div class="panelhead">
                    <h2>Enrolled devices (<?= count($devices) ?>)</h2>
                    <span class="muted">Permission required per device</span>
                </div>
                <?php if (!$devices): ?>
                    <div class="empty">
                        <h3>No enrolled devices yet</h3>
                        <p>Enroll this phone or laptop on the right and grant location permission to start recording its coordinates when signed in.</p>
                    </div>
                <?php else: ?>
                    <div class="tablewrap">
                        <table>
                            <tr>
                                <th>Device</th>
                                <th>Permission</th>
                                <th>Last coordinates</th>
                                <th>Last seen</th>
                                <th>Actions</th>
                            </tr>
                            <?php foreach ($devices as $dev): ?>
                                <tr>
                                    <td>
                                        <strong><?= e($dev['device_label']) ?></strong>
                                        <small>
                                            <?= e(trim(($dev['manufacturer'] ?? '') . ' ' . ($dev['model'] ?? '')) ?: 'Device') ?>
                                            <?php if (!empty($dev['imei_last4'])): ?> · ••••<?= e($dev['imei_last4']) ?><?php endif; ?>
                                            · Token <code><?= e($dev['token_prefix']) ?>…</code>
                                        </small>
                                    </td>
                                    <td>
                                        <?php if ($dev['location_consent']): ?>
                                            <span class="pill pill-verified">Permission granted</span>
                                        <?php else: ?>
                                            <span class="pill pill-rejected">Paused</span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <?php if ($dev['last_latitude'] !== null): ?>
                                            <code><?= e(number_format((float) $dev['last_latitude'], 5)) ?>, <?= e(number_format((float) $dev['last_longitude'], 5)) ?></code>
                                            <?php if ($dev['last_accuracy_meters'] !== null): ?>
                                                <small>±<?= (int) $dev['last_accuracy_meters'] ?> m</small>
                                            <?php endif; ?>
                                        <?php else: ?>
                                            <span class="muted">No ping yet</span>
                                        <?php endif; ?>
                                    </td>
                                    <td><?= e(format_date($dev['last_seen_at'], 'd M Y H:i')) ?></td>
                                    <td>
                                        <div class="actions-inline">
                                            <?php if ($dev['location_consent']): ?>
                                                <button type="button"
                                                        class="btn tiny"
                                                        data-device-ping-btn
                                                        data-device-id="<?= (int) $dev['id'] ?>"
                                                        data-csrf="<?= e(csrf_token()) ?>">
                                                    Locate now
                                                </button>
                                            <?php endif; ?>
                                            <form method="post" class="inline">
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="action" value="toggle_consent">
                                                <input type="hidden" name="enrolled_device_id" value="<?= (int) $dev['id'] ?>">
                                                <input type="hidden" name="grant" value="<?= $dev['location_consent'] ? '0' : '1' ?>">
                                                <button class="btn tiny ghost"><?= $dev['location_consent'] ? 'Pause' : 'Grant' ?></button>
                                            </form>
                                            <form method="post" class="inline">
                                                <?= csrf_field() ?>
                                                <input type="hidden" name="action" value="revoke_device">
                                                <input type="hidden" name="enrolled_device_id" value="<?= (int) $dev['id'] ?>">
                                                <button class="btn tiny ghost">Remove</button>
                                            </form>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </table>
                    </div>
                <?php endif; ?>
            </section>
        </div>

        <aside class="case-side">
            <section class="panel pad">
                <div class="panelhead flush">
                    <h2>Enroll this device</h2>
                </div>
                <form method="post" class="stack">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="enroll_device">
                    <label>Device name
                        <input name="device_label" required maxlength="120" placeholder="e.g. My Galaxy A54">
                    </label>
                    <label>IMEI (optional, links automatically to reports)
                        <input name="imei" inputmode="numeric" pattern="[0-9]{15}" minlength="15" maxlength="15" placeholder="15-digit IMEI">
                    </label>
                    <div class="twocol">
                        <label>Manufacturer
                            <input name="manufacturer" maxlength="100" placeholder="Samsung">
                        </label>
                        <label>Model
                            <input name="model" maxlength="150" placeholder="Galaxy A54">
                        </label>
                    </div>
                    <label class="checkline">
                        <input type="checkbox" name="location_consent" value="1" checked>
                        <span>Grant location permission for this device when signed in or via its token</span>
                    </label>
                    <button class="btn small full">Enroll device →</button>
                </form>
            </section>

            <section class="panel pad spaced-top">
                <div class="panelhead flush">
                    <h2>Background API usage</h2>
                </div>
                <p class="muted">Any companion app or automation on your phone can send coordinates over HTTPS using its Bearer token:</p>
                <pre class="codeblock">POST <?= e(url('api/location.php')) ?>

Authorization: Bearer &lt;token&gt;
Content-Type: application/json

{"latitude":-26.2041,"longitude":28.0473,"accuracy_meters":15}</pre>
            </section>
        </aside>
    </div>
</div>
<?php page_footer(); ?>
