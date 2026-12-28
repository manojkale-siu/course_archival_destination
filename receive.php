<?php
// destination receive.php 

require_once(__DIR__ . '/../../config.php');
require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');
require_once(__DIR__ . '/metadata.php');

header('Content-Type: application/json');

// =========================================================
// Helper: Return JSON and stop execution.
// =========================================================

function coursemigrator_response($success, $message, $data = []) {

    echo json_encode([
        'success' => $success,
        'message' => $message,
        'data' => $data
    ]);

    exit;
}


// =========================================================
// Helper: Convert hierarchy name to safe folder name.
// =========================================================


// =========================================================
// Authentication
// =========================================================

$headers = function_exists('getallheaders') ? getallheaders() : [];

$token = '';

if (isset($_SERVER['HTTP_X_COURSE_MIGRATOR_TOKEN'])) {

    $token = $_SERVER['HTTP_X_COURSE_MIGRATOR_TOKEN'];

} else if (isset($headers['X-Course-Migrator-Token'])) {

    $token = $headers['X-Course-Migrator-Token'];

} else if (isset($headers['HTTP_X_COURSE_MIGRATOR_TOKEN'])) {

    $token = $headers['HTTP_X_COURSE_MIGRATOR_TOKEN'];

} else if (isset($_POST['token'])) {

    $token = $_POST['token'];
}


$expected = \local_coursemigrator\receiver_token::configured();
if ($expected === '') {
    http_response_code(503);
    coursemigrator_response(false, 'Receiver authentication is unavailable. Check Destination plugin settings.');
}
if (!is_string($token) || !hash_equals($expected, $token)) {
    http_response_code(401);
    coursemigrator_response(false, 'Invalid authentication token.');
}

$rawmetadata = $_POST['metadata'] ?? '';
$metadata = is_string($rawmetadata) && $rawmetadata !== '' ? json_decode($rawmetadata, true) : null;
$usesftp = is_array($metadata) && array_key_exists('transfer', $metadata);
$transfer = $usesftp ? $metadata['transfer'] : null;
$mbz = null;

if ($usesftp) {
    $sourceurl = $metadata['source']['moodle_url'] ?? '';
    $sourceurl = is_string($sourceurl) ? rtrim(trim($sourceurl), '/') : '';
    if ($sourceurl === '') {
        http_response_code(400);
        coursemigrator_response(false, 'SFTP metadata must include the source Moodle URL.');
    }
    if (!is_array($transfer) || ($transfer['protocol'] ?? null) !== 'sftp' || isset($_FILES['mbz'])) {
        http_response_code(400);
        coursemigrator_response(false, 'Specify a valid SFTP transfer without a multipart MBZ.');
    }
} else {
    if (!isset($_FILES['mbz'])) {
        http_response_code(400);
        coursemigrator_response(false, 'MBZ file is missing.');
    }
    $mbz = $_FILES['mbz'];
    if ($mbz['error'] !== UPLOAD_ERR_OK) {
        http_response_code(400);
        coursemigrator_response(false, 'MBZ upload failed.', ['upload_error' => $mbz['error']]);
    }
}

if ($rawmetadata === '') {
    http_response_code(400);
    coursemigrator_response(false, 'Metadata JSON is missing.');
}
if (!is_array($metadata)) {
    http_response_code(400);
    coursemigrator_response(false, 'Invalid metadata JSON.');
}

// =========================================================
// Validate hierarchy
// =========================================================

$hierarchy = $metadata['hierarchy'] ?? [];

$institute = trim($hierarchy['institute'] ?? '');
$program = trim($hierarchy['program'] ?? '');
$batch = trim($hierarchy['batch'] ?? '');
$semester = trim($hierarchy['semester'] ?? '');
$specialization = trim($hierarchy['specialization'] ?? '');


if ($institute === '') {

    coursemigrator_response(
        false,
        'Institute name is missing from metadata.'
    );
}

