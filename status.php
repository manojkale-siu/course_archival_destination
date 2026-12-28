<?php
// Reconcile restore status and cache the count from retained manifests.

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

/** Check the actual course's category names from leaf to root. */
function coursemigrator_status_matches_hierarchy(int $categoryid, array $hierarchy): bool {
    global $DB;

    foreach (array_reverse($hierarchy) as $name) {
        if ($name === '') {
            continue;
        }
        $category = $DB->get_record('course_categories', ['id' => $categoryid], 'id,name,parent');
        if (!$category || $category->name !== $name) {
            return false;
        }
        $categoryid = (int)$category->parent;
    }
    return $categoryid === 0;
}

/** Locate HTTPS receipts by the submitted name, including archives saved before renaming was introduced. */
function coursemigrator_status_https_receipts(array $source, string $filename, bool $successfulonly = false, int $limit = 0): array {
    global $DB;

    $where = 'source_moodle_url = :source_moodle_url AND source_course_id = :source_course_id'
        . ' AND sftp_transfer_key IS NULL'
        . ' AND (submitted_filename = :submitted OR (submitted_filename IS NULL AND mbz_filename = :legacy))';
    $params = $source + ['submitted' => $filename, 'legacy' => $filename];
    if ($successfulonly) {
        $where .= ' AND restore_status = :success';
        $params['success'] = 'success';
    }
    return $DB->get_records_select('course_migrator_receiver', $where, $params, 'id DESC', '*', 0, $limit);
}

