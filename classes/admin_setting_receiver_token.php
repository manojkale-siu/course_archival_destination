<?php
// Use Moodle's password visibility control and encrypt the legacy receiver token at rest.

namespace local_coursemigrator;

defined('MOODLE_INTERNAL') || die();

final class admin_setting_receiver_token extends \admin_setting_configpasswordunmask {
    public function get_setting() {
        $stored = parent::get_setting();
        if ($stored === null || $stored === '') {
            return $stored;
        }
        try {
            return \core\encryption::decrypt($stored);
        } catch (\moodle_exception $e) {
            return '';
        }
    }

    public function write_setting($data) {
        if (preg_match('/[\r\n]/', $data) || ($data !== '' && trim($data) === '')) {
            return get_string('invalidreceivetoken', 'local_coursemigrator');
        }
        if ($data === $this->get_setting()) {
            return '';
        }
        $stored = $data === '' ? '' : \core\encryption::encrypt($data);
        return $this->config_write($this->name, $stored) ? '' : get_string('errorsetting', 'admin');
    }
}
