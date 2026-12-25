<?php

require_once(__DIR__ . '/../../config.php');

use local_coursemigrator\admin_access;
use local_coursemigrator\dashboard_summary;

admin_access::require_site_admin();

$component = 'local_coursemigrator';
$title = get_string('dashboard', $component);
$PAGE->set_context(context_system::instance());
$PAGE->set_pagelayout('admin');
$PAGE->set_url(new moodle_url('/local/coursemigrator/dashboard.php'));
$PAGE->set_title($title);
$PAGE->set_heading($title);
$PAGE->requires->css(new moodle_url('/local/coursemigrator/dashboard.css'));

$summary = dashboard_summary::collect();
$reporturl = new moodle_url('/local/coursemigrator/report.php');
$cards = [
    ['restoredcourses', format_float($summary['coursecount'], 0), get_string('restoredcoursesdesc', $component)],
    ['completedinstitutes', format_float($summary['completecount'], 0),
        get_string('completedinstitutesdesc', $component, format_float($summary['institutecount'], 0))],
    ['archivestorage', display_size($summary['storagebytes']),
        get_string('archivestoragedesc', $component, format_float($summary['archivecount'], 0))],
    ['restoredbackupvolume', display_size($summary['archivedbytes']), get_string('restoredbackupvolumedesc', $component)],
];
$leaders = array_slice(array_filter($summary['institutes'], static fn(array $row): bool => $row['courses'] > 0), 0, 8);
$maxcourses = $leaders ? reset($leaders)['courses'] : 1;
$outcomes = $summary['outcomes'];
$sourcecount = array_sum($outcomes);

echo $OUTPUT->header();
?>
<div class="coursemigrator-dashboard">
    <div class="d-flex justify-content-end mb-3">
        <?= html_writer::link($reporturl, get_string('migrationreport', $component), ['class' => 'btn btn-primary']) ?>
    </div>
    <div class="cm-metrics">
        <?php foreach ($cards as [$key, $value, $description]): ?>
            <section class="card cm-card">
                <div class="card-body">
                    <h2 class="cm-label"><?= get_string($key, $component) ?></h2>
                    <div class="cm-value"><?= s($value) ?></div>
                    <p class="text-muted mb-0"><?= s($description) ?></p>
                </div>
            </section>
        <?php endforeach; ?>
    </div>

    <?php if ($summary['unavailablearchives'] > 0): ?>
        <p class="small text-muted mt-2 mb-0"><?= get_string('unavailablearchives', $component,
            format_float($summary['unavailablearchives'], 0)) ?></p>
    <?php endif; ?>

    <div class="cm-charts my-4">
        <section class="card cm-card">
            <div class="card-body">
                <h2 class="h5 mb-3"><?= get_string('instituteranking', $component) ?></h2>
                <?php if (!$leaders): ?>
                    <p class="text-muted mb-0"><?= get_string('norestoredcourses', $component) ?></p>
                <?php endif; ?>
                <ul class="list-unstyled mb-0">
                    <?php foreach ($leaders as $institute): ?>
                        <li class="cm-chart-item">
                            <div class="d-flex justify-content-between gap-2">
                                <span><?= s($institute['name'] ?: get_string('unassignedinstitute', $component)) ?></span>
                                <strong><?= format_float($institute['courses'], 0) ?></strong>
                            </div>
                            <progress class="cm-bar" value="<?= $institute['courses'] ?>" max="<?= $maxcourses ?>"
                                aria-hidden="true"></progress>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </div>
        </section>
        <section class="card cm-card">
            <div class="card-body">
                <h2 class="h5 mb-2"><?= get_string('restoreoutcomes', $component) ?></h2>
                <p class="small text-muted"><?= get_string('restoreoutcomesdesc', $component) ?></p>
                <?php foreach ($outcomes as $state => $count): ?>
                    <div class="cm-chart-item">
                        <div class="d-flex justify-content-between">
                            <span><?= get_string('outcome' . $state, $component) ?></span>
                            <strong><?= format_float($count, 0) ?></strong>
                        </div>
                        <progress class="cm-bar cm-bar-<?= s($state) ?>" value="<?= $count ?>" max="<?= max($sourcecount, 1) ?>"
                            aria-hidden="true"></progress>
                    </div>
                <?php endforeach; ?>
            </div>
        </section>
    </div>

    <section class="card cm-card">
        <div class="card-body">
            <h2 class="h5 mb-2"><?= get_string('institutebreakdown', $component) ?></h2>
            <p class="small text-muted"><?= get_string('institutebreakdowndesc', $component) ?></p>
            <?php if (!$summary['institutes']): ?>
                <p class="mb-0"><?= get_string('nodashboardrecords', $component) ?></p>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead>
                            <tr>
                                <th scope="col"><?= get_string('institute', $component) ?></th>
                                <th scope="col" class="text-end"><?= get_string('sourcecourses', $component) ?></th>
                                <th scope="col" class="text-end"><?= get_string('restoredcourses', $component) ?></th>
                                <th scope="col" class="text-end"><?= get_string('outcomepending', $component) ?></th>
                                <th scope="col" class="text-end"><?= get_string('outcomereview', $component) ?></th>
                                <th scope="col"><?= get_string('institutestatus', $component) ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($summary['institutes'] as $institute): ?>
                                <tr>
                                    <th scope="row">
                                        <?= $institute['name'] !== '' ? html_writer::link(
                                            new moodle_url($reporturl, ['institute' => $institute['name']]), s($institute['name']))
                                            : get_string('unassignedinstitute', $component) ?>
                                    </th>
                                    <td class="text-end"><?= format_float($institute['restored'] + $institute['pending'] + $institute['review'], 0) ?></td>
                                    <td class="text-end"><?= format_float($institute['courses'], 0) ?></td>
                                    <td class="text-end"><?= format_float($institute['pending'], 0) ?></td>
                                    <td class="text-end"><?= format_float($institute['review'], 0) ?></td>
                                    <td><span class="badge <?= $institute['complete'] ? 'bg-success' : 'bg-secondary' ?>">
                                        <?= get_string($institute['complete'] ? 'institutecomplete' : 'instituteopen', $component) ?>
                                    </span></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </section>
</div>
<?php
echo $OUTPUT->footer();
