<?php
// Attach the saved Origin MBZ to an existing successful restore receipt.

use local_coursemigrator\archive;
use local_coursemigrator\receiver_token;
use local_coursemigrator\restore_reconciliation;
use local_coursemigrator\sftp_inbox;

require_once(__DIR__ . '/../../config.php');
require_once(__DIR__ . '/metadata.php');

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
$reconcile = optional_param('reconcile', false, PARAM_BOOL);
$migrationid = optional_param('origin_migration_id', 0, PARAM_INT);
if ($id < 1 || $courseid < 2 || $destinationid < 2 || $url === '' || basename($filename) !== $filename
        || !preg_match('/\.mbz\z/i', $filename) || ($transferid !== '' && !preg_match('/\A[a-f0-9]{32}\z/', $transferid))
        || ($reconcile && $migrationid <= 0)) {
    coursemigrator_recovery_response(400, 'Invalid archive recovery identity.');
    exit;
}

$source = ['source_moodle_url' => $url, 'source_course_id' => $courseid];
$key = $reconcile ? restore_reconciliation::key($source, $migrationid, $filename, $transferid) : null;
$factory = \core\lock\lock_config::get_lock_factory('local_coursemigrator');
$lock = $factory->get_lock($reconcile ? 'archive-reconciliation-' . $key : 'archive-recovery-' . $id, 2);
if (!$lock) {
    coursemigrator_recovery_response(409, 'This archive is already being recovered.');
    exit;
}

$receiptlock = null;
try {
    if ($reconcile) {
        $counts = json_decode(optional_param('source_counts', '', PARAM_RAW), true);
        $shortname = required_param('expected_shortname', PARAM_RAW_TRIMMED);
        $hierarchy = json_decode(required_param('expected_hierarchy', PARAM_RAW), true);
        $match = restore_reconciliation::find($source, $shortname, $hierarchy, $destinationid, $counts);
        if ($match === null || (int)$match[0]->id !== $id) {
            throw new RuntimeException('Destination could not confirm the existing course and matching historical receipt.');
        }
        [$historical, $course] = $match;
        $record = $DB->get_record('course_migrator_receiver', $source + ['reconciled_backup_key' => $key]);
        if ($record) {
            $receiptlock = $factory->get_lock('archive-recovery-' . $record->id, 2);
            if (!$receiptlock || (int)$record->destination_course_id !== $destinationid || $record->restore_status !== 'success') {
                throw new RuntimeException('The reconciliation receipt is busy or points to a different course.');
            }
        }
    } else {
        $params = ['url' => $url, 'courseid' => $courseid];
        $where = 'source_moodle_url = :url AND source_course_id = :courseid AND reconciled_backup_key IS NULL';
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
    }
    if ($record && !empty($record->archive_file_manifest) && archive::retained_path($record) !== null) {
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

    $archiveowner = $record ?: $historical;
    $manifest = archive::inspect($file, $archiveowner, $filename);
    $manifestjson = json_encode($manifest, JSON_THROW_ON_ERROR);
    $directory = archive::receipt_directory($archiveowner);
    if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
        throw new RuntimeException('Unable to create the recovery archive directory.');
    }
    $prefix = $reconcile ? 'reconciled-' : 'recovered-';
    $archivefilename = $prefix . $id . '-' . bin2hex(random_bytes(16)) . '.mbz';
    $archivepath = $directory . DIRECTORY_SEPARATOR . $archivefilename;
    archive::store($file, $archivepath);
    try {
        $update = [
            'mbz_filename' => $archivefilename,
            'submitted_filename' => $record->submitted_filename ?? ($reconcile || $transferid === '' ? $filename : null),
            'archive_course_files' => $manifest['total'],
            'archive_file_manifest' => $manifestjson,
            'verification_status' => 'pending',
            'verification_message' => null,
            'verification_checked_at' => 0,
            'updated_at' => time(),
        ];
        if ($record) {
            $DB->update_record('course_migrator_receiver', ['id' => $record->id] + $update);
        } else {
            $DB->insert_record('course_migrator_receiver', $update + $source + [
                'source_course_fullname' => $historical->source_course_fullname,
                'source_course_shortname' => $shortname,
                'destination_course_id' => $course->id,
                'destination_course_fullname' => $course->fullname,
                'destination_course_shortname' => $course->shortname,
                'institute' => $historical->institute,
                'program' => $historical->program,
                'batch' => $historical->batch,
                'semester' => $historical->semester,
                'specialization' => $historical->specialization,
                'source_metadata_json' => json_encode(array_intersect_key($counts, array_flip(COURSEMIGRATOR_COURSE_METRICS)),
                    JSON_THROW_ON_ERROR),
                'destination_metadata_json' => $historical->destination_metadata_json,
                'reconciled_backup_key' => $key,
                'restore_status' => 'success',
                'restore_message' => 'Existing course confirmed from restore receipt ' . $id . '. The saved Origin MBZ was retained.',
                'created_at' => time(),
            ]);
        }
    } catch (Throwable $e) {
        unlink($archivepath);
        throw $e;
    }
    coursemigrator_recovery_response(200, 'The validated MBZ was retained for the existing restored course.');
} catch (Throwable $e) {
    coursemigrator_recovery_response(422, $e->getMessage());
} finally {
    if ($receiptlock) {
        $receiptlock->release();
    }
    $lock->release();
}
