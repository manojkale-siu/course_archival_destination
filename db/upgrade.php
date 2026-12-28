<?php

defined('MOODLE_INTERNAL') || die();

function xmldb_local_coursemigrator_upgrade($oldversion) {
    global $DB;

    $dbman = $DB->get_manager();

    if ($oldversion < 2026100301) {

        $table = new xmldb_table('course_migrator_receiver');

        // Fields.
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);

        $table->add_field('source_moodle_url', XMLDB_TYPE_CHAR, '255', null, XMLDB_NOTNULL);
        $table->add_field('source_course_id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
        $table->add_field('source_course_fullname', XMLDB_TYPE_CHAR, '255', null, XMLDB_NOTNULL);
        $table->add_field('source_course_shortname', XMLDB_TYPE_CHAR, '255', null, XMLDB_NOTNULL);

        $table->add_field('destination_course_id', XMLDB_TYPE_INTEGER, '10');
        $table->add_field('destination_course_fullname', XMLDB_TYPE_CHAR, '255');
        $table->add_field('destination_course_shortname', XMLDB_TYPE_CHAR, '255');

        $table->add_field('institute', XMLDB_TYPE_CHAR, '255');
        $table->add_field('program', XMLDB_TYPE_CHAR, '255');
        $table->add_field('batch', XMLDB_TYPE_CHAR, '255');
        $table->add_field('semester', XMLDB_TYPE_CHAR, '255');
        $table->add_field('specialization', XMLDB_TYPE_CHAR, '255');

        $table->add_field('mbz_filename', XMLDB_TYPE_CHAR, '255');

        $table->add_field(
            'restore_status',
            XMLDB_TYPE_CHAR,
            '20',
            null,
            XMLDB_NOTNULL,
            null,
            'pending'
        );

        $table->add_field('restore_message', XMLDB_TYPE_TEXT);
        $table->add_field('restore_logs', XMLDB_TYPE_TEXT);

        $table->add_field('created_at', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
        $table->add_field('updated_at', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);

        // Primary key.
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);

        // Indexes.
        $table->add_index(
            'source_moodle_url',
            XMLDB_INDEX_NOTUNIQUE,
            ['source_moodle_url']
        );

        $table->add_index(
            'source_course_id',
            XMLDB_INDEX_NOTUNIQUE,
            ['source_course_id']
        );

        $table->add_index(
            'destination_course_id',
            XMLDB_INDEX_NOTUNIQUE,
            ['destination_course_id']
        );

        $table->add_index(
            'restore_status',
            XMLDB_INDEX_NOTUNIQUE,
            ['restore_status']
        );

        // Create table if it does not already exist.
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        upgrade_plugin_savepoint(
            true,
            2026100301,
            'local',
            'coursemigrator'
        );
    }

    if ($oldversion < 2026121500) {
        $table = new xmldb_table('course_migrator_receiver');
        $fields = [
            new xmldb_field('sftp_transfer_key', XMLDB_TYPE_CHAR, '64'),
            new xmldb_field('sftp_request_hash', XMLDB_TYPE_CHAR, '64'),
            new xmldb_field('sftp_response_json', XMLDB_TYPE_TEXT),
        ];
        foreach ($fields as $field) {
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
        }
        $index = new xmldb_index('sftp_transfer_key', XMLDB_INDEX_UNIQUE, ['sftp_transfer_key']);
        if (!$dbman->index_exists($table, $index)) {
            $dbman->add_index($table, $index);
        }
        upgrade_plugin_savepoint(true, 2026121500, 'local', 'coursemigrator');
    }

    if ($oldversion < 2026122601) {
        $table = new xmldb_table('course_migrator_receiver');
        $field = new xmldb_field('submitted_filename', XMLDB_TYPE_CHAR, '255', null, null, null, null, 'mbz_filename');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_plugin_savepoint(true, 2026122601, 'local', 'coursemigrator');
    }

    if ($oldversion < 2026122602) {
        $table = new xmldb_table('course_migrator_receiver');
        $field = new xmldb_field('archive_course_files', XMLDB_TYPE_INTEGER, '10', null, null, null, null, 'submitted_filename');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_plugin_savepoint(true, 2026122602, 'local', 'coursemigrator');
    }

    if ($oldversion < 2026122801) {
        $table = new xmldb_table('course_migrator_receiver');
        $manifest = new xmldb_field('archive_file_manifest', XMLDB_TYPE_TEXT, null, null, null, null, null, 'archive_course_files');
        if (!$dbman->field_exists($table, $manifest)) {
            $dbman->add_field($table, $manifest);
        }
        upgrade_plugin_savepoint(true, 2026122801, 'local', 'coursemigrator');
    }

    if ($oldversion < 2026122802) {
        $table = new xmldb_table('course_migrator_receiver');
        $fields = [
            new xmldb_field('verification_status', XMLDB_TYPE_CHAR, '20', null, XMLDB_NOTNULL,
                null, 'pending', 'archive_file_manifest'),
            new xmldb_field('verification_message', XMLDB_TYPE_TEXT, null, null, null, null, null, 'verification_status'),
            new xmldb_field('verification_checked_at', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL,
                null, '0', 'verification_message'),
        ];
        foreach ($fields as $field) {
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
        }
        upgrade_plugin_savepoint(true, 2026122802, 'local', 'coursemigrator');
    }

    if ($oldversion < 2026122803) {
        $table = new xmldb_table('course_migrator_receiver');
        $field = new xmldb_field('reconciled_backup_key', XMLDB_TYPE_CHAR, '64', null, null, null, null, 'submitted_filename');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        $index = new xmldb_index('reconciled_backup_key', XMLDB_INDEX_UNIQUE, ['reconciled_backup_key']);
        if (!$dbman->index_exists($table, $index)) {
            $dbman->add_index($table, $index);
        }
        upgrade_plugin_savepoint(true, 2026122803, 'local', 'coursemigrator');
    }

    return true;
}
