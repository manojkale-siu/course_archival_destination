<?php
// Verify one existing Destination restore.

namespace local_coursemigrator\task;

use local_coursemigrator\restore_verification;

defined('MOODLE_INTERNAL') || die();

final class verify_restore extends \core\task\adhoc_task {
    public function execute(): void {
        global $DB;

        $record = $DB->get_record('course_migrator_receiver', ['id' => $this->get_custom_data()->receiptid]);
        if ($record && restore_verification::can_check($record) && $record->verification_status !== 'verified'
                && (int)$record->verification_checked_at <= time() - HOURSECS
                && $DB->record_exists('course', ['id' => $record->destination_course_id])) {
            $result = restore_verification::check($record);
            mtrace('Destination receipt ' . $record->id . ' verification status: ' . $result['state'] . '.');
        }
    }
}
