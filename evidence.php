<?php
require dirname(__DIR__) . '/app/bootstrap.php';

$user = require_login();
$evidenceId = (int) ($_GET['id'] ?? 0);

if ($evidenceId <= 0) {
    http_response_code(404);
    exit('Evidence not found.');
}

$stmt = $pdo->prepare(
    'SELECT ev.*, r.owner_user_id
     FROM evidence ev
     JOIN reports r ON r.id = ev.report_id
     WHERE ev.id = ?'
);
$stmt->execute([$evidenceId]);
$evidence = $stmt->fetch();

if (!$evidence) {
    http_response_code(404);
    exit('Evidence not found.');
}

$isStaff = in_array($user['role'], ['admin', 'investigator'], true);
if ((int) $evidence['owner_user_id'] !== (int) $user['id'] && !$isStaff) {
    http_response_code(403);
    exit('Forbidden');
}

$filePath = evidence_file_path((string) $evidence['storage_key']);
if ($filePath === null) {
    http_response_code(404);
    exit('Stored evidence file is missing.');
}

$finfo = new finfo(FILEINFO_MIME_TYPE);
$mime = (string) $finfo->file($filePath);
if (!isset(EVIDENCE_ALLOWED_MIMES[$mime])) {
    $mime = 'application/octet-stream';
}

$filename = basename((string) ($evidence['original_filename'] ?: 'evidence'));
$filename = str_replace(['"', "\r", "\n"], '_', $filename);

audit($pdo, (int) $user['id'], (int) $evidence['report_id'], 'evidence_downloaded', 'success', [
    'evidence_id' => $evidenceId,
]);

header('X-Content-Type-Options: nosniff');
header('Content-Type: ' . $mime);
header('Content-Length: ' . (string) filesize($filePath));
header('Content-Disposition: attachment; filename="' . $filename . '"');
readfile($filePath);
exit;
