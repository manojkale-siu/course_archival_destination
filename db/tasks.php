<?php
// Schedule the Destination verification batch.

defined('MOODLE_INTERNAL') || die();

$tasks = [
    [
        'classname' => '\local_coursemigrator\task\verification_cron',
        'blocking' => 0,
        'minute' => 'R',
        'hour' => '*',
        'day' => '*',
        'month' => '*',
        'dayofweek' => '*',
    ],
];
