<?php
require dirname(__DIR__) . '/app/bootstrap.php';

$user = require_login();
$isStaff = in_array($user['role'], ['admin', 'investigator'], true);
$reportId = (int) ($_GET['id'] ?? $_POST['report_id'] ?? 0);

if ($reportId <= 0) {
    http_response_code(404);
    exit('Case not found.');
}

$stmt = $pdo->prepare(
    'SELECT r.*,
            u.full_name AS owner_name, u.email AS owner_email, u.phone AS owner_phone,
            d.imei_last4, d.imei_ciphertext, d.manufacturer, d.model,
            inv.full_name AS investigator_name,
            rev.full_name AS reviewer_name
     FROM reports r
     JOIN users u ON u.id = r.owner_user_id
     JOIN devices d ON d.id = r.device_id
     LEFT JOIN users inv ON inv.id = r.assigned_investigator_id
     LEFT JOIN users rev ON rev.id = r.reviewed_by
     WHERE r.id = ?'
);
$stmt->execute([$reportId]);
$report = $stmt->fetch();

if (!$report) {
    http_response_code(404);
    exit('Case not found.');
}

$isOwner = (int) $report['owner_user_id'] === (int) $user['id'];
if (!$isOwner && !$isStaff) {
    http_response_code(403);
    exit('Forbidden');
}

