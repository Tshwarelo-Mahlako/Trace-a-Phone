<?php
require dirname(__DIR__) . '/app/bootstrap.php';

$user = require_login();

$stmt = $pdo->prepare(
    'SELECT r.*, d.imei_last4, d.manufacturer, d.model,
            (SELECT COUNT(*) FROM evidence ev WHERE ev.report_id = r.id) AS evidence_count,
            (SELECT COUNT(*) FROM device_locations dl
             WHERE dl.report_id = r.id
                OR dl.enrolled_device_id IN (
                    SELECT ed.id FROM enrolled_devices ed
                    WHERE ed.device_id = r.device_id AND ed.user_id = r.owner_user_id
                )) AS location_count
     FROM reports r
     JOIN devices d ON d.id = r.device_id
     WHERE r.owner_user_id = ?
     ORDER BY r.created_at DESC'
);
$stmt->execute([$user['id']]);
$rows = $stmt->fetchAll();

$enrolledDevices = get_user_enrolled_devices($pdo, (int) $user['id']);
$consentedDevices = array_values(array_filter($enrolledDevices, static fn(array $d): bool => (bool) $d['location_consent']));

$openCount = count(array_filter($rows, static fn(array $r): bool => !in_array($r['status'], ['resolved', 'rejected'], true)));
$resolvedCount = count(array_filter($rows, static fn(array $r): bool => $r['status'] === 'resolved'));

page_header('Your dashboard', true);
?>
<div class="container dashboard">
    <div class="dashhead">
        <div>
            <div class="eyebrow">YOUR SPACE</div>
            <h1>Hello, <?= e(explode(' ', $user['full_name'])[0]) ?>.</h1>
            <p class="muted">Here is your PhoneTrace report overview.</p>
        </div>
        <div class="actions-inline">
            <a class="btn ghost" href="<?= e(url('devices.php')) ?>">My Devices (<?= count($enrolledDevices) ?>)</a>
            <a class="btn ghost" href="<?= e(url('checkin.php')) ?>">GPS Check-in</a>
            <a class="btn ghost" href="<?= e(url('check.php')) ?>">Check an IMEI</a>
            <a class="btn" href="<?= e(url('report.php')) ?>">+ Report a phone</a>
        </div>
    </div>

    <div class="stats stats-4">
        <div><small>Total reports</small><strong><?= count($rows) ?></strong></div>
        <div><small>Open cases</small><strong><?= $openCount ?></strong></div>
        <div><small>Resolved / recovered</small><strong><?= $resolvedCount ?></strong></div>
        <div><small>Enrolled devices</small><strong><?= count($enrolledDevices) ?></strong></div>
    </div>

    <div class="panel pad consent-banner"
         style="margin-bottom:22px"
         data-signedin-location-banner
         data-csrf="<?= e(csrf_token()) ?>"
         data-post-url="<?= e(url('devices.php')) ?>"
         data-auto-ping="<?= $consentedDevices ? '1' : '0' ?>"
         data-default-device-id="<?= $consentedDevices ? (int) $consentedDevices[0]['id'] : '' ?>">
        <?php if ($consentedDevices): ?>
            <div class="actions-inline" style="justify-content:space-between">
                <div>
                    <strong>Signed-in device location permission</strong>
                    <p class="muted" style="margin:3px 0 0" data-banner-gps-status>
                        Location sharing is enabled for <?= count($consentedDevices) ?> device<?= count($consentedDevices) === 1 ? '' : 's' ?>. Update this device's current GPS coordinate on click or automatically when browser permission is already granted.
                    </p>
                </div>
                <div class="actions-inline">
                    <?php if (count($consentedDevices) > 1): ?>
                        <select name="enrolled_device_id" class="inline-select">
                            <?php foreach ($consentedDevices as $cd): ?>
                                <option value="<?= (int) $cd['id'] ?>"><?= e($cd['device_label']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    <?php endif; ?>
                    <button type="button" class="btn small" data-grant-browser-location>Share current GPS position</button>
                    <a class="btn small ghost" href="<?= e(url('devices.php')) ?>">Manage devices</a>
                </div>
            </div>
        <?php else: ?>
            <div class="actions-inline" style="justify-content:space-between">
                <div>
                    <strong>Allow signed-in device location tracking</strong>
                    <p class="muted" style="margin:3px 0 0">
                        Enroll this phone or device and grant location permission so PhoneTrace can record its coordinates while signed in or via a background token.
                    </p>
                </div>
                <a class="btn small" href="<?= e(url('devices.php')) ?>">Enroll device &amp; grant permission →</a>
            </div>
        <?php endif; ?>
    </div>

    <section class="panel">
        <div class="panelhead">
            <h2>Your reports</h2>
            <a href="<?= e(url('report.php')) ?>">New report →</a>
        </div>
        <?php if (!$rows): ?>
            <div class="empty">
                <h3>No reports yet</h3>
                <p>When you report a lost or stolen device, your case will appear here.</p>
                <a class="btn" href="<?= e(url('report.php')) ?>">Create your first report</a>
            </div>
        <?php else: ?>
            <div class="tablewrap">
                <table>
                    <tr>
                        <th>Case reference</th>
                        <th>Device</th>
                        <th>Incident</th>
                        <th>Locations</th>
                        <th>Evidence</th>
                        <th>Status</th>
                        <th>Date</th>
                        <th></th>
                    </tr>
                    <?php foreach ($rows as $r): ?>
                        <tr>
                            <td>
                                <a class="caselink" href="<?= e(url('case.php?id=' . (int) $r['id'])) ?>">
                                    <?= e($r['case_reference']) ?>
                                </a>
                            </td>
                            <td>
                                <?= e(trim(($r['manufacturer'] ?? '') . ' ' . ($r['model'] ?? '')) ?: 'Device') ?>
                                <small>IMEI ending <?= e($r['imei_last4']) ?></small>
                            </td>
                            <td><?= e(ucfirst($r['incident_type'])) ?></td>
                            <td><?= (int) $r['location_count'] ?> pin<?= (int) $r['location_count'] === 1 ? '' : 's' ?></td>
                            <td><?= (int) $r['evidence_count'] ?> file<?= (int) $r['evidence_count'] === 1 ? '' : 's' ?></td>
                            <td><span class="<?= e(status_badge_class($r['status'])) ?>"><?= e(status_label($r['status'])) ?></span></td>
                            <td><?= e(format_date($r['created_at'])) ?></td>
                            <td><a class="btn tiny ghost" href="<?= e(url('case.php?id=' . (int) $r['id'])) ?>">View case</a></td>
                        </tr>
                    <?php endforeach; ?>
                </table>
            </div>
        <?php endif; ?>
    </section>

    <div class="notice spaced-top">
        <b>i</b>
        <div>
            <strong>Network status is not automatic.</strong>
            <p>No direct live operator IMEI system is connected until a network formally authorises an integration.</p>
        </div>
    </div>
</div>
<?php page_footer(); ?>
