<?php
// Reconcile restore status and cache the count from retained manifests.

require_once(__DIR__ . '/../../config.php');
require_once(__DIR__ . '/metadata.php');

use local_coursemigrator\restore_reconciliation;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

/** Respond with a reconciliation state without triggering a restore. */
function coursemigrator_status_response(string $state, int $code = 200, array $data = []): void {
    http_response_code($code);
    echo json_encode(['state' => $state] + $data, JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

/** Resolve duplicate receipts only when they identify one restored course and agree on its backup. */
function coursemigrator_status_match_restore(array $records, string $shortname, $hierarchy): ?array {
    global $DB;

    if ($shortname === '' || !restore_reconciliation::valid_hierarchy($hierarchy)) {
        return null;
    }

    $match = null;
    $signature = null;
    foreach ($records as $record) {
        if ((int)$record->destination_course_id <= 1 || empty($record->mbz_filename)) {
            continue;
        }
        $course = $DB->get_record('course', ['id' => (int)$record->destination_course_id], 'id,fullname,shortname,category');
        if (!$course || !restore_reconciliation::matches_course($course, $shortname, $hierarchy)) {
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

    $retry = $shortname !== '' && restore_reconciliation::valid_hierarchy($hierarchy)
        && !$DB->record_exists('course', ['shortname' => $shortname])
        && !$DB->record_exists('course_migrator_receiver', $source + [
            'restore_status' => 'pending', 'source_course_shortname' => $shortname,
        ]);
    coursemigrator_status_response($state, 200, ['retry_allowed' => $retry, 'receipt_missing' => $missingreceipt]);
}

/** Offer archive-only recovery to clients that can send an exact saved MBZ for this migration. */
function coursemigrator_status_offer_reconciliation(array $source, string $shortname, $hierarchy,
        int $destinationid, int $migrationid, $counts, string $filename, string $transferid): void {
    if ($migrationid <= 0) {
        return;
    }
    $match = restore_reconciliation::find($source, $shortname, $hierarchy, $destinationid, $counts, $filename, $transferid);
    if ($match !== null) {
        [$record, $course] = $match;
        coursemigrator_status_response('reconcile_archive', 200, [
            'course' => $course,
            'receipt_id' => (int)$record->id,
        ]);
    }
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
$migrationid = optional_param('origin_migration_id', 0, PARAM_INT);
$counts = json_decode(optional_param('source_counts', '', PARAM_RAW), true);
if ($url === '' || $courseid < 2 || ($transferid !== '' && !preg_match('/\A[a-f0-9]{32}\z/', $transferid))
        || ($transferid === '' && $filename === '')) {
    coursemigrator_status_response('invalid_identity', 400);
}
$source = ['source_moodle_url' => $url, 'source_course_id' => $courseid];
$reconciliation = [$source, $shortname, $hierarchy, $destinationid, $migrationid, $counts, $filename, $transferid];
$reconciled = null;
if ($migrationid > 0) {
    $key = restore_reconciliation::key($source, $migrationid, $filename, $transferid);
    $reconciled = $DB->get_record('course_migrator_receiver', $source + ['reconciled_backup_key' => $key]);
}
if ($reconciled) {
    $course = $DB->get_record('course', ['id' => $reconciled->destination_course_id], 'id,fullname,shortname,category');
    if (!$course || $reconciled->restore_status !== 'success' || ($destinationid > SITEID
            ? (int)$course->id !== $destinationid : !restore_reconciliation::matches_course($course, $shortname, $hierarchy))) {
        coursemigrator_status_response('different_backup');
    }
    $records = [$reconciled];
} else {
    $records = restore_reconciliation::exact_receipts($source, $filename, $transferid, false, 2);
}
$matchedidentity = count($records) > 1;
$matchedother = false;
$originalrestores = $source + ['restore_status' => 'success', 'reconciled_backup_key' => null];
if ($matchedidentity) {
    $successful = restore_reconciliation::exact_receipts($source, $filename, $transferid, true);
    $match = coursemigrator_status_match_restore($successful, $shortname, $hierarchy);
    if ($migrationid > 0 && $destinationid > SITEID && is_array($counts)
            && ($match === null || (int)$match[1]->id !== $destinationid)) {
        $match = restore_reconciliation::find_linked($source, $destinationid, $counts, $filename, $transferid);
    }
    if ($match === null) {
        $successful = $DB->get_records('course_migrator_receiver', $originalrestores, 'id DESC');
        $match = coursemigrator_status_match_restore($successful, $shortname, $hierarchy);
        $matchedother = $match !== null;
    }
    if ($match === null) {
        coursemigrator_status_offer_reconciliation(...$reconciliation);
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
    $successful = $DB->get_records('course_migrator_receiver', $originalrestores, 'id DESC');
    $match = coursemigrator_status_match_restore($successful, $shortname, $hierarchy);
    if ($match === null) {
        coursemigrator_status_offer_reconciliation(...$reconciliation);
        coursemigrator_status_conflict('different_backup', $source, $shortname, $hierarchy, !$record);
    }
    [$record, $course] = $match;
    $matchedidentity = true;
    $matchedother = true;
}
$historicalcounts = array_intersect_key((array)json_decode((string)$record->source_metadata_json, true),
    array_flip(COURSEMIGRATOR_COURSE_METRICS));
if ($matchedother || (!$reconciled && $counts !== null && $historicalcounts != $counts)) {
    coursemigrator_status_offer_reconciliation(...$reconciliation);
}
$course = $course ?? $DB->get_record('course', ['id' => (int)$record->destination_course_id], 'id,fullname,shortname');
if (!$course) {
    coursemigrator_status_response('unverified');
}
$verification = empty($record->mbz_filename)
    ? ['state' => 'archive_required', 'source_counts' => json_decode((string)$record->source_metadata_json, true)]
    : \local_coursemigrator\restore_verification::check($record);
if ($verification['state'] === 'pending') {
    coursemigrator_status_response('pending');
}
$sourcecounts = $verification['source_counts'];
if ($verification['state'] === 'archive_required') {
    if ($reconciled && (int)$course->id === $destinationid) {
        coursemigrator_status_response('reconcile_archive', 200, ['course' => $course, 'receipt_id' => (int)$record->id]);
    }
    if ($matchedidentity || $reconciled) {
        coursemigrator_status_offer_reconciliation(...$reconciliation);
    }
    if ($matchedother) {
        coursemigrator_status_conflict(count($records) > 1 ? 'ambiguous' : 'different_backup', $source,
            $shortname, $hierarchy, false);
    }
    $canrecover = !$matchedidentity && (int)$course->id === $destinationid;
    coursemigrator_status_response('archive_required', 200, [
        'course' => $course,
        'source_counts' => $sourcecounts,
        'transfer_id' => $transferid,
        'receipt_id' => $canrecover ? (int)$record->id : null,
        'archive_recovery_blocker' => $canrecover ? null : 'Could not confirm one linked Destination course for the saved MBZ.',
        'archive_retained' => false,
        'matched_restore_identity' => $matchedidentity,
        'matched_other_backup' => false,
    ]);
}

$comparison = $verification['comparison'];
$mismatches = array_filter($comparison, static fn(array $count): bool => !$count['match']);

coursemigrator_status_response($verification['state'], 200, [
    'course' => $course,
    'source_counts' => $sourcecounts,
    'mismatches' => $mismatches,
    'transfer_id' => $transferid,
    'archive_retained' => true,
    'archive_course_files' => $verification['archive_course_files'],
    'file_verification' => $comparison['course_files'],
    'reconciled_restore' => (bool)$reconciled,
    'matched_restore_identity' => $matchedidentity,
    'matched_other_backup' => $matchedother,
]);
