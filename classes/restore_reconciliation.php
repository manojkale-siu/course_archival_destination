<?php
// Match a new Origin backup to an existing, independently identified restore.

namespace local_coursemigrator;

defined('MOODLE_INTERNAL') || die();

final class restore_reconciliation {
    public static function key(array $source, int $migrationid, string $filename, string $transferid): string {
        return hash('sha256', json_encode([
            $source['source_moodle_url'], $source['source_course_id'], $migrationid, $filename, $transferid,
        ], JSON_THROW_ON_ERROR));
    }

    public static function valid_hierarchy($hierarchy): bool {
        return is_array($hierarchy) && array_keys($hierarchy) === range(0, 4)
            && count(array_filter($hierarchy, 'is_string')) === 5 && $hierarchy[0] !== '' && $hierarchy[1] !== '';
    }

    public static function matches_course(\stdClass $course, string $shortname, $hierarchy): bool {
        global $DB;
        if ($shortname === '' || $course->shortname !== $shortname || !self::valid_hierarchy($hierarchy)) {
            return false;
        }
        $categoryid = (int)$course->category;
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

    /** Require a unique course, a successful receipt from the same source, and compatible saved counts. */
    public static function find(array $source, string $shortname, $hierarchy, int $expectedid, $counts,
            string $filename = '', string $transferid = ''): ?array {
        global $DB;
        if (!is_array($counts)) {
            return null;
        }
        if ($expectedid > SITEID) {
            $linked = self::find_linked($source, $expectedid, $counts, $filename, $transferid);
            if ($linked !== null) {
                return $linked;
            }
        }
        if ($shortname === '' || !self::valid_hierarchy($hierarchy)) {
            return null;
        }
        $courses = $DB->get_records('course', ['shortname' => $shortname], 'id ASC',
            'id,fullname,shortname,category', 0, 2);
        $course = reset($courses);
        if (count($courses) !== 1 || (int)$course->id <= SITEID || ($expectedid > 0 && (int)$course->id !== $expectedid)
                || !self::matches_course($course, $shortname, $hierarchy)) {
            return null;
        }
        $receipts = $DB->get_records('course_migrator_receiver', [
            'destination_course_id' => $course->id, 'restore_status' => 'success', 'reconciled_backup_key' => null,
        ], 'id DESC');
        $match = null;
        foreach ($receipts as $receipt) {
            // An existing link belonging to another source makes the course unsafe to claim.
            if ($receipt->source_moodle_url !== $source['source_moodle_url']
                    || (int)$receipt->source_course_id !== $source['source_course_id']) {
                return null;
            }
            $saved = json_decode((string)$receipt->source_metadata_json, true);
            if ($match === null && self::compatible_counts($counts, $saved)) {
                $match = $receipt;
            }
        }
        return $match ? [$match, $course] : null;
    }

    /** Confirm an existing Origin link using the exact backup identity, even after a course was moved or renamed. */
    public static function find_linked(array $source, int $destinationid, array $counts, string $filename,
            string $transferid): ?array {
        global $DB;
        if ($destinationid <= SITEID || ($filename === '' && $transferid === '')) {
            return null;
        }
        $match = null;
        foreach (self::exact_receipts($source, $filename, $transferid, true) as $receipt) {
            if ((int)$receipt->destination_course_id !== $destinationid) {
                return null;
            }
            $saved = json_decode((string)$receipt->source_metadata_json, true);
            if ($match === null && self::compatible_counts($counts, $saved)) {
                $match = $receipt;
            }
        }
        if (!$match) {
            return null;
        }
        foreach ($DB->get_records('course_migrator_receiver', [
            'destination_course_id' => $destinationid, 'restore_status' => 'success',
        ], 'id ASC', 'id,source_moodle_url,source_course_id') as $receipt) {
            if ($receipt->source_moodle_url !== $source['source_moodle_url']
                    || (int)$receipt->source_course_id !== $source['source_course_id']) {
                return null;
            }
        }
        $course = $DB->get_record('course', ['id' => $destinationid], 'id,fullname,shortname,category');
        return $course ? [$match, $course] : null;
    }

    /** Use the original transfer ID or submitted filename to locate legacy and current restore receipts. */
    public static function exact_receipts(array $source, string $filename, string $transferid, bool $successfulonly = false,
            int $limit = 0): array {
        global $DB;
        $where = 'source_moodle_url = :source_moodle_url AND source_course_id = :source_course_id AND reconciled_backup_key IS NULL';
        $params = $source;
        if ($transferid !== '') {
            $where .= ' AND sftp_transfer_key = :transferkey';
            $params['transferkey'] = hash('sha256', $source['source_moodle_url'] . ':' . $transferid);
        } else {
            $where .= ' AND sftp_transfer_key IS NULL'
                . ' AND (submitted_filename = :submitted OR (submitted_filename IS NULL AND mbz_filename = :legacy))';
            $params += ['submitted' => $filename, 'legacy' => $filename];
        }
        if ($successfulonly) {
            $where .= ' AND restore_status = :success';
            $params['success'] = 'success';
        }
        return $DB->get_records_select('course_migrator_receiver', $where, $params, 'id DESC', '*', 0, $limit);
    }

    /** Historical raw inventory counts can differ. The current MBZ supplies the file baseline. */
    private static function compatible_counts(array $counts, $saved): bool {
        foreach (COURSEMIGRATOR_COURSE_METRICS as $key) {
            $current = filter_var($counts[$key] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
            if ($current === false || ($key !== 'course_files'
                    && $current !== filter_var($saved[$key] ?? null, FILTER_VALIDATE_INT))) {
                return false;
            }
        }
        return true;
    }
}
