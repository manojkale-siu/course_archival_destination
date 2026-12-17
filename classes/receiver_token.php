<?php
// Read the shared token used by the Destination HTTPS endpoints.

namespace local_coursemigrator;

defined('MOODLE_INTERNAL') || die();

final class receiver_token {
    public static function configured(): string {
        $stored = (string)get_config('local_coursemigrator', 'receivetoken');
        try {
            return $stored === '' ? '' : \core\encryption::decrypt($stored);
        } catch (\moodle_exception $e) {
            return '';
        }
    }
}
