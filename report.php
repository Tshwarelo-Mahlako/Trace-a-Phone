<?php
require dirname(__DIR__) . '/app/bootstrap.php';

$user = require_login();
$errors = [];
$provinces = [
    'Eastern Cape',
    'Free State',
    'Gauteng',
    'KwaZulu-Natal',
    'Limpopo',
    'Mpumalanga',
    'North West',
    'Northern Cape',
    'Western Cape',
];

$form = [
    'imei' => '',
    'manufacturer' => '',
    'model' => '',
    'incident_type' => 'lost',
    'incident_date' => '',
    'province' => '',
    'city' => '',
    'police_case_reference' => '',
    'description' => '',
    'evidence_type' => 'purchase_invoice',
    'latitude' => '',
    'longitude' => '',
    'accuracy_meters' => '',
    'location_label' => '',
    'location_notes' => '',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    $imei = normalize_imei((string) ($_POST['imei'] ?? ''));
    $form['imei'] = $imei;
    $form['manufacturer'] = trim((string) ($_POST['manufacturer'] ?? ''));
    $form['model'] = trim((string) ($_POST['model'] ?? ''));
    $form['incident_type'] = (string) ($_POST['incident_type'] ?? 'lost');
    $form['incident_date'] = trim((string) ($_POST['incident_date'] ?? ''));
    $form['province'] = trim((string) ($_POST['province'] ?? ''));
    $form['city'] = trim((string) ($_POST['city'] ?? ''));
    $form['police_case_reference'] = trim((string) ($_POST['police_case_reference'] ?? ''));
    $form['description'] = trim((string) ($_POST['description'] ?? ''));
    $form['evidence_type'] = (string) ($_POST['evidence_type'] ?? 'other');
    $form['latitude'] = trim((string) ($_POST['latitude'] ?? ''));
    $form['longitude'] = trim((string) ($_POST['longitude'] ?? ''));
    $form['accuracy_meters'] = trim((string) ($_POST['accuracy_meters'] ?? ''));
    $form['location_label'] = trim((string) ($_POST['location_label'] ?? ''));
    $form['location_notes'] = trim((string) ($_POST['location_notes'] ?? ''));

    if (!valid_imei($imei)) {
        $errors[] = 'Enter a valid 15-digit IMEI with a correct check digit.';
    }
    if (!in_array($form['incident_type'], ['lost', 'stolen'], true)) {
        $errors[] = 'Choose lost or stolen.';
    }
    if (!in_array($form['province'], $provinces, true)) {
        $errors[] = 'Select a South African province.';
    }
    if ($form['incident_date'] !== '') {
        $parsedDate = DateTimeImmutable::createFromFormat('Y-m-d', $form['incident_date']);
        if (!$parsedDate || $parsedDate->format('Y-m-d') !== $form['incident_date'] || $form['incident_date'] > date('Y-m-d')) {
            $errors[] = 'Enter a valid incident date that is not in the future.';
        }
    }

    $coordCheck = validate_coordinates($form['latitude'], $form['longitude'], $form['accuracy_meters']);
    if (!$coordCheck['ok']) {
        $errors[] = $coordCheck['error'];
    }

    $hasUpload = isset($_FILES['evidence_file']) && (int) ($_FILES['evidence_file']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE;
    if ($hasUpload && !in_array($form['evidence_type'], EVIDENCE_ALLOWED_TYPES, true)) {
        $errors[] = 'Select a valid evidence type.';
    }

    if (!$errors) {
        $pdo->beginTransaction();
        try {
            $hash = imei_lookup_hash($imei);
            $stmt = $pdo->prepare('SELECT id, manufacturer, model FROM devices WHERE imei_hmac = ?');
            $stmt->execute([$hash]);
            $device = $stmt->fetch();

            if (!$device) {
                $cipher = encrypt_imei($imei);
                $insDev = $pdo->prepare(
                    'INSERT INTO devices (imei_hmac, imei_ciphertext, imei_last4, manufacturer, model) VALUES (?, ?, ?, ?, ?)'
                );
                $insDev->execute([
                    $hash,
                    $cipher,
                    substr($imei, -4),
                    $form['manufacturer'] !== '' ? $form['manufacturer'] : null,
                    $form['model'] !== '' ? $form['model'] : null,
                ]);
                $deviceId = (int) $pdo->lastInsertId();
            } else {
                $deviceId = (int) $device['id'];
                if (
                    ($device['manufacturer'] === null && $form['manufacturer'] !== '')
                    || ($device['model'] === null && $form['model'] !== '')
                ) {
                    $updDev = $pdo->prepare(
                        'UPDATE devices SET manufacturer = COALESCE(manufacturer, ?), model = COALESCE(model, ?) WHERE id = ?'
                    );
                    $updDev->execute([
                        $form['manufacturer'] !== '' ? $form['manufacturer'] : null,
                        $form['model'] !== '' ? $form['model'] : null,
                        $deviceId,
                    ]);
                }

                $dupStmt = $pdo->prepare(
                    "SELECT id, case_reference FROM reports
                     WHERE device_id = ? AND owner_user_id = ? AND status IN ('submitted', 'under_review', 'verified', 'disputed')
                     LIMIT 1"
                );
                $dupStmt->execute([$deviceId, $user['id']]);
                if ($existingOwn = $dupStmt->fetch()) {
                    $pdo->rollBack();
                    flash('error', 'You already have an open report (' . $existingOwn['case_reference'] . ') for this IMEI.');
                    redirect('case.php?id=' . (int) $existingOwn['id']);
                }
            }

            $conflictStmt = $pdo->prepare(
                "SELECT id FROM reports
                 WHERE device_id = ? AND owner_user_id <> ? AND status IN ('submitted', 'under_review', 'verified', 'disputed')
                 LIMIT 1"
            );
            $conflictStmt->execute([$deviceId, $user['id']]);
            $hasConflict = (bool) $conflictStmt->fetchColumn();

            $caseRef = case_reference();
            $initialStatus = $hasConflict ? 'disputed' : 'submitted';
            $incidentTypeToSave = $hasConflict ? 'disputed' : $form['incident_type'];

            $insRep = $pdo->prepare(
                'INSERT INTO reports
                    (case_reference, owner_user_id, device_id, incident_type, status, incident_date, province, city, description, police_case_reference)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $insRep->execute([
                $caseRef,
                $user['id'],
                $deviceId,
                $incidentTypeToSave,
                $initialStatus,
                $form['incident_date'] !== '' ? $form['incident_date'] . ' 00:00:00' : null,
                $form['province'],
                $form['city'] !== '' ? $form['city'] : null,
                $form['description'] !== '' ? $form['description'] : null,
                $form['police_case_reference'] !== '' ? $form['police_case_reference'] : null,
            ]);
            $reportId = (int) $pdo->lastInsertId();

            audit($pdo, (int) $user['id'], $reportId, 'report_created', 'success', [
                'case_reference' => $caseRef,
                'incident_type' => $incidentTypeToSave,
                'disputed_conflict' => $hasConflict,
            ]);

            if ($coordCheck['provided']) {
                record_device_location(
                    $pdo,
                    $reportId,
                    'last_known',
                    $coordCheck['latitude'],
                    $coordCheck['longitude'],
                    $coordCheck['accuracy_meters'],
                    $form['location_label'],
                    $form['location_notes'],
                    null,
                    (int) $user['id']
                );
            }

            if ($hasUpload) {
                $uploadResult = store_evidence_file($pdo, $reportId, $_FILES['evidence_file'], $form['evidence_type']);
                if (!$uploadResult['ok']) {
                    throw new RuntimeException($uploadResult['error']);
                }
                audit($pdo, (int) $user['id'], $reportId, 'evidence_uploaded', 'success', [
                    'evidence_id' => $uploadResult['evidence_id'],
                    'evidence_type' => $form['evidence_type'],
                ]);
            }

            $pdo->commit();
            $msg = 'Report submitted. Case reference: ' . $caseRef;
            if ($hasConflict) {
                $msg .= ' (Flagged as disputed because another open report exists for this IMEI.)';
            }
            flash('success', $msg);
            redirect('case.php?id=' . $reportId);
        } catch (RuntimeException $e) {
            $pdo->rollBack();
            $errors[] = $e->getMessage();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }
}

page_header('Report a phone', true);
?>
<div class="container formpage">
    <div class="eyebrow">NEW INVESTIGATION</div>
    <h1>Report a lost or stolen phone.</h1>
    <p class="muted">Provide accurate information. An investigator may request proof of ownership before a network submission.</p>

    <div class="formcard">
        <?php foreach ($errors as $error): ?>
            <div class="error"><?= e($error) ?></div>
        <?php endforeach; ?>

        <form method="post" enctype="multipart/form-data" class="stack">
            <?= csrf_field() ?>
            <h3>01 / Device details</h3>
            <label>IMEI number
                <input name="imei" inputmode="numeric" pattern="[0-9]{15}" minlength="15" maxlength="15" required placeholder="15-digit IMEI" value="<?= e($form['imei']) ?>">
                <small>Do not share your IMEI publicly.</small>
            </label>
            <div class="twocol">
                <label>Manufacturer
                    <input name="manufacturer" maxlength="100" placeholder="e.g. Samsung, Apple" value="<?= e($form['manufacturer']) ?>">
                </label>
                <label>Model
                    <input name="model" maxlength="150" placeholder="e.g. Galaxy A54, iPhone 14" value="<?= e($form['model']) ?>">
                </label>
            </div>

            <h3>02 / Incident details</h3>
            <div class="twocol">
                <label>Incident type
                    <select name="incident_type">
                        <option value="lost" <?= $form['incident_type'] === 'lost' ? 'selected' : '' ?>>Lost</option>
                        <option value="stolen" <?= $form['incident_type'] === 'stolen' ? 'selected' : '' ?>>Stolen</option>
                    </select>
                </label>
                <label>Date
                    <input type="date" name="incident_date" max="<?= date('Y-m-d') ?>" value="<?= e($form['incident_date']) ?>">
                </label>
            </div>
            <div class="twocol">
                <label>Province
                    <select name="province" required>
                        <option value="">Select province</option>
                        <?php foreach ($provinces as $province): ?>
                            <option value="<?= e($province) ?>" <?= $form['province'] === $province ? 'selected' : '' ?>><?= e($province) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label>City / town
                    <input name="city" maxlength="100" value="<?= e($form['city']) ?>">
                </label>
            </div>
            <label>Police case reference (if available)
                <input name="police_case_reference" maxlength="100" placeholder="e.g. SAPS CAS 123/04/2026" value="<?= e($form['police_case_reference']) ?>">
            </label>
            <label>What happened?
                <textarea name="description" rows="4" maxlength="3000"><?= e($form['description']) ?></textarea>
            </label>

            <h3>03 / Last-known position (optional)</h3>
            <div class="location-picker" data-location-picker>
                <div class="actions-inline">
                    <button type="button" class="btn small ghost" data-use-gps>Use my current GPS location</button>
                    <button type="button" class="btn small ghost" data-clear-gps>Clear pin</button>
                    <span class="gps-status" data-gps-status>Click on the map to pin where the phone was last seen.</span>
                </div>
                <div class="map-box" data-picker-map></div>
                <input type="hidden" name="accuracy_meters" value="<?= e($form['accuracy_meters']) ?>">
                <div class="twocol">
                    <label>Latitude
                        <input name="latitude" inputmode="decimal" placeholder="-26.2041" value="<?= e($form['latitude']) ?>">
                    </label>
                    <label>Longitude
                        <input name="longitude" inputmode="decimal" placeholder="28.0473" value="<?= e($form['longitude']) ?>">
                    </label>
                </div>
                <div class="twocol">
                    <label>Landmark / area
                        <input name="location_label" maxlength="160" placeholder="e.g. Sandton City Taxi Rank" value="<?= e($form['location_label']) ?>">
                    </label>
                    <label>Location note
                        <input name="location_notes" maxlength="500" placeholder="e.g. Last ping on Find My before battery died" value="<?= e($form['location_notes']) ?>">
                    </label>
                </div>
            </div>

            <h3>04 / Supporting ownership evidence (optional)</h3>
            <div class="twocol">
                <label>Document type
                    <select name="evidence_type">
                        <?php foreach (EVIDENCE_ALLOWED_TYPES as $evType): ?>
                            <option value="<?= e($evType) ?>" <?= $form['evidence_type'] === $evType ? 'selected' : '' ?>><?= e(evidence_type_label($evType)) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <label>File (PDF, JPG, PNG, WEBP · max 5 MB)
                    <input type="file" name="evidence_file" accept=".pdf,.jpg,.jpeg,.png,.webp">
                </label>
            </div>

            <div class="notice">
                <b>!</b>
                <div>
                    <strong>Important</strong>
                    <p>This report records your last-known coordinates and case evidence. It does not automatically blacklist the device or remotely track an IMEI via mobile operators.</p>
                </div>
            </div>
            <button class="btn full">Submit phone report →</button>
        </form>
    </div>
</div>
<?php page_footer(); ?>
