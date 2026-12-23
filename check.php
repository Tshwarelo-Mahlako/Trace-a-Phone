<?php
require dirname(__DIR__) . '/app/bootstrap.php';

$imei = '';
$error = '';
$sightingSuccess = '';
$result = null;

function lookup_open_report_by_imei(PDO $pdo, string $imei): ?array
{
    $hash = imei_lookup_hash($imei);
    $stmt = $pdo->prepare(
        "SELECT r.id AS report_id, r.case_reference, r.incident_type, r.status, r.province, r.created_at,
                d.imei_last4, d.manufacturer, d.model
         FROM devices d
         JOIN reports r ON r.device_id = d.id
         WHERE d.imei_hmac = ?
           AND r.status IN ('submitted', 'under_review', 'verified', 'disputed')
         ORDER BY r.created_at DESC
         LIMIT 1"
    );
    $stmt->execute([$hash]);
    $row = $stmt->fetch();
    return $row ?: null;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string) ($_POST['action'] ?? 'lookup');
    $imei = normalize_imei((string) ($_POST['imei'] ?? ''));

    if (!valid_imei($imei)) {
        $error = 'Enter a valid 15-digit IMEI with a valid Luhn check digit.';
    } elseif ($action === 'report_sighting') {
        $match = lookup_open_report_by_imei($pdo, $imei);
        if (!$match) {
            $error = 'No open PhoneTrace report was found for that IMEI.';
        } elseif (is_sighting_throttled($pdo, (int) $match['report_id'])) {
            $error = 'Too many sighting submissions for this case recently. Please try again later.';
            $result = ['checked' => true, 'last4' => substr($imei, -4), 'match' => $match];
        } else {
            $coordCheck = validate_coordinates(
                $_POST['latitude'] ?? '',
                $_POST['longitude'] ?? '',
                $_POST['accuracy_meters'] ?? ''
            );
            if (!$coordCheck['provided'] || !$coordCheck['ok']) {
                $error = $coordCheck['ok']
                    ? 'Please capture your GPS position or click the map to pin where the device was spotted.'
                    : $coordCheck['error'];
                $result = ['checked' => true, 'last4' => substr($imei, -4), 'match' => $match];
            } else {
                $actor = current_user();
                record_device_location(
                    $pdo,
                    (int) $match['report_id'],
                    'finder_sighting',
                    $coordCheck['latitude'],
                    $coordCheck['longitude'],
                    $coordCheck['accuracy_meters'],
                    (string) ($_POST['location_label'] ?? ''),
                    (string) ($_POST['location_notes'] ?? ''),
                    (string) ($_POST['contact_info'] ?? ''),
                    $actor ? (int) $actor['id'] : null
                );
                audit($pdo, $actor ? (int) $actor['id'] : null, (int) $match['report_id'], 'finder_sighting', 'success', [
                    'ip_hash' => client_ip_hash(),
                ]);
                $sightingSuccess = 'Thank you! Your sighting location has been added to case ' . $match['case_reference'] . ' for the owner and investigators.';
                $result = ['checked' => true, 'last4' => substr($imei, -4), 'match' => $match];
            }
        }
    } else {
        $match = lookup_open_report_by_imei($pdo, $imei);
        $actor = current_user();
        audit($pdo, $actor ? (int) $actor['id'] : null, $match ? (int) $match['report_id'] : null, 'imei_lookup', $match ? 'matched' : 'clear', [
            'imei_last4' => substr($imei, -4),
            'ip_hash' => client_ip_hash(),
        ]);
        $result = [
            'checked' => true,
            'last4' => substr($imei, -4),
            'match' => $match,
        ];
    }
}

