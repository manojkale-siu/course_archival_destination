<?php
// Read-only reconciliation endpoint for authenticated Origins.

require_once(__DIR__ . '/../../config.php');
require_once(__DIR__ . '/metadata.php');

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

/** Respond with a reconciliation state without triggering a restore. */
function coursemigrator_status_response(string $state, int $code = 200, array $data = []): void {
    http_response_code($code);
    echo json_encode(['state' => $state] + $data, JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    coursemigrator_status_response('invalid_method', 405);
}
$expected = \local_coursemigrator\receiver_token::configured();
if ($expected === '') {
    coursemigrator_status_response('receiver_authentication_unavailable', 503);
}
$token = $_SERVER['HTTP_X_COURSE_MIGRATOR_TOKEN'] ?? '';
if (!is_string($token) || !hash_equals($expected, $token)) {
    coursemigrator_status_response('unauthorized', 401);
}

$url = rtrim(required_param('source_url', PARAM_RAW_TRIMMED), '/');
$courseid = required_param('source_course_id', PARAM_INT);
$transferid = optional_param('transfer_id', '', PARAM_RAW_TRIMMED);
$filename = optional_param('filename', '', PARAM_RAW_TRIMMED);
if ($url === '' || $courseid < 2 || ($transferid !== '' && !preg_match('/\A[a-f0-9]{32}\z/', $transferid))
        || ($transferid === '' && $filename === '')) {
    coursemigrator_status_response('invalid_identity', 400);
}
$source = ['source_moodle_url' => $url, 'source_course_id' => $courseid];
$params = $source;
if ($transferid !== '') {
    $params['sftp_transfer_key'] = hash('sha256', $url . ':' . $transferid);
} else {
    $params['mbz_filename'] = $filename;
}
$records = $DB->get_records('course_migrator_receiver', $params, 'id DESC', '*', 0, 2);
if (!$records) {
    $other = $DB->record_exists('course_migrator_receiver', $source + ['restore_status' => 'success']);
    coursemigrator_status_response($other ? 'different_backup' : 'not_found');
}
if (count($records) !== 1) {
    coursemigrator_status_response('ambiguous');
}
$record = reset($records);
if ($record->restore_status !== 'success') {
    if ($record->restore_status === 'pending') {
        coursemigrator_status_response('pending');
    }
    $other = $DB->record_exists('course_migrator_receiver', $source + ['restore_status' => 'success']);
    coursemigrator_status_response($other ? 'different_backup' : 'failed');
}
$course = $DB->get_record('course', ['id' => (int)$record->destination_course_id], 'id,fullname,shortname');
if (!$course || empty($record->mbz_filename)) {
    coursemigrator_status_response('unverified');
}
$sourcecounts = json_decode((string)$record->source_metadata_json, true);
$destination = coursemigrator_get_course_metadata((int)$course->id);
$keys = ['enrolled_users', 'course_files', 'students_private_files', 'activities',
    'attendance_activities', 'attendance_sessions', 'feedback_activities'];
$mismatches = [];
foreach ($keys as $key) {
    $left = filter_var($sourcecounts[$key] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
    $right = filter_var($destination[$key] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
    if ($left === false || $left !== $right) {
        $mismatches[$key] = ['source' => $left === false ? null : $left, 'destination' => $right === false ? null : $right];
    }
}

$archiveavailable = false;
if ($transferid !== '' && $record->mbz_filename === $params['sftp_transfer_key'] . '.mbz') {
    $receipt = json_decode((string)$record->sftp_response_json, true);
    $expectedsize = $receipt['data']['mbz']['size'] ?? null;
    $directory = \local_coursemigrator\archive::directory((string)$record->institute, (string)$record->program,
        (string)$record->batch, (string)$record->semester, (string)$record->specialization);
    $archive = $directory . DIRECTORY_SEPARATOR . $record->mbz_filename;
    $archiveavailable = is_int($expectedsize) && $expectedsize > 0 && is_file($archive) && !is_link($archive)
        && @filesize($archive) === $expectedsize;
}

coursemigrator_status_response($mismatches ? 'unverified' : 'verified', 200, [
    'course' => $course,
    'source_counts' => $sourcecounts,
    'mismatches' => $mismatches,
    'transfer_id' => $transferid,
    'archive_retained' => $archiveavailable,
]);
