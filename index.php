<?php

require_once(__DIR__ . '/../../config.php');

\local_coursemigrator\admin_access::require_site_admin();

$title = get_string('coursemigrator', 'local_coursemigrator');
$PAGE->set_context(context_system::instance());
$PAGE->set_pagelayout('admin');
$PAGE->set_url(new moodle_url('/local/coursemigrator/index.php'));
$PAGE->set_title($title);
$PAGE->set_heading($title);

echo $OUTPUT->header();
?>
<div class="d-flex flex-wrap mb-3" style="gap: 1rem">
    <?= html_writer::link(new moodle_url('/local/coursemigrator/report.php'),
        get_string('viewreport', 'local_coursemigrator'), ['class' => 'btn btn-primary']) ?>
    <?= html_writer::link(new moodle_url('/local/coursemigrator/dashboard.php'),
        get_string('dashboard', 'local_coursemigrator'), ['class' => 'btn btn-outline-primary']) ?>
</div>
<?php
echo $OUTPUT->footer();
