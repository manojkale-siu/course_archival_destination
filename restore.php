<?php

require_once(__DIR__ . '/../../config.php');
\local_coursemigrator\admin_access::require_site_admin();
require_sesskey();
require_capability('moodle/course:create', context_system::instance());

require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');
$id = required_param('id', PARAM_INT);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

$logs = [];
$controller = null;
$backuppath = '';
$migration = null;
$newcourseid = 0;

function coursemigrator_json_response(
    bool $success,
    string $message,
    array $extra = []
): void {
    echo json_encode(
        array_merge([
            'success' => $success,
            'message' => $message,
        ], $extra),
        JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
    );
    exit;
}

function coursemigrator_restore_get_category(
    string $name,
    int $parentid
): stdClass {
    global $DB;

    $category = $DB->get_record(
        'course_categories',
        ['name' => $name, 'parent' => $parentid],
        '*',
        IGNORE_MULTIPLE
    );

    if ($category) {
        return $category;
    }

    $created = core_course_category::create((object)[
        'name' => $name,
        'parent' => $parentid,
        'visible' => 1,
    ]);

    return $DB->get_record(
        'course_categories',
        ['id' => $created->id],
        '*',
        MUST_EXIST
    );
}

function coursemigrator_restore_update(
    int $id,
    string $status,
    string $message,
    array $logs,
    int $courseid = 0
): void {
    global $DB;

    $record = $DB->get_record(
        'course_migrator_receiver',
        ['id' => $id],
        '*',
        MUST_EXIST
    );

    $record->restore_status = $status;
    $record->restore_message = $message;
    $record->restore_logs = json_encode(
        $logs,
        JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
    );
    $record->updated_at = time();

    if ($courseid > 0) {
        $course = $DB->get_record(
            'course',
            ['id' => $courseid],
            'id,fullname,shortname',
            MUST_EXIST
        );

        $record->destination_course_id = $course->id;
        $record->destination_course_fullname = $course->fullname;
        $record->destination_course_shortname = $course->shortname;
    }

    $DB->update_record('course_migrator_receiver', $record);
}