$revealedImei = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'add_location') {
        $coordCheck = validate_coordinates(
            $_POST['latitude'] ?? '',
            $_POST['longitude'] ?? '',
            $_POST['accuracy_meters'] ?? ''
        );
        if (!$coordCheck['provided'] || !$coordCheck['ok']) {
            flash('error', $coordCheck['ok'] ? 'Select a location on the map or enter latitude and longitude.' : $coordCheck['error']);
        } else {
            $sourceType = $isStaff ? 'investigator_note' : 'last_known';
            record_device_location(
                $pdo,
                $reportId,
                $sourceType,
                $coordCheck['latitude'],
                $coordCheck['longitude'],
                $coordCheck['accuracy_meters'],
                (string) ($_POST['location_label'] ?? ''),
                (string) ($_POST['location_notes'] ?? ''),
                null,
                (int) $user['id']
            );
            flash('success', 'Location pin added to case map.');
        }
        redirect('case.php?id=' . $reportId);
    }

    if ($action === 'upload_evidence') {
        $evType = (string) ($_POST['evidence_type'] ?? 'other');
        $res = store_evidence_file($pdo, $reportId, $_FILES['evidence_file'] ?? [], $evType);
        if ($res['ok']) {
            audit($pdo, (int) $user['id'], $reportId, 'evidence_uploaded', 'success', [
                'evidence_id' => $res['evidence_id'],
                'evidence_type' => $evType,
            ]);
            flash('success', 'Supporting evidence uploaded.');
        } else {
            flash('error', $res['error']);
        }
        redirect('case.php?id=' . $reportId);
    }

    if ($action === 'update_police_ref' && ($isOwner || $isStaff)) {
        $policeRef = trim((string) ($_POST['police_case_reference'] ?? ''));
        $upd = $pdo->prepare('UPDATE reports SET police_case_reference = ? WHERE id = ?');
        $upd->execute([$policeRef !== '' ? mb_substr($policeRef, 0, 100) : null, $reportId]);
        audit($pdo, (int) $user['id'], $reportId, 'police_reference_updated', 'success', [
            'has_reference' => $policeRef !== '',
        ]);
        flash('success', 'Police case reference updated.');
        redirect('case.php?id=' . $reportId);
    }

    if ($action === 'mark_recovered' && $isOwner) {
        if (in_array($report['status'], ['rejected', 'disputed'], true)) {
            flash('error', 'Disputed or rejected cases must be updated by an investigator.');
        } else {
            $upd = $pdo->prepare("UPDATE reports SET incident_type = 'recovered', status = 'resolved' WHERE id = ?");
            $upd->execute([$reportId]);
            audit($pdo, (int) $user['id'], $reportId, 'device_marked_recovered', 'success');
            flash('success', 'Case marked as recovered and resolved.');
        }
        redirect('case.php?id=' . $reportId);
    }

    if ($action === 'staff_update_case' && $isStaff) {
        $newStatus = (string) ($_POST['status'] ?? '');
        $newIncident = (string) ($_POST['incident_type'] ?? $report['incident_type']);
        $assigneeId = (int) ($_POST['assigned_investigator_id'] ?? 0);
        $validStatuses = ['submitted', 'under_review', 'verified', 'resolved', 'rejected', 'disputed'];
        $validIncidents = ['lost', 'stolen', 'recovered', 'disputed'];

        if (in_array($newStatus, $validStatuses, true) && in_array($newIncident, $validIncidents, true)) {
            $assigneeValue = null;
            if ($assigneeId > 0) {
                $chk = $pdo->prepare("SELECT id FROM users WHERE id = ? AND role IN ('admin', 'investigator') AND account_status = 'active'");
                $chk->execute([$assigneeId]);
                if ($chk->fetchColumn()) {
                    $assigneeValue = $assigneeId;
                }
            }
            $upd = $pdo->prepare(
                'UPDATE reports
                 SET status = ?, incident_type = ?, assigned_investigator_id = ?, reviewed_by = ?, reviewed_at = NOW()
                 WHERE id = ?'
            );
            $upd->execute([$newStatus, $newIncident, $assigneeValue, $user['id'], $reportId]);
            audit($pdo, (int) $user['id'], $reportId, 'report_status_updated', 'success', [
                'status' => $newStatus,
                'incident_type' => $newIncident,
                'assigned_investigator_id' => $assigneeValue,
            ]);
            flash('success', 'Case updated.');
        } else {
            flash('error', 'Invalid status or incident type.');
        }
        redirect('case.php?id=' . $reportId);
    }

    if ($action === 'review_evidence' && $isStaff) {
        $evId = (int) ($_POST['evidence_id'] ?? 0);
        $decision = (string) ($_POST['review_status'] ?? '');
        if ($evId > 0 && in_array($decision, ['accepted', 'rejected', 'pending'], true)) {
            $upd = $pdo->prepare(
                'UPDATE evidence SET review_status = ?, reviewed_by = ?, reviewed_at = NOW() WHERE id = ? AND report_id = ?'
            );
            $upd->execute([$decision, $user['id'], $evId, $reportId]);
            if ($upd->rowCount() > 0) {
                audit($pdo, (int) $user['id'], $reportId, 'evidence_reviewed', $decision, ['evidence_id' => $evId]);
                flash('success', 'Evidence review status saved.');
            }
        }
        redirect('case.php?id=' . $reportId);
    }

    if ($action === 'run_provider_check' && $isStaff) {
        $providerId = (int) ($_POST['provider_id'] ?? 0);
        $checkType = (string) ($_POST['check_type'] ?? 'status');
        $environment = (string) ($_POST['environment'] ?? 'sandbox');
        try {
            $res = run_provider_check($pdo, $reportId, $providerId, $checkType, $environment, (int) $user['id']);
            flash('success', $res['provider_name'] . ' check logged (' . status_label($res['result_status']) . ').');
        } catch (Throwable $e) {
            flash('error', $e->getMessage());
        }
        redirect('case.php?id=' . $reportId);
    }

    if ($action === 'reveal_imei' && $isStaff) {
        $revealedImei = decrypt_imei((string) $report['imei_ciphertext']);
        audit($pdo, (int) $user['id'], $reportId, 'imei_decrypted', $revealedImei ? 'success' : 'failed');
        if ($revealedImei === null) {
            flash('error', 'Unable to decrypt IMEI with the configured application key.');
        }
    }
}

