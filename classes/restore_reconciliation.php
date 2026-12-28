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
    public static function find(array $source, string $shortname, $hierarchy, int $expectedid, $counts): ?array {
        global $DB;
        if ($shortname === '' || !self::valid_hierarchy($hierarchy) || !is_array($counts)) {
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