try {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        http_response_code(405);
        coursemigrator_json_response(false, 'Restoring a course requires POST.');
    }
    $factory = \core\lock\lock_config::get_lock_factory('local_coursemigrator');
    $receiptlock = $factory->get_lock('restore-receipt-' . $id, 2);
    if (!$receiptlock) {
        coursemigrator_json_response(false, 'This restore receipt is already being processed.');
    }
    register_shutdown_function(static function () use ($receiptlock): void {
        $receiptlock->release();
    });
    $receipt = $DB->get_record(
        'course_migrator_receiver',
        ['id' => $id],
        '*',
        MUST_EXIST
    );
    $shortname = trim((string)$receipt->source_course_shortname);
    if ($shortname === '') {
        throw new moodle_exception('Source course shortname is missing.');
    }
    $shortnamelock = $factory->get_lock('shortname:' . hash('sha256', \core_text::strtolower($shortname)), 2);
    if (!$shortnamelock) {
        coursemigrator_json_response(false, 'Another restore is running for this course. Check the report again when it finishes.');
    }
    register_shutdown_function(static function () use ($shortnamelock): void {
        $shortnamelock->release();
    });
    $receipt = $DB->get_record('course_migrator_receiver', ['id' => $id], '*', MUST_EXIST);
    if ($shortname !== trim((string)$receipt->source_course_shortname)) {
        coursemigrator_json_response(false, 'The course shortname changed. Refresh the report and retry.');
    }
    $linked = !empty($receipt->destination_course_id)
        ? $DB->get_record('course', ['id' => $receipt->destination_course_id], 'id,fullname') : false;
    if ($linked && $receipt->restore_status === 'success') {
        coursemigrator_json_response(true, 'Course already exists.', [
            'courseid' => (int)$linked->id,
            'courseurl' => (new moodle_url('/course/view.php', ['id' => $linked->id]))->out(false),
            'alreadyexists' => true,
        ]);
    }
    if ($linked || $DB->record_exists('course', ['shortname' => $shortname])) {
        coursemigrator_json_response(false, 'An existing Destination course needs review before this restore can be retried.');
    }
    $migration = $receipt;

    $institute = trim((string)$migration->institute);
    $program = trim((string)$migration->program);
    $batch = trim((string)$migration->batch);
    $semester = trim((string)$migration->semester);
    $specialization = trim((string)$migration->specialization);

    $filename = clean_filename(
        basename((string)$migration->mbz_filename)
    );

    if (
        $institute === '' ||
        $program === '' ||
        $filename === '' ||
        strtolower(pathinfo($filename, PATHINFO_EXTENSION)) !== 'mbz'
    ) {
        throw new moodle_exception(
            'Invalid migration hierarchy or MBZ filename.'
        );
    }

    // Use the same archive layout as the receiver.
    $directory = \local_coursemigrator\archive::directory($institute, $program, $batch, $semester, $specialization);
    $filepath = $directory . DIRECTORY_SEPARATOR . $filename;

    if (!is_file($filepath) || !is_readable($filepath)) {
        throw new moodle_exception(
            'MBZ file not found or not readable on the server.'
        );
    }

    $backupid = restore_controller::get_tempdir_name(SITEID, $USER->id);
    $backuppath = \local_coursemigrator\archive::extract_for_course($filepath, $backupid,
        (int)$migration->source_course_id, (string)$migration->source_moodle_url);
    $logs[] = 'MBZ extracted and source course ID confirmed.';
    $manifest = \local_coursemigrator\file_manifest::read($backuppath);

    // Find or create the hierarchy.
    $category = coursemigrator_restore_get_category($institute, 0);
    $category = coursemigrator_restore_get_category(
        $program,
        (int)$category->id
    );

    foreach ([$batch, $semester, $specialization] as $level) {
        if ($level !== '') {
            $category = coursemigrator_restore_get_category(
                $level,
                (int)$category->id
            );
        }
    }

    // Create the destination course.
    $newcourseid = restore_dbops::create_new_course(
        $migration->source_course_fullname,
        $shortname,
        (int)$category->id
    );

    // Restore the course using Moodle's restore API.
    $controller = new restore_controller(
        $backupid,
        $newcourseid,
        backup::INTERACTIVE_NO,
        backup::MODE_GENERAL,
        (int)get_admin()->id,
        backup::TARGET_NEW_COURSE
    );

    $plan = $controller->get_plan();

    if ($plan->setting_exists('users')) {
        $plan->get_setting('users')->set_value(true);
    }

    if ($plan->setting_exists('role_assignments')) {
        $plan->get_setting('role_assignments')->set_value(true);
    }

    // Keep the existing receiver's enrolment policy.
    if ($plan->setting_exists('enrolments')) {
        $plan->get_setting('enrolments')->set_value(backup::ENROL_NEVER);
    }

    $controller->execute_precheck();
    $controller->execute_plan();
    $controller->destroy();
    $controller = null;

    // Verify that the course exists after restore.
    $course = $DB->get_record(
        'course',
        ['id' => $newcourseid],
        'id,fullname,shortname',
        MUST_EXIST
    );

    $logs[] = 'Course restored successfully.';
    $logs[] = 'Destination course ID: ' . $course->id;

    coursemigrator_restore_update(
        $id,
        'success',
        'Course restored successfully.',
        $logs,
        (int)$course->id
    );
    $DB->update_record('course_migrator_receiver', [
        'id' => $id,
        'archive_course_files' => $manifest['total'],
        'archive_file_manifest' => json_encode($manifest, JSON_THROW_ON_ERROR),
        'verification_status' => 'pending',
        'verification_message' => null,
        'verification_checked_at' => 0,
    ]);

    if ($backuppath !== '' && is_dir($backuppath)) {
        fulldelete($backuppath);
    }

    coursemigrator_json_response(true, 'Course restored successfully.', [
        'courseid' => (int)$course->id,
        'coursename' => $course->fullname,
        'courseurl' => (new moodle_url(
            '/course/view.php',
            ['id' => $course->id]
        ))->out(false),
    ]);
    
    //  {
    //     echo "Working till here 2nd...";
    //     exit;
    // }

} catch (Throwable $e) {
    if ($controller !== null) {
        try {
            $controller->destroy();
        } catch (Throwable $ignored) {
            // Preserve the original exception.
        }
    }

    if ($backuppath !== '' && is_dir($backuppath)) {
        fulldelete($backuppath);
    }

    $message = $e->getMessage();
    $logs[] = 'ERROR: ' . $message;

    if ($migration !== null) {
        try {
            coursemigrator_restore_update(
                $id,
                'failed',
                $message,
                $logs,
                $newcourseid
            );
        } catch (Throwable $ignored) {
            // Preserve the original exception.
        }
    }

    debugging(
        'Course Migrator restore error: ' . $message,
        DEBUG_DEVELOPER
    );

    coursemigrator_json_response(false, $message);
}