$locations = get_report_locations($pdo, $reportId);
$mapPayload = array_map(static function (array $loc): array {
    return [
        'latitude' => (float) $loc['latitude'],
        'longitude' => (float) $loc['longitude'],
        'accuracy_meters' => $loc['accuracy_meters'] !== null ? (int) $loc['accuracy_meters'] : null,
        'source_type' => $loc['source_type'],
        'source_label' => location_source_label($loc['source_type']),
        'location_label' => $loc['location_label'],
        'notes' => $loc['notes'],
        'recorded_at' => $loc['recorded_at'],
        'recorded_at_formatted' => format_date($loc['recorded_at'], 'd M Y H:i'),
    ];
}, $locations);

$evStmt = $pdo->prepare(
    'SELECT ev.*, rev.full_name AS reviewer_name
     FROM evidence ev
     LEFT JOIN users rev ON rev.id = ev.reviewed_by
     WHERE ev.report_id = ?
     ORDER BY ev.created_at DESC'
);
$evStmt->execute([$reportId]);
$evidenceRows = $evStmt->fetchAll();

$checkStmt = $pdo->prepare(
    'SELECT sc.*, np.display_name AS provider_name, np.code AS provider_code
     FROM status_checks sc
     JOIN network_providers np ON np.id = sc.provider_id
     WHERE sc.report_id = ?
     ORDER BY sc.requested_at DESC, sc.id DESC'
);
$checkStmt->execute([$reportId]);
$statusChecks = $checkStmt->fetchAll();

$auditStmt = $pdo->prepare(
    'SELECT ae.*, u.full_name AS actor_name
     FROM audit_events ae
     LEFT JOIN users u ON u.id = ae.actor_user_id
     WHERE ae.report_id = ?
     ORDER BY ae.created_at DESC, ae.id DESC
     LIMIT 50'
);
$auditStmt->execute([$reportId]);
$auditRows = $auditStmt->fetchAll();

$staffList = [];
$providers = [];
if ($isStaff) {
    $staffList = $pdo->query(
        "SELECT id, full_name, role FROM users WHERE role IN ('admin', 'investigator') AND account_status = 'active' ORDER BY full_name"
    )->fetchAll();
    $providers = $pdo->query('SELECT id, code, display_name FROM network_providers WHERE active = 1 ORDER BY id')->fetchAll();
}