if ($program === '') {

    coursemigrator_response(
        false,
        'Program name is missing from metadata.'
    );
}

//commingting because i want the course to be visible from the other categories too
// if ($batch === '') {

//     coursemigrator_response(
//         false,
//         'Batch name is missing from metadata.'
//     );
// }

// if ($semester === '') {

//     coursemigrator_response(
//         false,
//         'Semester name is missing from metadata.'
//     );
// }


// =========================================================
// Validate course information
// =========================================================

$coursefullname = trim(
    $metadata['course']['fullname'] ?? ''
);

$courseshortname = trim(
    $metadata['course']['shortname'] ?? ''
);


if ($coursefullname === '') {

    coursemigrator_response(
        false,
        'Course fullname is missing from metadata.'
    );
}

if ($courseshortname === '') {

    coursemigrator_response(
        false,
        'Course shortname is missing from metadata.'
    );
}


// =========================================================
// Create receiver migration record
// =========================================================

$source_moodle_url = trim($metadata['source']['moodle_url'] ?? '');
$source_course_id = filter_var($metadata['source']['course_id'] ?? null, FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 2]]);
if ($source_course_id === false) {
    http_response_code(400);
    coursemigrator_response(false, 'Source course ID is missing or invalid.');
}

$submittedfilename = null;
if (!$usesftp) {
    $submittedfilename = clean_filename(basename($mbz['name']));
    if (strtolower(pathinfo($submittedfilename, PATHINFO_EXTENSION)) !== 'mbz'
            || \core_text::strlen($submittedfilename) > 255 || !is_uploaded_file($mbz['tmp_name'])) {
        http_response_code(400);
        coursemigrator_response(false, 'Invalid MBZ upload or filename.');
    }
}

// Extract the source metadata counts sent by the origin Moodle.
$sourcemetadata = $metadata['metadata_counts'] ?? null;

if (!is_array($sourcemetadata)) {
    http_response_code(400);
    coursemigrator_response(false,'Source metadata counts are missing or invalid.');
}

$sourcemetadatajson = null;

if (is_array($sourcemetadata)) {
    $sourcemetadatajson = json_encode(
        $sourcemetadata,
        JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
    );

    if ($sourcemetadatajson === false) {
        throw new coding_exception('Failed to encode source metadata JSON.');
    }
}

$sftpkey = null;
$sftprequesthash = null;
$stagedcopy = null;
if ($usesftp) {
    $transferid = $transfer['id'] ?? null;
    if (!is_string($transferid) || !preg_match('/\A[a-f0-9]{32}\z/', $transferid)) {
        http_response_code(400);
        coursemigrator_response(false, 'Invalid SFTP transfer ID.');
    }
    $sftpkey = hash('sha256', $sourceurl . ':' . $transferid);
    $sftprequesthash = hash('sha256', $rawmetadata);
    $factory = \core\lock\lock_config::get_lock_factory('local_coursemigrator');
    $lock = $factory->get_lock($sftpkey, 2);
    if (!$lock) {
        http_response_code(409);
        coursemigrator_response(false, 'This SFTP transfer is already being processed.');
    }
    register_shutdown_function(static function () use ($lock): void {
        $lock->release();
    });

    $existing = $DB->get_record('course_migrator_receiver', ['sftp_transfer_key' => $sftpkey]);
    if ($existing) {
        if ($existing->sftp_request_hash !== $sftprequesthash) {
            http_response_code(409);
            coursemigrator_response(false, 'This SFTP transfer ID already has different metadata.');
        }
        if (!empty($existing->sftp_response_json)) {
            if (!$DB->record_exists('course', ['id' => $existing->destination_course_id])) {
                http_response_code(409);
                coursemigrator_response(false, 'The course restored by this transfer no longer exists.');
            }
            echo $existing->sftp_response_json;
            exit;
        }
        http_response_code(409);
        coursemigrator_response(false, 'This SFTP transfer has a previous restore attempt. Check the Destination report.');
    }

    try {
        $stagedcopy = \local_coursemigrator\sftp_inbox::verified_copy('/data/temp', $transfer);
    } catch (InvalidArgumentException $e) {
        http_response_code(422);
        coursemigrator_response(false, $e->getMessage());
    } catch (RuntimeException $e) {
        http_response_code(500);
        coursemigrator_response(false, $e->getMessage());
    }
}

