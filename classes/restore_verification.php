<?php
// Recheck an existing Destination restore against its retained backup.

namespace local_coursemigrator;

defined('MOODLE_INTERNAL') || die();

final class restore_verification {
    public static function can_check(\stdClass $record): bool {
        return $record->restore_status === 'success' && (int)$record->destination_course_id > 1 && !empty($record->mbz_filename);
    }

    public static function check(\stdClass $receipt): array {
        global $DB;
        require_once(__DIR__ . '/../metadata.php');

        $lock = \core\lock\lock_config::get_lock_factory('local_coursemigrator')->get_lock('archive-recovery-' . $receipt->id, 2);
        if (!$lock) {
            return ['state' => 'pending'];
        }
        try {
            $record = $DB->get_record('course_migrator_receiver', ['id' => $receipt->id]);
            if (!$record || !self::can_check($record)
                    || (int)$record->destination_course_id !== (int)$receipt->destination_course_id) {
                return ['state' => 'pending'];
            }
            $source = json_decode((string)$record->source_metadata_json, true);
            $manifest = self::retained_manifest($record);
            if ($manifest === null) {
                $DB->update_record('course_migrator_receiver', ['id' => $record->id,
                    'verification_status' => 'archive_required', 'verification_checked_at' => time(),
                    'verification_message' => get_string('recheckarchiverequired', 'local_coursemigrator')]);
                return ['state' => 'archive_required', 'source_counts' => $source];
            }
            $courseid = (int)$record->destination_course_id;
            $destination = coursemigrator_get_course_metadata($courseid);
            $comparison = coursemigrator_compare_metadata($courseid, is_array($source) ? $source : [], $destination, $manifest);
            $result = self::result($comparison);
            $DB->update_record('course_migrator_receiver', ['id' => $record->id] + $result);
            return [
                'state' => $result['verification_status'],
                'source_counts' => $source,
                'comparison' => $comparison,
                'archive_course_files' => $manifest['total'],
            ];
        } finally {
            $lock->release();
        }
    }

    /** Prepare the report result for both initial verification and subsequent rechecks. */
    public static function result(array $comparison): array {
        $problems = $comparison['course_files']['problems'];
        foreach ($comparison as $metric => $count) {
            if (!$count['match'] && $metric !== 'course_files') {
                $problems[] = $metric . ' (' . ($count['source'] ?? '?') . ' → ' . ($count['destination'] ?? '?') . ')';
            }
        }
        $passed = !in_array(false, array_column($comparison, 'match'), true);
        $warnings = $comparison['course_files']['warnings'];
        $message = $passed
            ? get_string('recheckpassed', 'local_coursemigrator', $comparison['course_files']['source'])
            : get_string('recheckfailed', 'local_coursemigrator', implode('; ', array_slice($problems, 0, 3)));
        if ($warnings) {
            $message .= ' ' . get_string('recheckwarnings', 'local_coursemigrator', implode(' ', array_slice($warnings, 0, 3)));
        }
        return [
            'verification_status' => $passed ? 'verified' : 'unverified',
            'verification_message' => $message,
            'verification_checked_at' => time(),
        ];
    }

    private static function retained_manifest(\stdClass $record): ?array {
        global $DB;

        $path = archive::retained_path($record);
        if ($path === null) {
            return null;
        }
        $manifest = json_decode((string)$record->archive_file_manifest, true);
        if (is_array($manifest)) {
            return $manifest;
        }
        try {
            $submitted = $record->submitted_filename ?? (empty($record->sftp_transfer_key) ? $record->mbz_filename : '');
            $manifest = archive::inspect($path, $record, $submitted);
            $DB->update_record('course_migrator_receiver', [
                'id' => $record->id,
                'archive_course_files' => $manifest['total'],
                'archive_file_manifest' => json_encode($manifest, JSON_THROW_ON_ERROR),
            ]);
            return $manifest;
        } catch (\Throwable $e) {
            error_log('Course Archival could not validate the archive for receipt ' . $record->id . ': ' . $e->getMessage());
            return null;
        }
    }
}
