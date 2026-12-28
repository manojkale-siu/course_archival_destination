<?php
// metadata.php
// Destination-side metadata collection for Course Migrator.
// Include this file from receive.php after a course has been restored.

defined('MOODLE_INTERNAL') || die();

const COURSEMIGRATOR_COURSE_METRICS = ['enrolled_users', 'course_files', 'activities',
    'attendance_activities', 'attendance_sessions', 'feedback_activities'];

/** Use the same policy on initial restores and cron rechecks. */
function coursemigrator_compare_metadata(int $courseid, array $source, array $destination, array $manifest): array {
    $inventory = filter_var($source['course_files'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
    $files = \local_coursemigrator\file_verification::compare(
        $manifest, $courseid, $inventory === false ? null : $inventory, $destination['course_files']
    );
    $comparison = [];
    foreach (COURSEMIGRATOR_COURSE_METRICS as $key) {
        if ($key === 'course_files') {
            $comparison[$key] = $files;
            continue;
        }
        $expected = filter_var($source[$key] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        $actual = filter_var($destination[$key] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        $comparison[$key] = [
            'source' => $expected === false ? null : $expected,
            'destination' => $actual === false ? null : $actual,
            'match' => $expected !== false && $expected === $actual,
        ];
    }
    return $comparison;
}

/**
 * Collect metadata counts for a restored destination course.
 *
 * The returned keys must remain consistent with the origin metadata.
 *
 * @param int $courseid Destination Moodle course ID.
 * @return array<string, int> Metadata counts.
 * @throws dml_exception If a required database query fails.
 */
function coursemigrator_get_course_metadata(int $courseid): array {
    global $DB;

    // Confirm that the destination course exists.
    $course = $DB->get_record(
        'course',
        ['id' => $courseid],
        'id',
        IGNORE_MISSING
    );

    if (!$course || $courseid <= SITEID) {
        throw new invalid_parameter_exception(
            'Invalid destination course ID for metadata collection.'
        );
    }

    $context = context_course::instance($courseid);

    // 1. Active enrolled users, excluding deleted and guest users.
    $guestid = (int)$DB->get_field(
        'user',
        'id',
        ['username' => 'guest']
    );

    $enrolledusers = (int)$DB->count_records_sql(
        "SELECT COUNT(DISTINCT ue.userid)
           FROM {user_enrolments} ue
           JOIN {enrol} e ON e.id = ue.enrolid
           JOIN {user} u ON u.id = ue.userid
          WHERE e.courseid = :courseid
            AND e.status = 0
            AND ue.status = 0
            AND u.deleted = 0
            AND u.id <> :guestid",
        [
            'courseid' => $courseid,
            'guestid' => $guestid,
        ]
    );

    // 2. File records in the course context and all descendant contexts.
    // Exclude directory placeholder records (filename = '.').

$coursefiles = (int)$DB->count_records_sql(
    "SELECT COUNT(f.id)
       FROM {files} f
       JOIN {context} ctx ON ctx.id = f.contextid
      WHERE (
                ctx.id = :contextid
                OR ctx.path LIKE :contextpath
            )
        AND f.filename <> :directory
        AND NOT (
            f.component = :editpdfcomponent
            AND f.filearea IN (:combined, :pages, :partial)
        )
        AND NOT (
            f.component = :backupcomponent
            AND f.filearea = :backuparea
        )",
    [
        'contextid' => $context->id,
        'contextpath' => $context->path . '/%',
        'directory' => '.',
        'editpdfcomponent' => 'assignfeedback_editpdf',
        'combined' => 'combined',
        'pages' => 'pages',
        'partial' => 'partial',
        'backupcomponent' => 'backup',
        'backuparea' => 'course',
    ]
);   
 

    // 3. Activities excluding modules being deleted.
    $activities = (int)$DB->count_records_sql(
        "SELECT COUNT(id)
           FROM {course_modules}
          WHERE course = :courseid
            AND module <> 0
            AND deletioninprogress = 0",
        ['courseid' => $courseid]
    );

    // 4. Attendance activities and sessions.
    $attendanceactivities = 0;
    $attendancesessions = 0;

    if ($DB->get_manager()->table_exists(
        new xmldb_table('attendance')
    )) {
        $attendanceactivities = (int)$DB->count_records(
            'attendance',
            ['course' => $courseid]
        );

        $attendancesessions = (int)$DB->count_records_sql(
            "SELECT COUNT(ats.id)
               FROM {attendance_sessions} ats
               JOIN {attendance} a ON a.id = ats.attendanceid
              WHERE a.course = :courseid",
            ['courseid' => $courseid]
        );
    }

    // 5. Feedback activities only. Responses are intentionally excluded.
    $feedbackactivities = 0;

    if ($DB->get_manager()->table_exists(
        new xmldb_table('feedback')
    )) {
        $feedbackactivities = (int)$DB->count_records(
            'feedback',
            ['course' => $courseid]
        );
    }

    return [
        'enrolled_users' => max(0, $enrolledusers),
        'course_files' => max(0, $coursefiles),
        'activities' => max(0, $activities),
        'attendance_activities' => max(0, $attendanceactivities),
        'attendance_sessions' => max(0, $attendancesessions),
        'feedback_activities' => max(0, $feedbackactivities),
    ];
}