$migrationid = $DB->insert_record('course_migrator_receiver', [
    'source_moodle_url' => $source_moodle_url,
    'source_course_id' => $source_course_id,
    'source_course_fullname' => $coursefullname,
    'source_course_shortname' => $courseshortname,
    'institute' => $institute,
    'program' => $program,
    'batch' => $batch,
    'semester' => $semester,
    'specialization' => $specialization,
    'source_metadata_json' => $sourcemetadatajson,
    'submitted_filename' => $submittedfilename,
    'sftp_transfer_key' => $sftpkey,
    'sftp_request_hash' => $sftprequesthash,
    'restore_status' => 'pending',
    'created_at' => time(),
    'updated_at' => time(),
]);





// =========================================================
// Create external Course Migrator directory
// Outside moodledata and public_html.
// =========================================================

// $baseincomingdir = dirname($CFG->dirroot) . DIRECTORY_SEPARATOR . 'SIT_P';

// =========================================================
// Create external Course Migrator directory structure
// =========================================================

$incomingdir = \local_coursemigrator\archive::directory($institute, $program, $batch, $semester, $specialization);

// Create the complete directory structure.
if (!is_dir($incomingdir)) {
    if (!mkdir($incomingdir, 0755, true) && !is_dir($incomingdir)) {
        error_log(
            'Course Migrator: Failed to create directory: ' .
            $incomingdir
        );

        http_response_code(500);

        coursemigrator_response(
            false,
            'Failed to create Course Migrator directory structure.',
            [
                'directory' => $incomingdir,
                'reason' => 'Directory creation failed. Check parent directory permissions.'
            ]
        );
    }
}

// Verify that the complete destination is writable.
if (!is_writable($incomingdir)) {
    error_log(
        'Course Migrator: Directory is not writable: ' .
        $incomingdir
    );

    http_response_code(500);

    coursemigrator_response(
        false,
        'Course Migrator directory is not writable.',
        [
            'directory' => $incomingdir
        ]
    );
}






// ---------------------------------------------------------
// Create directory structure
// ---------------------------------------------------------

// if (!check_dir_exists($incomingdir, true, true)) {

//    http_response_code(500);

//    coursemigrator_response(false,'Failed to create Course Migrator directory structure.');
//}


// =========================================================
// Save MBZ
// =========================================================

$filename = $usesftp ? $sftpkey . '.mbz' : \local_coursemigrator\archive::https_filename($migrationid, $submittedfilename);
$filepath = $incomingdir . DIRECTORY_SEPARATOR . $filename;
try {
    \local_coursemigrator\archive::store($usesftp ? $stagedcopy : $mbz['tmp_name'], $filepath);
} catch (\RuntimeException $e) {
    $DB->update_record('course_migrator_receiver', [
        'id' => $migrationid,
        'restore_status' => 'failed',
        'restore_message' => $e->getMessage(),
        'updated_at' => time(),
    ]);
    http_response_code(500);
    coursemigrator_response(false, $e->getMessage());
}
if ($usesftp) {
    unlink($stagedcopy);
}

$DB->update_record('course_migrator_receiver', [
    'id' => $migrationid,
    'mbz_filename' => $filename,
    'updated_at' => time(),
]);


// =========================================================
// Save metadata JSON
// =========================================================

$metadatafile = $filepath . '.json';

$metadatajson = json_encode(
    $metadata,
    JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
);


