<?php

namespace local_coursemigrator;

defined('MOODLE_INTERNAL') || die();

/** Aggregates Destination receipts and the MBZ files they reference. */
final class dashboard_summary {
    public static function collect(): array {
        global $DB;

        $institutes = [];
        $courseids = [];
        $sources = [];
        $archives = [];
        $successfularchives = [];
        $outcomes = ['restored' => 0, 'pending' => 0, 'review' => 0];
        $records = $DB->get_recordset_sql(
            'SELECT r.id, r.source_moodle_url, r.source_course_id, r.institute, r.program, r.batch, r.semester,
                    r.specialization, r.restore_status, r.mbz_filename, c.id AS existing_course_id
               FROM {course_migrator_receiver} r
          LEFT JOIN {course} c ON c.id = r.destination_course_id
           ORDER BY r.id DESC'
        );
        try {
            foreach ($records as $record) {
                $name = (string)$record->institute;
                $institutes[$name] ??= ['name' => $name, 'courses' => [], 'restored' => 0, 'pending' => 0, 'review' => 0];
                $restored = $record->restore_status === 'success' && (int)$record->existing_course_id > 1;
                if ($restored) {
                    $courseid = (int)$record->existing_course_id;
                    $courseids[$courseid] = true;
                    $institutes[$name]['courses'][$courseid] = true;
                }

                // Older attempts do not change the current status of a source course.
                $source = rtrim($record->source_moodle_url, '/') . ':' . $record->source_course_id;
                if (!isset($sources[$source])) {
                    $sources[$source] = true;
                    $state = $restored ? 'restored' : ($record->restore_status === 'pending' ? 'pending' : 'review');
                    $outcomes[$state]++;
                    $institutes[$name][$state]++;
                }

                $filename = (string)$record->mbz_filename;
                if ($filename === '' || basename($filename) !== $filename || strtolower(pathinfo($filename, PATHINFO_EXTENSION)) !== 'mbz') {
                    continue;
                }
                $directory = archive::directory($name, (string)$record->program, (string)$record->batch,
                    (string)$record->semester, (string)$record->specialization);
                $path = $directory . DIRECTORY_SEPARATOR . $filename;
                if (!array_key_exists($path, $archives)) {
                    $archives[$path] = is_file($path) && !is_link($path) ? max(0, (int)@filesize($path)) : 0;
                }
                if ($record->restore_status === 'success') {
                    $successfularchives[$path] = $archives[$path];
                }
            }
        } finally {
            $records->close();
        }

        $complete = 0;
        foreach ($institutes as &$institute) {
            $institute['courses'] = count($institute['courses']);
            $institute['complete'] = $institute['name'] !== '' && $institute['restored'] > 0
                && $institute['pending'] === 0 && $institute['review'] === 0;
            $complete += (int)$institute['complete'];
        }
        unset($institute);
        usort($institutes, static function (array $left, array $right): int {
            return ($right['courses'] <=> $left['courses']) ?: strcasecmp($left['name'], $right['name']);
        });

        return [
            'institutes' => $institutes,
            'institutecount' => count(array_filter($institutes, static fn(array $row): bool => $row['name'] !== '')),
            'completecount' => $complete,
            'coursecount' => count($courseids),
            'outcomes' => $outcomes,
            'archivecount' => count(array_filter($archives)),
            'storagebytes' => array_sum($archives),
            'archivedbytes' => array_sum($successfularchives),
            'unavailablearchives' => count($archives) - count(array_filter($archives)),
        ];
    }
}
