<?php
// Attach the saved Origin MBZ to an existing successful restore receipt.

use local_coursemigrator\archive;
use local_coursemigrator\receiver_token;
use local_coursemigrator\sftp_inbox;

require_once(__DIR__ . '/../../config.php');

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function coursemigrator_recovery_response(int $code, string $message): void {
    http_response_code($code);
    echo json_encode(['success' => $code === 200, 'message' => $message], JSON_INVALID_UTF8_SUBSTITUTE);
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    coursemigrator_recovery_response(405, 'Archive recovery requires POST.');
    exit;
}
$expected = receiver_token::configured();
$token = $_SERVER['HTTP_X_COURSE_MIGRATOR_TOKEN'] ?? '';
if ($expected === '' || !is_string($token) || !hash_equals($expected, $token)) {
    coursemigrator_recovery_response(401, 'Invalid authentication token.');
    exit;
}

$id = required_param('receipt_id', PARAM_INT);
$courseid = required_param('source_course_id', PARAM_INT);
$destinationid = required_param('expected_destination_id', PARAM_INT);
$url = rtrim(required_param('source_url', PARAM_RAW_TRIMMED), '/');
$filename = required_param('filename', PARAM_RAW_TRIMMED);
$transferid = optional_param('transfer_id', '', PARAM_RAW_TRIMMED);
if ($id < 1 || $courseid < 2 || $destinationid < 2 || $url === '' || basename($filename) !== $filename
        || !preg_match('/\.mbz\z/i', $filename) || ($transferid !== '' && !preg_match('/\A[a-f0-9]{32}\z/', $transferid))) {
    coursemigrator_recovery_response(400, 'Invalid archive recovery identity.');
    exit;
}

$lock = \core\lock\lock_config::get_lock_factory('local_coursemigrator')->get_lock('archive-recovery-' . $id, 2);
if (!$lock) {
    coursemigrator_recovery_response(409, 'This archive is already being recovered.');
    exit;
}

try {
    $params = ['url' => $url, 'courseid' => $courseid];
    $where = 'source_moodle_url = :url AND source_course_id = :courseid';
    if ($transferid !== '') {
        $where .= ' AND sftp_transfer_key = :transferkey';
        $params['transferkey'] = hash('sha256', $url . ':' . $transferid);
    } else {
        $where .= ' AND sftp_transfer_key IS NULL AND (submitted_filename = :submitted'
            . ' OR (submitted_filename IS NULL AND mbz_filename = :legacy))';
        $params += ['submitted' => $filename, 'legacy' => $filename];
    }
    $receipts = $DB->get_records_select('course_migrator_receiver', $where, $params, 'id DESC', '*', 0, 2);
    $record = $receipts[$id] ?? null;
    if (count($receipts) !== 1 || !$record || $record->restore_status !== 'success'
            || (int)$record->destination_course_id !== $destinationid
            || !$DB->record_exists('course', ['id' => $destinationid])) {
        throw new RuntimeException('Archive recovery requires one matching successful restore receipt and an existing course.');
    }
    if (!empty($record->archive_file_manifest) && archive::retained_path($record) !== null) {
        coursemigrator_recovery_response(200, 'The validated archive is already retained.');
        return;
    }

    $transfer = optional_param('staged_archive', '', PARAM_RAW);
    if ($transfer !== '') {
        $descriptor = json_decode($transfer, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($descriptor) || isset($_FILES['mbz'])) {
            throw new RuntimeException('Invalid staged archive request.');
        }
        $file = sftp_inbox::verified_copy('/data/temp', $descriptor);
    } else {
        $upload = $_FILES['mbz'] ?? [];
        $file = $upload['tmp_name'] ?? '';
        if (($upload['error'] ?? null) !== UPLOAD_ERR_OK || !is_uploaded_file($file) || filesize($file) <= 0) {
            throw new RuntimeException('The archive upload failed.');
        }
    }

    $manifest = archive::inspect($file, $record, $filename);
    $manifestjson = json_encode($manifest, JSON_THROW_ON_ERROR);
    $directory = archive::receipt_directory($record);
    if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
        throw new RuntimeException('Unable to create the recovery archive directory.');
    }
    $archivefilename = 'recovered-' . $id . '-' . bin2hex(random_bytes(16)) . '.mbz';
    $archivepath = $directory . DIRECTORY_SEPARATOR . $archivefilename;
    archive::store($file, $archivepath);
    try {
        $DB->update_record('course_migrator_receiver', [
            'id' => $id,
            'mbz_filename' => $archivefilename,
            'submitted_filename' => $record->submitted_filename ?? ($transferid === '' ? $filename : null),
            'archive_course_files' => $manifest['total'],
            'archive_file_manifest' => $manifestjson,
            'verification_status' => 'pending',
            'verification_message' => null,
            'verification_checked_at' => 0,
            'updated_at' => time(),
        ]);
    } catch (Throwable $e) {
        unlink($archivepath);
        throw $e;
    }
    coursemigrator_recovery_response(200, 'The validated MBZ was retained for the existing restored course.');
} catch (Throwable $e) {
    coursemigrator_recovery_response(422, $e->getMessage());
} finally {
    $lock->release();
}
