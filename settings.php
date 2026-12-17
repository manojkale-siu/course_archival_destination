<?php
// Site administration settings for the Destination receiver.

defined('MOODLE_INTERNAL') || die();

use local_coursemigrator\receiver_config;

if ($hassiteconfig) {
    $settings = new admin_settingpage('local_coursemigrator_settings', get_string('pluginname', 'local_coursemigrator'));
    if ($ADMIN->fulltree) {
        $settings->add(new \local_coursemigrator\admin_setting_receiver_token(
            'local_coursemigrator/receivetoken',
            get_string('receivetoken', 'local_coursemigrator'),
            get_string('receivetoken_desc', 'local_coursemigrator'),
            ''
        ));
        $settings->add(new \local_coursemigrator\admin_setting_sftp_origins(
            'local_coursemigrator/sftporigins',
            get_string('sftporigins', 'local_coursemigrator'),
            get_string('sftporigins_desc', 'local_coursemigrator'),
            ''
        ));
        foreach ([
            'archivedirectory' => [receiver_config::ARCHIVE, PARAM_RAW_TRIMMED],
            'legacyarchivedirectory' => [dirname($CFG->dirroot) . '/coursemigrator', PARAM_RAW_TRIMMED],
            'archivemode' => ['0755', PARAM_RAW_TRIMMED],
            'sftplockwait' => [2, PARAM_INT],
            'reportpagesize' => [10, PARAM_INT],
            'reportstylesheet' => [receiver_config::BOOTSTRAP, PARAM_URL],
            'exportbatchsize' => [500, PARAM_INT],
            'exporttimeout' => [0, PARAM_INT],
        ] as $name => [$default, $type]) {
            $settings->add(new admin_setting_configtext(
                "local_coursemigrator/$name",
                get_string($name, 'local_coursemigrator'),
                get_string($name . '_desc', 'local_coursemigrator'),
                $default,
                $type
            ));
        }
        foreach (['categoryvisible' => 1, 'restoreusers' => 1, 'restoreroles' => 1] as $name => $default) {
            $settings->add(new admin_setting_configcheckbox(
                "local_coursemigrator/$name",
                get_string($name, 'local_coursemigrator'),
                get_string($name . '_desc', 'local_coursemigrator'),
                $default
            ));
        }
        $settings->add(new admin_setting_configselect(
            'local_coursemigrator/restoreenrolments',
            get_string('restoreenrolments', 'local_coursemigrator'),
            get_string('restoreenrolments_desc', 'local_coursemigrator'),
            'never',
            [
                'never' => get_string('enrolnever', 'local_coursemigrator'),
                'withusers' => get_string('enrolwithusers', 'local_coursemigrator'),
                'always' => get_string('enrolalways', 'local_coursemigrator'),
            ]
        ));
        $settings->add(new admin_setting_heading(
            'local_coursemigrator/backupoptions',
            get_string('backupoptions', 'local_coursemigrator'),
            get_string('backupoptions_desc', 'local_coursemigrator')
        ));
        foreach (receiver_config::BACKUP_OPTIONS as $name => $default) {
            $settings->add(new admin_setting_configcheckbox(
                "local_coursemigrator/backup_$name",
                get_string('backup_' . $name, 'local_coursemigrator'),
                '',
                (int)$default
            ));
        }
    }
    $ADMIN->add('localplugins', $settings);
}
