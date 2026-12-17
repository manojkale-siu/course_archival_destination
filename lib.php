<?php
// Add Destination settings navigation to the Moodle 4.5 plugins overview.

defined('MOODLE_INTERNAL') || die();

/**
 * Show the Destination settings action on the plugins overview.
 */
function local_coursemigrator_before_footer(): void {
    global $CFG, $PAGE;

    $overview = new moodle_url('/' . $CFG->admin . '/plugins.php');
    if (!$PAGE->url->compare($overview, URL_MATCH_BASE) || !has_capability('moodle/site:config', context_system::instance())) {
        return;
    }

    // Moodle's local plugin type does not supply an overview settings URL.
    $settings = new moodle_url('/' . $CFG->admin . '/settings.php', [
        'section' => 'local_coursemigrator_settings',
    ]);
    $data = json_encode([
        'url' => $settings->out(false),
        'label' => get_string('settings', 'core_plugin'),
    ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

    $script = <<<'JS'
(function(data) {
    var row = document.querySelector('tr.name-local_coursemigrator');
    if (!row) {
        return;
    }

    var actions = row.querySelector('td.settings, td.actions');
    if (actions && !row.querySelector('a.settings')) {
        var link = document.createElement('a');
        link.className = 'settings';
        link.href = data.url;
        link.textContent = data.label;
        actions.appendChild(link);
    }
})
JS;
    $PAGE->requires->js_init_code($script . '(' . $data . ');');
}
