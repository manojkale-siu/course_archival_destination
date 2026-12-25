<?php
// Site administration settings for the Destination receiver.

defined('MOODLE_INTERNAL') || die();

if ($hassiteconfig && is_siteadmin()) {
    $settings = new admin_settingpage('local_coursemigrator_settings', get_string('pluginname', 'local_coursemigrator'));
    if ($ADMIN->fulltree) {
        $settings->add(new \local_coursemigrator\admin_setting_receiver_token(
            'local_coursemigrator/receivetoken',
            get_string('receivetoken', 'local_coursemigrator'),
            get_string('receivetoken_desc', 'local_coursemigrator'),
            ''
        ));
    }
    $ADMIN->add('localplugins', $settings);
    $ADMIN->add('localplugins', new admin_externalpage('local_coursemigrator_dashboard',
        get_string('dashboard', 'local_coursemigrator'), new moodle_url('/local/coursemigrator/dashboard.php')));
    $ADMIN->add('localplugins', new admin_externalpage('local_coursemigrator_report',
        get_string('migrationreport', 'local_coursemigrator'), new moodle_url('/local/coursemigrator/report.php')));
}