/** Resolve duplicate receipts only when they identify one restored course and agree on its backup. */
function coursemigrator_status_match_restore(array $records, string $shortname, $hierarchy): ?array {
    global $DB;

    if ($shortname === '' || !is_array($hierarchy) || array_keys($hierarchy) !== range(0, 4)
            || count(array_filter($hierarchy, 'is_string')) !== 5 || $hierarchy[0] === '' || $hierarchy[1] === '') {
        return null;
    }

    $match = null;
    $signature = null;
    foreach ($records as $record) {
        if ((int)$record->destination_course_id <= 1 || empty($record->mbz_filename)) {
            continue;
        }
        $course = $DB->get_record('course', ['id' => (int)$record->destination_course_id], 'id,fullname,shortname,category');
        if (!$course || $course->shortname !== $shortname
                || !coursemigrator_status_matches_hierarchy((int)$course->category, $hierarchy)) {
            continue;
        }

        $sourcecounts = json_decode((string)$record->source_metadata_json, true);
        $counts = [];
        foreach (COURSEMIGRATOR_COURSE_METRICS as $key) {
            $counts[$key] = filter_var($sourcecounts[$key] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        }
        if (in_array(false, $counts, true)) {
            return null;
        }
        $receipt = json_decode((string)$record->sftp_response_json, true);
        $candidate = [(int)$course->id, $record->mbz_filename, $counts, $receipt['data']['mbz']['size'] ?? null];
        if ($match !== null && $candidate !== $signature) {
            return null;
        }
        if ($match === null) {
            $match = [$record, $course];
            $signature = $candidate;
        }
    }
    return $match;
}

/** Return a conflict with a fresh status check for whether a resend can use the requested shortname. */
function coursemigrator_status_conflict(string $state, array $source, string $shortname, $hierarchy, bool $missingreceipt): void {
    global $DB;

    $retry = $shortname !== '' && is_array($hierarchy) && array_keys($hierarchy) === range(0, 4)
        && count(array_filter($hierarchy, 'is_string')) === 5 && $hierarchy[0] !== '' && $hierarchy[1] !== ''
        && !$DB->record_exists('course', ['shortname' => $shortname])
        && !$DB->record_exists('course_migrator_receiver', $source + [
            'restore_status' => 'pending', 'source_course_shortname' => $shortname,
        ]);
    coursemigrator_status_response($state, 200, ['retry_allowed' => $retry, 'receipt_missing' => $missingreceipt]);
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
$shortname = optional_param('expected_shortname', '', PARAM_RAW_TRIMMED);
$hierarchy = json_decode(optional_param('expected_hierarchy', '', PARAM_RAW), true);
$destinationid = optional_param('expected_destination_id', 0, PARAM_INT);
if ($url === '' || $courseid < 2 || ($transferid !== '' && !preg_match('/\A[a-f0-9]{32}\z/', $transferid))
        || ($transferid === '' && $filename === '')) {
    coursemigrator_status_response('invalid_identity', 400);
}
$source = ['source_moodle_url' => $url, 'source_course_id' => $courseid];
$params = $source;
if ($transferid !== '') {
    $params['sftp_transfer_key'] = hash('sha256', $url . ':' . $transferid);
    $records = $DB->get_records('course_migrator_receiver', $params, 'id DESC', '*', 0, 2);
} else {
    $records = coursemigrator_status_https_receipts($source, $filename, false, 2);
}
$matchedidentity = count($records) > 1;
$matchedother = false;
if ($matchedidentity) {
    $successful = $transferid !== ''
        ? $DB->get_records('course_migrator_receiver', $params + ['restore_status' => 'success'], 'id DESC')
        : coursemigrator_status_https_receipts($source, $filename, true);
    $match = coursemigrator_status_match_restore($successful, $shortname, $hierarchy);
    if ($match === null) {
        $successful = $DB->get_records('course_migrator_receiver', $source + ['restore_status' => 'success'], 'id DESC');
        $match = coursemigrator_status_match_restore($successful, $shortname, $hierarchy);
        $matchedother = $match !== null;
    }
    if ($match === null) {
        coursemigrator_status_conflict('ambiguous', $source, $shortname, $hierarchy, false);
    }
    [$record, $course] = $match;
} else {
    $record = reset($records);
}
if (!$record || $record->restore_status !== 'success') {
    if ($record && $record->restore_status === 'pending') {
        coursemigrator_status_response('pending');
    }
    $other = $DB->record_exists('course_migrator_receiver', $source + ['restore_status' => 'success']);
    if (!$other) {
        coursemigrator_status_response($record ? 'failed' : 'not_found');
    }
    $successful = $DB->get_records('course_migrator_receiver', $source + ['restore_status' => 'success'], 'id DESC');
    $match = coursemigrator_status_match_restore($successful, $shortname, $hierarchy);
    if ($match === null) {
        coursemigrator_status_conflict('different_backup', $source, $shortname, $hierarchy, !$record);
    }
    [$record, $course] = $match;
    $matchedidentity = true;
    $matchedother = true;
}
$course = $course ?? $DB->get_record('course', ['id' => (int)$record->destination_course_id], 'id,fullname,shortname');
if (!$course || empty($record->mbz_filename)) {
    coursemigrator_status_response('unverified');
}
$sourcecounts = json_decode((string)$record->source_metadata_json, true);
$archivepath = \local_coursemigrator\archive::retained_path($record);
$archivefilecount = $archivepath !== null && $record->archive_course_files !== null ? (int)$record->archive_course_files : null;
if ($archivepath !== null && $archivefilecount === null) {
    try {
        $submitted = $record->submitted_filename ?? (empty($record->sftp_transfer_key) ? $record->mbz_filename : '');
        $archivefilecount = \local_coursemigrator\archive::inspect($archivepath, $record, $submitted);
        // A concurrent archive recovery must keep the count for its new file.
        $DB->set_field_select('course_migrator_receiver', 'archive_course_files', $archivefilecount,
            'id = :id AND mbz_filename = :filename AND archive_course_files IS NULL',
            ['id' => $record->id, 'filename' => $record->mbz_filename]);
    } catch (Throwable $e) {
        // An old receipt may point to a file overwritten by a different course.
        error_log('Course Migrator could not validate archive for receipt ' . $record->id . ': ' . $e->getMessage());
    }
}
if ($archivefilecount === null) {
    if ($matchedother) {
        coursemigrator_status_conflict(count($records) > 1 ? 'ambiguous' : 'different_backup', $source,
            $shortname, $hierarchy, false);
    }
    $canrecover = !$matchedidentity && !$matchedother && (int)$course->id === $destinationid;
    coursemigrator_status_response('archive_required', 200, [
        'course' => $course,
        'source_counts' => $sourcecounts,
        'transfer_id' => $transferid,
        'receipt_id' => $canrecover ? (int)$record->id : null,
        'archive_retained' => false,
        'matched_restore_identity' => $matchedidentity,
        'matched_other_backup' => false,
    ]);
}

$destination = coursemigrator_get_course_metadata((int)$course->id);
$mismatches = [];
foreach (COURSEMIGRATOR_COURSE_METRICS as $key) {
    $left = filter_var($key === 'course_files' ? $archivefilecount : ($sourcecounts[$key] ?? null),
        FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
    $right = filter_var($destination[$key] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
    if ($left === false || $left !== $right) {
        $mismatches[$key] = ['source' => $left === false ? null : $left, 'destination' => $right === false ? null : $right];
    }
}

coursemigrator_status_response($mismatches ? 'unverified' : 'verified', 200, [
    'course' => $course,
    'source_counts' => $sourcecounts,
    'mismatches' => $mismatches,
    'transfer_id' => $transferid,
    'archive_retained' => true,
    'archive_course_files' => $archivefilecount,
    'matched_restore_identity' => $matchedidentity,
    'matched_other_backup' => $matchedother,
]);