page_header('Check IMEI status', true);
?>
<div class="container formpage">
    <div class="eyebrow">DEVICE CHECK</div>
    <h1>Check a PhoneTrace IMEI record.</h1>
    <p class="muted">Verify whether a 15-digit IMEI currently has an open lost, stolen, or disputed report on PhoneTrace—or report where you found it.</p>

    <div class="formcard">
        <?php if ($error): ?>
            <div class="error"><?= e($error) ?></div>
        <?php endif; ?>
        <?php if ($sightingSuccess): ?>
            <div class="flash" style="margin-top:0;margin-bottom:14px"><?= e($sightingSuccess) ?></div>
        <?php endif; ?>

        <form method="post" class="stack">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="lookup">
            <label>15-digit IMEI
                <input name="imei" inputmode="numeric" pattern="[0-9]{15}" minlength="15" maxlength="15" required placeholder="Enter 15-digit IMEI" value="<?= e($imei) ?>">
                <small>Validates format and Luhn check digit, then checks keyed HMAC records.</small>
            </label>
            <button class="btn full">Check IMEI status →</button>
        </form>

        <?php if ($result !== null): ?>
            <div class="lookup-result spaced-top <?= $result['match'] ? 'is-flagged' : 'is-clear' ?>">
                <?php if ($result['match']): ?>
                    <?php $m = $result['match']; ?>
                    <span class="<?= e(status_badge_class($m['status'])) ?>"><?= e(status_label($m['status'])) ?></span>
                    <h3>Active <?= e($m['incident_type']) ?> report found</h3>
                    <p>
                        Device ending <strong>••••<?= e($m['imei_last4']) ?></strong>
                        <?php if (!empty($m['manufacturer']) || !empty($m['model'])): ?>
                            (<?= e(trim(($m['manufacturer'] ?? '') . ' ' . ($m['model'] ?? ''))) ?>)
                        <?php endif; ?>
                        has an open PhoneTrace report (<strong><?= e($m['case_reference']) ?></strong>, reported <?= e(format_date($m['created_at'])) ?><?= !empty($m['province']) ? ', ' . e($m['province']) : '' ?>).
                    </p>

                    <form method="post" class="stack spaced-top" data-location-picker>
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="report_sighting">
                        <input type="hidden" name="imei" value="<?= e($imei) ?>">
                        <input type="hidden" name="accuracy_meters" value="">
                        <h3>Found or spotted this phone? Share its location</h3>
                        <p class="muted">Help the owner or SAPS locate this device. Owner details stay private.</p>
                        <div class="actions-inline">
                            <button type="button" class="btn small" data-use-gps>Use my current GPS location</button>
                            <button type="button" class="btn small ghost" data-clear-gps>Clear pin</button>
                            <span class="gps-status" data-gps-status>Click the map or use GPS to mark the device position.</span>
                        </div>
                        <div class="map-box" data-picker-map></div>
                        <div class="twocol">
                            <label>Latitude
                                <input name="latitude" required inputmode="decimal" placeholder="-26.2041" value="<?= e($_POST['latitude'] ?? '') ?>">
                            </label>
                            <label>Longitude
                                <input name="longitude" required inputmode="decimal" placeholder="28.0473" value="<?= e($_POST['longitude'] ?? '') ?>">
                            </label>
                        </div>
                        <div class="twocol">
                            <label>Landmark / shop / street
                                <input name="location_label" maxlength="160" placeholder="e.g. Bree Street Taxi Rank" value="<?= e($_POST['location_label'] ?? '') ?>">
                            </label>
                            <label>Your contact (optional, visible only to owner &amp; staff)
                                <input name="contact_info" maxlength="150" placeholder="Phone or email" value="<?= e($_POST['contact_info'] ?? '') ?>">
                            </label>
                        </div>
                        <label>Sighting notes (optional)
                            <input name="location_notes" maxlength="500" placeholder="e.g. Handed in at security desk" value="<?= e($_POST['location_notes'] ?? '') ?>">
                        </label>
                        <button class="btn full">Submit sighting location →</button>
                    </form>
                <?php else: ?>
                    <span class="pill pill-resolved">No active PhoneTrace report</span>
                    <h3>No open lost or stolen report in PhoneTrace</h3>
                    <p>No active case matches IMEI ending <strong>••••<?= e($result['last4']) ?></strong> in PhoneTrace's internal registry.</p>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <div class="notice spaced-top">
            <b>i</b>
            <div>
                <strong>Not an official network blacklist check.</strong>
                <p>This checks PhoneTrace case records only. Official operator blacklisting and CEIR checks remain unavailable until network integrations are formally authorised.</p>
            </div>
        </div>
    </div>
</div>
<?php page_footer(); ?>