page_header('Case ' . $report['case_reference'], true);
?>
<div class="container dashboard">
    <div class="dashhead">
        <div>
            <div class="eyebrow">CASE FILE</div>
            <h1><?= e($report['case_reference']) ?></h1>
            <p class="muted">
                Submitted <?= e(format_date($report['created_at'], 'd M Y H:i')) ?>
                · <span class="<?= e(status_badge_class($report['status'])) ?>"><?= e(status_label($report['status'])) ?></span>
            </p>
        </div>
        <div class="actions-inline">
            <?php if ($isOwner): ?>
                <a class="btn ghost" href="<?= e(url('checkin.php?id=' . $reportId)) ?>">Device GPS Check-in</a>
            <?php endif; ?>
            <?php if ($isStaff): ?>
                <a class="btn ghost" href="<?= e(url('admin.php')) ?>">← Investigation desk</a>
            <?php endif; ?>
            <a class="btn ghost" href="<?= e(url('dashboard.php')) ?>">Dashboard</a>
        </div>
    </div>

    <div class="case-grid">
        <div class="case-main">
            <section class="panel pad">
                <div class="panelhead flush">
                    <h2>Device &amp; incident details</h2>
                    <span class="<?= e(status_badge_class($report['incident_type'])) ?>"><?= e(ucfirst($report['incident_type'])) ?></span>
                </div>
                <dl class="details-grid">
                    <div>
                        <dt>Device</dt>
                        <dd><?= e(trim(($report['manufacturer'] ?? '') . ' ' . ($report['model'] ?? '')) ?: 'Unspecified device') ?></dd>
                    </div>
                    <div>
                        <dt>IMEI</dt>
                        <dd>
                            <?php if ($revealedImei !== null): ?>
                                <code><?= e($revealedImei) ?></code>
                            <?php else: ?>
                                <code><?= e(mask_imei($report['imei_last4'])) ?></code>
                                <?php if ($isStaff): ?>
                                    <form method="post" class="inline">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="reveal_imei">
                                        <button class="btn tiny ghost">Reveal (audited)</button>
                                    </form>
                                <?php endif; ?>
                            <?php endif; ?>
                        </dd>
                    </div>
                    <div>
                        <dt>Incident date</dt>
                        <dd><?= e(format_date($report['incident_date'])) ?></dd>
                    </div>
                    <div>
                        <dt>Location</dt>
                        <dd><?= e(trim(($report['city'] ? $report['city'] . ', ' : '') . ($report['province'] ?? '')) ?: '—') ?></dd>
                    </div>
                    <div>
                        <dt>Police case reference</dt>
                        <dd><?= e($report['police_case_reference'] ?: 'Not provided yet') ?></dd>
                    </div>
                    <div>
                        <dt>Assigned investigator</dt>
                        <dd><?= e($report['investigator_name'] ?: 'Unassigned') ?></dd>
                    </div>
                    <?php if ($isStaff): ?>
                        <div>
                            <dt>Reporter</dt>
                            <dd><?= e($report['owner_name']) ?> (<?= e($report['owner_email']) ?>)</dd>
                        </div>
                        <div>
                            <dt>Contact phone</dt>
                            <dd><?= e($report['owner_phone'] ?: '—') ?></dd>
                        </div>
                    <?php endif; ?>
                </dl>
                <?php if (!empty($report['description'])): ?>
                    <div class="case-desc">
                        <strong>Description</strong>
                        <p><?= nl2br(e($report['description'])) ?></p>
                    </div>
                <?php endif; ?>
            </section>

            <section class="panel pad spaced-top">
                <div class="panelhead flush">
                    <h2>Device position &amp; sighting map (<?= count($locations) ?>)</h2>
                    <span class="muted">Last-known pins, owner GPS check-ins &amp; finder sightings</span>
                </div>

                <div class="map-box tall" data-location-map data-locations="<?= e(json_encode($mapPayload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) ?>"></div>

                <?php if ($locations): ?>
                    <div class="tablewrap spaced-top">
                        <table>
                            <tr>
                                <th>Source</th>
                                <th>Coordinates</th>
                                <th>Landmark / note</th>
                                <th>Finder contact</th>
                                <th>Recorded</th>
                                <th>Map</th>
                            </tr>
                            <?php foreach ($locations as $loc): ?>
                                <?php
                                $lat = number_format((float) $loc['latitude'], 6, '.', '');
                                $lng = number_format((float) $loc['longitude'], 6, '.', '');
                                $mapsUrl = 'https://www.openstreetmap.org/?mlat=' . rawurlencode($lat) . '&mlon=' . rawurlencode($lng) . '#map=16/' . rawurlencode($lat) . '/' . rawurlencode($lng);
                                ?>
                                <tr>
                                    <td><span class="<?= e(location_source_badge_class($loc['source_type'])) ?>"><?= e(location_source_label($loc['source_type'])) ?></span></td>
                                    <td>
                                        <code><?= e($lat) ?>, <?= e($lng) ?></code>
                                        <?php if ($loc['accuracy_meters'] !== null): ?>
                                            <small>±<?= (int) $loc['accuracy_meters'] ?> m</small>
                                        <?php endif; ?>
                                    </td>
                                    <td class="wrapcell">
                                        <strong><?= e($loc['location_label'] ?: 'Pinned position') ?></strong>
                                        <?php if (!empty($loc['notes'])): ?>
                                            <small><?= e($loc['notes']) ?></small>
                                        <?php endif; ?>
                                    </td>
                                    <td><?= e($loc['contact_info'] ?: '—') ?></td>
                                    <td><?= e(format_date($loc['recorded_at'], 'd M Y H:i')) ?></td>
                                    <td><a class="btn tiny ghost" href="<?= e($mapsUrl) ?>" target="_blank" rel="noopener">Open map</a></td>
                                </tr>
                            <?php endforeach; ?>
                        </table>
                    </div>
                <?php else: ?>
                    <p class="muted spaced-top">No GPS or map positions recorded for this case yet. Pin a last-known position below or share a sighting from the Check IMEI page.</p>
                <?php endif; ?>

                <form method="post" class="stack spaced-top" data-location-picker>
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="add_location">
                    <input type="hidden" name="accuracy_meters" value="">
                    <div class="actions-inline">
                        <button type="button" class="btn small ghost" data-use-gps>Use current GPS location</button>
                        <button type="button" class="btn small ghost" data-clear-gps>Clear pin</button>
                        <span class="gps-status" data-gps-status>Click the picker map below to drop a pin.</span>
                    </div>
                    <div class="map-box" data-picker-map></div>
                    <div class="twocol">
                        <label>Latitude
                            <input name="latitude" required inputmode="decimal" placeholder="-26.2041">
                        </label>
                        <label>Longitude
                            <input name="longitude" required inputmode="decimal" placeholder="28.0473">
                        </label>
                    </div>
                    <div class="twocol">
                        <label>Landmark / area
                            <input name="location_label" maxlength="160" placeholder="e.g. Rosebank Mall entrance">
                        </label>
                        <label>Notes
                            <input name="location_notes" maxlength="500" placeholder="Time spotted, direction, or context">
                        </label>
                    </div>
                    <button class="btn small">Add location pin to case</button>
                </form>
            </section>

            <section class="panel pad spaced-top">
                <div class="panelhead flush">
                    <h2>Supporting evidence (<?= count($evidenceRows) ?>)</h2>
                </div>
                <?php if ($evidenceRows): ?>
                    <div class="tablewrap">
                        <table>
                            <tr>
                                <th>Document</th>
                                <th>Type</th>
                                <th>Uploaded</th>
                                <th>Review</th>
                                <th>Action</th>
                            </tr>
                            <?php foreach ($evidenceRows as $ev): ?>
                                <tr>
                                    <td>
                                        <a class="caselink" href="<?= e(url('evidence.php?id=' . (int) $ev['id'])) ?>">
                                            <?= e($ev['original_filename'] ?: 'Evidence #' . (int) $ev['id']) ?>
                                        </a>
                                    </td>
                                    <td><?= e(evidence_type_label($ev['evidence_type'])) ?></td>
                                    <td><?= e(format_date($ev['created_at'])) ?></td>
                                    <td><span class="<?= e(status_badge_class($ev['review_status'])) ?>"><?= e(status_label($ev['review_status'])) ?></span></td>
                                    <td>
                                        <div class="actions-inline">
                                            <a class="btn tiny ghost" href="<?= e(url('evidence.php?id=' . (int) $ev['id'])) ?>">Download</a>
                                            <?php if ($isStaff): ?>
                                                <form method="post" class="statusform">
                                                    <?= csrf_field() ?>
                                                    <input type="hidden" name="action" value="review_evidence">
                                                    <input type="hidden" name="evidence_id" value="<?= (int) $ev['id'] ?>">
                                                    <select name="review_status">
                                                        <?php foreach (['pending', 'accepted', 'rejected'] as $evSt): ?>
                                                            <option value="<?= e($evSt) ?>" <?= $ev['review_status'] === $evSt ? 'selected' : '' ?>><?= e(status_label($evSt)) ?></option>
                                                        <?php endforeach; ?>
                                                    </select>
                                                    <button class="btn tiny">Save</button>
                                                </form>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </table>
                    </div>
                <?php else: ?>
                    <p class="muted">No supporting documents have been uploaded for this case yet.</p>
                <?php endif; ?>

                <form method="post" enctype="multipart/form-data" class="stack spaced-top">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="upload_evidence">
                    <div class="twocol">
                        <label>Evidence type
                            <select name="evidence_type">
                                <?php foreach (EVIDENCE_ALLOWED_TYPES as $evType): ?>
                                    <option value="<?= e($evType) ?>"><?= e(evidence_type_label($evType)) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <label>Upload file (PDF, JPG, PNG, WEBP · max 5 MB)
                            <input type="file" name="evidence_file" accept=".pdf,.jpg,.jpeg,.png,.webp" required>
                        </label>
                    </div>
                    <button class="btn small">Upload supporting evidence</button>
                </form>
            </section>

            <section class="panel pad spaced-top">
                <div class="panelhead flush">
                    <h2>Network provider checks (<?= count($statusChecks) ?>)</h2>
                </div>
                <?php if ($statusChecks): ?>
                    <div class="tablewrap">
                        <table>
                            <tr>
                                <th>Provider</th>
                                <th>Check type</th>
                                <th>Result</th>
                                <th>Reference</th>
                                <th>Requested</th>
                                <th>Details</th>
                            </tr>
                            <?php foreach ($statusChecks as $sc): ?>
                                <?php
                                $summary = json_decode((string) ($sc['response_summary'] ?? '{}'), true);
                                $msg = is_array($summary) ? ($summary['message'] ?? '') : '';
                                ?>
                                <tr>
                                    <td><?= e($sc['provider_name']) ?></td>
                                    <td><?= e(ucfirst($sc['check_type'])) ?></td>
                                    <td><span class="<?= e(status_badge_class($sc['result_status'])) ?>"><?= e(status_label($sc['result_status'])) ?></span></td>
                                    <td><?= e($sc['provider_reference'] ?: '—') ?></td>
                                    <td><?= e(format_date($sc['requested_at'], 'd M Y H:i')) ?></td>
                                    <td class="wrapcell"><?= e($msg ?: '—') ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </table>
                    </div>
                <?php else: ?>
                    <p class="muted">No provider checks have been logged for this case yet.</p>
                <?php endif; ?>
            </section>

            <section class="panel pad spaced-top">
                <div class="panelhead flush">
                    <h2>Case activity timeline</h2>
                </div>
                <?php if ($auditRows): ?>
                    <ul class="timeline">
                        <?php foreach ($auditRows as $ae): ?>
                            <li>
                                <div>
                                    <strong><?= e(status_label($ae['event_type'])) ?></strong>
                                    <span class="<?= e(status_badge_class($ae['outcome'])) ?>"><?= e(status_label($ae['outcome'])) ?></span>
                                </div>
                                <small class="muted">
                                    <?= e(format_date($ae['created_at'], 'd M Y H:i')) ?>
                                    <?php if (!empty($ae['actor_name'])): ?>
                                        · by <?= e($ae['actor_name']) ?>
                                    <?php endif; ?>
                                </small>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php else: ?>
                    <p class="muted">No recorded events yet.</p>
                <?php endif; ?>
            </section>
        </div>

        <aside class="case-side">
            <section class="panel pad">
                <div class="panelhead flush">
                    <h2>Official OS phone trackers</h2>
                </div>
                <p class="muted">For live satellite/device tracking on an active phone, sign into the manufacturer's recovery portal with your phone's Google or Apple account:</p>
                <div class="stack compact">
                    <a class="btn small full" href="https://www.google.com/android/find/" target="_blank" rel="noopener">Open Google Find Hub (Android) ↗</a>
                    <a class="btn small full ghost" href="https://www.icloud.com/find" target="_blank" rel="noopener">Open Apple Find My (iPhone) ↗</a>
                    <?php if ($isOwner): ?>
                        <a class="btn small full ghost" href="<?= e(url('checkin.php?id=' . $reportId)) ?>">PhoneTrace GPS Check-in</a>
                    <?php endif; ?>
                </div>
                <small class="muted spaced-top" style="display:block">An IMEI alone cannot trigger live GPS tracking. Any coordinates you see in Find Hub / Find My can be pinned on this case map for SAPS and investigators.</small>
            </section>

            <section class="panel pad spaced-top">
                <div class="panelhead flush">
                    <h2>Update SAPS reference</h2>
                </div>
                <form method="post" class="stack">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="update_police_ref">
                    <label>Police case reference
                        <input name="police_case_reference" maxlength="100" value="<?= e($report['police_case_reference'] ?? '') ?>" placeholder="e.g. SAPS CAS 123/04/2026">
                    </label>
                    <button class="btn small full">Save police reference</button>
                </form>
            </section>

            <?php if ($isOwner && $report['incident_type'] !== 'recovered' && !in_array($report['status'], ['rejected', 'disputed'], true)): ?>
                <section class="panel pad spaced-top">
                    <div class="panelhead flush">
                        <h2>Found your device?</h2>
                    </div>
                    <p class="muted">If you have recovered your phone, mark this report as recovered so investigators and records stay accurate.</p>
                    <form method="post">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="mark_recovered">
                        <button class="btn small full ghost">Mark device as recovered</button>
                    </form>
                </section>
            <?php endif; ?>

            <?php if ($isStaff): ?>
                <section class="panel pad spaced-top">
                    <div class="panelhead flush">
                        <h2>Investigator controls</h2>
                    </div>
                    <form method="post" class="stack">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="staff_update_case">
                        <label>Case status
                            <select name="status">
                                <?php foreach (['submitted', 'under_review', 'verified', 'resolved', 'rejected', 'disputed'] as $st): ?>
                                    <option value="<?= e($st) ?>" <?= $report['status'] === $st ? 'selected' : '' ?>><?= e(status_label($st)) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <label>Incident type
                            <select name="incident_type">
                                <?php foreach (['lost', 'stolen', 'recovered', 'disputed'] as $it): ?>
                                    <option value="<?= e($it) ?>" <?= $report['incident_type'] === $it ? 'selected' : '' ?>><?= e(ucfirst($it)) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <label>Assigned investigator
                            <select name="assigned_investigator_id">
                                <option value="0">Unassigned</option>
                                <?php foreach ($staffList as $staff): ?>
                                    <option value="<?= (int) $staff['id'] ?>" <?= (int) ($report['assigned_investigator_id'] ?? 0) === (int) $staff['id'] ? 'selected' : '' ?>>
                                        <?= e($staff['full_name']) ?> (<?= e($staff['role']) ?>)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <button class="btn small full">Update case</button>
                    </form>
                </section>

                <section class="panel pad spaced-top">
                    <div class="panelhead flush">
                        <h2>Log provider check</h2>
                    </div>
                    <p class="muted">Records an idempotent check against configured operator connections (or marks as unconfigured).</p>
                    <form method="post" class="stack">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="run_provider_check">
                        <label>Network provider
                            <select name="provider_id">
                                <?php foreach ($providers as $prov): ?>
                                    <option value="<?= (int) $prov['id'] ?>"><?= e($prov['display_name']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <label>Check type
                            <select name="check_type">
                                <?php foreach (PROVIDER_CHECK_TYPES as $ct): ?>
                                    <option value="<?= e($ct) ?>"><?= e(ucfirst($ct)) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <label>Environment
                            <select name="environment">
                                <option value="sandbox">Sandbox</option>
                                <option value="production">Production</option>
                            </select>
                        </label>
                        <button class="btn small full">Run provider check</button>
                    </form>
                </section>
            <?php endif; ?>
        </aside>
    </div>
</div>
<?php page_footer(); ?>
