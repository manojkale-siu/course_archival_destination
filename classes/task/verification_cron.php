<?php
// Queue outstanding Destination verification checks individually.

namespace local_coursemigrator\task;

defined('MOODLE_INTERNAL') || die();

final class verification_cron extends \core\task\scheduled_task {
    public function get_name(): string {
        return get_string('verificationcron', 'local_coursemigrator');
    }

    public function execute(): void {
        global $DB;

        $receipts = $DB->get_records_sql(
            'SELECT r.id
               FROM {course_migrator_receiver} r
               JOIN {course} c ON c.id = r.destination_course_id
              WHERE r.restore_status = :restored AND r.destination_course_id > 1
                AND r.mbz_filename IS NOT NULL AND r.mbz_filename <> :emptyfilename
                AND r.verification_status <> :verified AND r.verification_checked_at <= :due
                AND NOT EXISTS (
                    SELECT 1 FROM {course_migrator_receiver} later
                     WHERE later.source_moodle_url = r.source_moodle_url AND later.source_course_id = r.source_course_id
                       AND later.restore_status = :laterrestored AND later.id > r.id
                )
           ORDER BY r.id ASC',
            ['restored' => 'success', 'laterrestored' => 'success', 'emptyfilename' => '', 'verified' => 'verified',
                'due' => time() - HOURSECS]
        );
        foreach ($receipts as $receipt) {
            try {
                $task = new verify_restore();
                $task->set_custom_data(['receiptid' => (int)$receipt->id]);
                \core\task\manager::queue_adhoc_task($task, true);
            } catch (\Throwable $e) {
                mtrace('Could not queue Destination receipt ' . $receipt->id . ': ' . $e->getMessage());
            }
        }
    }
}