if (file_put_contents(
    $metadatafile,
    $metadatajson
) === false) {

    @unlink($filepath);

    http_response_code(500);

    coursemigrator_response(
        false,
        'Failed to save metadata JSON.'
    );
}


// =========================================================
// Find/Create category helper
// =========================================================

function coursemigrator_get_or_create_category(
    $name,
    $parentid
) {

    global $DB;

    $category = $DB->get_record(
        'course_categories',
        [
            'name' => $name,
            'parent' => $parentid
        ],
        '*',
        IGNORE_MULTIPLE
    );

    if ($category) {
        return $category;
    }


    $categorydata = new stdClass();

    $categorydata->name = $name;
    $categorydata->parent = $parentid;
    $categorydata->visible = 1;


    $category = core_course_category::create(
        $categorydata
    );


    return $DB->get_record(
        'course_categories',
        ['id' => $category->id],
        '*',
        MUST_EXIST
    );
}


$logs = [];
$backuppath = '';

// =========================================================
// Create / Find hierarchy
// =========================================================

try {
    $backupid = restore_controller::get_tempdir_name(SITEID, $USER->id);
    $backuppath = \local_coursemigrator\archive::extract_for_course($filepath, $backupid, $source_course_id, $source_moodle_url);
    $logs[] = 'MBZ extracted and source course ID confirmed.';
    $archivefilecount = \local_coursemigrator\file_manifest::count($backuppath);


    // -----------------------------------------------------
    // Institute
    // -----------------------------------------------------

    $institute_category =
        coursemigrator_get_or_create_category(
            $institute,
            0
        );
        
    $logs[] = 'Institute ready: ' . $institute . ' (Category ID: ' . $institute_category->id . ')';


    // -----------------------------------------------------
    // Program
    // -----------------------------------------------------

    $program_category =
        coursemigrator_get_or_create_category(
            $program,
            $institute_category->id
        );
        
    $logs[] = 'Program ready: ' . $program . ' (Category ID: ' . $program_category->id . ')';
    
    $target_category = $program_category;

    // -----------------------------------------------------
    // Batch
    // -----------------------------------------------------

    if ($batch !== '') {
    
        $batch_category =
            coursemigrator_get_or_create_category(
                $batch,
                $program_category->id
            );
    
        $target_category = $batch_category;
    
        $logs[] = 'Batch ready: ' . $batch .
            ' (Category ID: ' . $batch_category->id . ')';
    
    } else {
    
        $logs[] = 'No batch provided. Course will be restored into Program category.';
    }


    // -----------------------------------------------------
    // Semester
    // -----------------------------------------------------

    if ($semester !== '') {
    
        $semester_category =
            coursemigrator_get_or_create_category(
                $semester,
                $target_category->id
            );
    
        $target_category = $semester_category;
    
        $logs[] = 'Semester ready: ' . $semester .
            ' (Category ID: ' . $semester_category->id . ')';
    
    } else {
    
        $logs[] = 'No semester provided. Course will be restored into the current target category.';
    }


    // -----------------------------------------------------
    // Specialization
    // -----------------------------------------------------


    if ($specialization !== '') {
    
        $specialization_category =
            coursemigrator_get_or_create_category(
                $specialization,
                $target_category->id
            );
    
        $target_category = $specialization_category;
    
        $logs[] = 'Specialization ready: ' . $specialization .
            ' (Category ID: ' . $specialization_category->id . ')';
    
    } else {
    
        $logs[] = 'No specialization provided. Course will be restored into the current target category.';
    }


    // =====================================================
    // Check for duplicate course shortname
    // =====================================================
    
    $shortnamelock = \core\lock\lock_config::get_lock_factory('local_coursemigrator')
        ->get_lock('shortname:' . hash('sha256', \core_text::strtolower($courseshortname)), 2);
    if (!$shortnamelock) {
        throw new RuntimeException('Another restore is processing this course shortname. Check Destination status before retrying.');
    }
    register_shutdown_function(static function () use ($shortnamelock): void {
        $shortnamelock->release();
    });
    $existingcourse = $DB->get_record(
        'course',
        ['shortname' => $courseshortname],
        'id,fullname,shortname'
    );
    
    if ($existingcourse) {
    
        $logs[] = 'Duplicate course detected.';
        $logs[] = 'Course shortname already exists: ' . $courseshortname;
        $logs[] = 'Existing destination course ID: ' . $existingcourse->id;
        $logs[] = 'Existing destination course fullname: ' . $existingcourse->fullname;
    
        throw new moodle_exception(
            'A course with the shortname "' . $courseshortname .
            '" already exists on the destination. ' .
            'Existing course ID: ' . $existingcourse->id .
            '. Course restore was stopped to prevent duplicate course creation.'
        );
    }


    // =====================================================
    // Create new destination course
    // =====================================================

    $newcourseid = restore_dbops::create_new_course(
        $coursefullname,
        $courseshortname,
        $target_category->id
    );
    
    $logs[] = 'Destination course created. Course ID: ' . $newcourseid;


    // =====================================================
    // Restore MBZ
    // =====================================================

    $restorecontroller = new restore_controller(
        $backupid,
        $newcourseid,
        backup::INTERACTIVE_NO,
        backup::MODE_GENERAL,
        get_admin()->id,
        backup::TARGET_NEW_COURSE
    );
    
    // Configure restore settings.
    $restoreplan = $restorecontroller->get_plan();
    if ($usesftp && $restoreplan->setting_exists('course_shortname')) {
        $restoreplan->get_setting('course_shortname')->set_value($courseshortname);
    }
    
    if ($restoreplan->setting_exists('users')) {
        $restoreplan->get_setting('users')->set_value(true);
    }

    if ($restoreplan->setting_exists('role_assignments')) {
        $restoreplan->get_setting('role_assignments')->set_value(true);
    }

    if ($restoreplan->setting_exists('enrolments')) {
        $restoreplan->get_setting('enrolments')->set_value(
            backup::ENROL_NEVER
        );
    }
    
    $logs[] = 'Restore users setting before precheck: ' . ($restoreplan->get_setting('users')->get_value() ? 'YES' : 'NO');

    $logs[] = 'Restore role assignments setting before precheck: ' . ($restoreplan->get_setting('role_assignments')->get_value() ? 'YES' : 'NO');
    
    $logs[] = 'Restore enrolments setting before precheck: ' . $restoreplan->get_setting('enrolments')->get_value();


    // -----------------------------------------------------
    // Precheck
    // -----------------------------------------------------

    // if (!$restorecontroller->execute_precheck()) {

    //     $precheck = $restorecontroller->get_precheck_results();

    //     $restorecontroller->destroy();

    //     throw new moodle_exception(
    //         'Restore precheck failed: ' .
    //         json_encode($precheck)
    //     );
    // }
    
    try {

        if (!$restorecontroller->execute_precheck()) {
    
            $precheck = $restorecontroller->get_precheck_results();
    
            $logs[] = 'Restore precheck returned false.';
            $logs[] = 'Precheck results: ' . json_encode($precheck);
    
            throw new moodle_exception(
                'Restore precheck failed: ' .
                json_encode($precheck)
            );
        }
    
    } catch (Throwable $e) {
    
        $logs[] = 'Restore precheck exception: ' . $e->getMessage();
    
        throw $e;
    }
    
    
    
    $logs[] = 'Restore users setting after precheck: ' . ($restoreplan->get_setting('users')->get_value() ? 'YES' : 'NO');

    $logs[] = 'Restore role assignments setting after precheck: ' . ($restoreplan->get_setting('role_assignments')->get_value() ? 'YES' : 'NO');
    
    $logs[] = 'Restore enrolments setting after precheck: ' . $restoreplan->get_setting('enrolments')->get_value();


    // -----------------------------------------------------
    // Execute restore
    // -----------------------------------------------------
    
    
    $logs[] = 'Starting Moodle course restore.';
    $logs[] = 'Restore target category ID: ' . $target_category->id;
    $logs[] = 'Restore mode: MODE_GENERAL.';
    $logs[] = 'Restore users and enrolments according to configured restore settings.';
    
    $restorecontroller->execute_plan();


    // Check actual users enrolled after restore.
    $context = context_course::instance($newcourseid);
    
    $enrolledusers = get_enrolled_users($context);
    
    $logs[] = 'Users enrolled after restore: ' . count($enrolledusers);
    
    if (count($enrolledusers) > 0) {
        $logs[] = 'User enrolment restore appears successful.';
    } else {
        $logs[] = 'WARNING: No users are enrolled in the destination course.';
    }
    
    // =====================================================
    // Verify destination course
    // =====================================================
    
    $destination_course = $DB->get_record(
        'course',
        [
            'id' => $newcourseid
        ],
        'id,fullname,shortname',
        IGNORE_MISSING
    );
    
    if (!$destination_course) {
        throw new moodle_exception(
            'Destination course verification failed: restored course does not exist.'
        );
    }
    
    $logs[] = 'Destination course verification successful.';
    $logs[] = 'Destination course ID: ' . $destination_course->id;
    
    
    // =====================================================
    // Collect destination metadata and save both JSON values
    // =====================================================
    
    $destinationmetadata = coursemigrator_get_course_metadata(
        (int)$destination_course->id
    );
    
    $destinationmetadatajson = json_encode(
        $destinationmetadata,
        JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
    );
    
    if ($destinationmetadatajson === false) {
        throw new coding_exception('Failed to encode destination metadata JSON.');
    }
    
    // Save both source and destination metadata JSON.
    $DB->update_record('course_migrator_receiver', [
        'id' => $migrationid,
        'source_metadata_json' => $sourcemetadatajson,
        'destination_metadata_json' => $destinationmetadatajson,
        'updated_at' => time(),
    ]);
    
    $logs[] = 'Source metadata JSON saved.';
    $logs[] = 'Destination metadata JSON collected and saved.';
    
    
    {
        
        // =====================================================
        // Compare source and destination metadata
        // =====================================================
    
        // Read both JSON values back from the database.
        $savedmetadata = $DB->get_record(
            'course_migrator_receiver',
            ['id' => $migrationid],
            'source_metadata_json, destination_metadata_json',
            MUST_EXIST
        );
    
        $sourcecounts = json_decode(
            $savedmetadata->source_metadata_json,
            true
        );
    
        $destinationcounts = json_decode(
            $savedmetadata->destination_metadata_json,
            true
        );
    
        if (
            !is_array($sourcecounts) ||
            !is_array($destinationcounts) ||
            json_last_error() !== JSON_ERROR_NONE
        ) {
            throw new moodle_exception(
                'Metadata verification failed: source or destination JSON is invalid.'
            );
        }
        $sourcecounts['course_files'] = $archivefilecount;
    
        $metadatacomparison = [];
        $metadataverification = true;
    
        foreach (COURSEMIGRATOR_COURSE_METRICS as $key) {
            // Missing or non-numeric counts must not be treated as zero.
            if (
                !array_key_exists($key, $sourcecounts) ||
                !array_key_exists($key, $destinationcounts) ||
                !is_numeric($sourcecounts[$key]) ||
                !is_numeric($destinationcounts[$key])
            ) {
                $metadataverification = false;
    
                $metadatacomparison[$key] = [
                    'source' => $sourcecounts[$key] ?? null,
                    'destination' => $destinationcounts[$key] ?? null,
                    'match' => false,
                    'message' => 'Missing or invalid metadata count.',
                ];
    
                $logs[] = "Metadata mismatch: {$key} is missing or invalid.";
    
                continue;
            }
    
            $sourcevalue = (int)$sourcecounts[$key];
            $destinationvalue = (int)$destinationcounts[$key];
            $matches = ($sourcevalue === $destinationvalue);
    
            $metadatacomparison[$key] = [
                'source' => $sourcevalue,
                'destination' => $destinationvalue,
                'match' => $matches,
                'message' => $matches
                    ? 'Count matches.'
                    : 'Count mismatch.',
            ];
    
            if (!$matches) {
                $metadataverification = false;
    
                $logs[] = "Metadata mismatch: {$key}. Source: {$sourcevalue}, Destination: {$destinationvalue}.";
            } else {
                $logs[] = "Metadata matched: {$key} = {$sourcevalue}.";
            }
        }
    
        $logs[] = $metadataverification
            ? 'Metadata verification successful: all six counts match.'
            : 'Metadata verification failed: one or more counts do not match.';

    }
    

    $restorecontroller->destroy();

    // =====================================================
    // Success
    // =====================================================
    
    $DB->update_record('course_migrator_receiver', [
        'id' => $migrationid,
    
        'destination_course_id' => $newcourseid,
        'destination_course_fullname' => $coursefullname,
        'destination_course_shortname' => $destination_course->shortname,
    
        'mbz_filename' => $filename,
        'archive_course_files' => $archivefilecount,
    
        'restore_status' => 'success',
        'restore_message' => 'Course restored successfully.',
        'restore_logs' => json_encode($logs, JSON_UNESCAPED_SLASHES),
    
        'updated_at' => time(),
    ]);
    
    

    $responsemessage = $metadataverification
            ? 'Course restored successfully and all metadata counts match.'
            : 'Course restored, but metadata verification failed. Origin cleanup must not proceed.';
    $responsedata = [
        'logs' => $logs,

        'courseid' => $newcourseid,

        'course' => [
            'fullname' => $coursefullname,
            'shortname' => $courseshortname
        ],

        'verification' => [
            'success' => $metadataverification,
            'restore_completed' => true,
            'course_exists' => true,
            'courseid' => $destination_course->id,
            'metadata_verification' => [
                'success' => $metadataverification,
                'archive_course_files' => $archivefilecount,
                'message' => $metadataverification
                    ? 'All six metadata counts match.'
                    : 'One or more metadata counts differ or are invalid.',
                'comparison' => $metadatacomparison,
            ],
        ],

        'hierarchy' => [
            'institute' => $institute,
            'program' => $program,
            'batch' => $batch,
            'semester' => $semester,
            'specialization' => $specialization
        ],

        'categoryid' => $target_category->id,

        'mbz' => [
            'filename' => $filename,
            'size' => filesize($filepath)
        ],
    ];
    if ($usesftp) {
        $responsedata['transfer_id'] = $transferid;
        $responsedata['archive_retained'] = true;
        $DB->set_field('course_migrator_receiver', 'sftp_response_json', json_encode([
            'success' => true,
            'message' => $responsemessage,
            'data' => $responsedata,
        ], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE), ['id' => $migrationid]);
    }
    coursemigrator_response(true, $responsemessage, $responsedata);


} catch (Throwable $e) {
    if ($backuppath !== '' && is_dir($backuppath)) {
        fulldelete($backuppath);
    }


    if (!empty($migrationid)) {

        $DB->update_record('course_migrator_receiver', [
            'id' => $migrationid,
            'restore_status' => 'failed',
            'restore_message' => $e->getMessage(),
            'restore_logs' => json_encode($logs, JSON_UNESCAPED_SLASHES),
            'updated_at' => time(),
        ]);
    }

    http_response_code(500);

    coursemigrator_response(
        false,
        $e->getMessage(),
        [
            'logs' => $logs,
            'error' => $e->getMessage()
        ]
    );
}
