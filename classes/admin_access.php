<?php

namespace local_coursemigrator;

defined('MOODLE_INTERNAL') || die();

/** Access check for the receiver's interactive pages and actions. */
final class admin_access {
    public static function require_site_admin(): void {
        require_login();
        if (!is_siteadmin()) {
            throw new \moodle_exception('siteadminonly', 'local_coursemigrator');
        }
    }
}
