<?php
namespace local_coursemigrator;

defined('MOODLE_INTERNAL') || die();

final class admin_setting_sftp_origins extends admin_setting_receiver_token {
    public function write_setting($data) {
        $data = trim($data);
        if ($data !== '') {
            try {
                $origins = receiver_config::parse_origins($data);
                $data = json_encode((object)$origins, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            } catch (\JsonException | \InvalidArgumentException $e) {
                return get_string('invalidsftporigins', 'local_coursemigrator');
            }
        }
        return parent::write_setting($data);
    }
}
