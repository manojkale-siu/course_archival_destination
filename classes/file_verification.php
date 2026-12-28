<?php
// Compare important restored file references against the retained Moodle backup.

namespace local_coursemigrator;

defined('MOODLE_INTERNAL') || die();

final class file_verification {
    public const TEMPORARY = ['combined', 'pages', 'partial', 'tmp_jpg_to_pdf', 'tmp_rotated_jpg'];

    private const IMPORTANT = [
        'course' => ['summary', 'overviewfiles', 'section'],
        'mod_assign' => ['intro', 'introattachment', 'activityattachment'],
        'assignsubmission_file' => ['submission_files'],
        'assignsubmission_onlinetext' => ['submissions_onlinetext'],
        'assignfeedback_file' => ['feedback_files'],
        'assignfeedback_editpdf' => ['download'],
        'mod_resource' => ['intro', 'content'],
        'mod_folder' => ['intro', 'content'],
        'mod_page' => ['intro', 'content'],
        'mod_book' => ['intro', 'chapter'],
        'mod_label' => ['intro'],
        'mod_forum' => ['intro', 'post', 'attachment'],
        'mod_quiz' => ['intro'],
        'question' => ['questiontext', 'answer', 'response_answer', 'response_attachments'],
    ];

    public static function important(string $component, string $area): bool {
        return in_array($area, self::IMPORTANT[$component] ?? [], true);
    }

    /** Match activity identities across sites where context and module IDs are different. */
    public static function activity_key(int $section, string $module, string $name, array &$occurrences): string {
        $identity = json_encode([$section, $module, trim($name)], JSON_THROW_ON_ERROR);
        $occurrences[$identity] = ($occurrences[$identity] ?? 0) + 1;
        return $identity . '#' . $occurrences[$identity];
    }

    public static function compare(array $manifest, int $courseid, ?int $inventorysource, int $inventorydestination): array {
        global $DB;

        $coursecontext = \context_course::instance($courseid);
        $contexts = [(int)$coursecontext->id => 'course'];
        $modinfo = get_fast_modinfo($courseid, -1);
        $occurrences = [];
        foreach ($modinfo->get_sections() as $section => $ids) {
            foreach ($ids as $id) {
                $cm = $modinfo->get_cm($id);
                if (!$cm->deletioninprogress) {
                    $contexts[(int)$cm->context->id] = self::activity_key((int)$section, $cm->modname, $cm->name, $occurrences);
                }
            }
        }

        $found = [];
        $temporary = [];
        $files = $DB->get_recordset_sql(
            'SELECT f.contextid, f.component, f.filearea, COUNT(f.id) AS filecount
               FROM {files} f
               JOIN {context} ctx ON ctx.id = f.contextid
              WHERE (ctx.id = :coursecontext OR ctx.path LIKE :coursepath) AND f.filename <> :directory
           GROUP BY f.contextid, f.component, f.filearea',
            ['coursecontext' => $coursecontext->id, 'coursepath' => $coursecontext->path . '/%', 'directory' => '.']
        );
        try {
            foreach ($files as $file) {
                $area = $file->component . '/' . $file->filearea;
                $key = $contexts[(int)$file->contextid] ?? null;
                if ($key !== null && isset($manifest['groups'][$key]['areas'][$area])) {
                    $found[$key][$area] = (int)$file->filecount;
                }
                if ($file->component === 'assignfeedback_editpdf' && in_array($file->filearea, self::TEMPORARY, true)) {
                    $temporary[$area] = ($temporary[$area] ?? 0) + (int)$file->filecount;
                }
            }
        } finally {
            $files->close();
        }

        return self::compare_counts($manifest, $found, $temporary, $inventorysource, $inventorydestination);
    }

    /** Compare each file area in its own activity. Extra files cannot cover a missing group. */
    public static function compare_counts(array $manifest, array $found, array $temporary,
            ?int $inventorysource, int $inventorydestination): array {
        $matched = 0;
        $problems = [];
        $warnings = [];
        foreach ($manifest['groups'] as $key => $group) {
            foreach ($group['areas'] as $area => $expected) {
                $actual = $found[$key][$area] ?? 0;
                $matched += min($expected, $actual);
                if ($actual < $expected) {
                    $problems[] = "{$group['label']} / {$area} ({$expected} expected, {$actual} restored)";
                } else if ($actual > $expected) {
                    $warnings[] = "{$group['label']} / {$area} has additional restored files ({$expected} → {$actual}).";
                }
            }
        }
        foreach (array_unique(array_merge(array_keys($manifest['temporary']), array_keys($temporary))) as $area) {
            $expected = $manifest['temporary'][$area] ?? 0;
            $actual = $temporary[$area] ?? 0;
            if ($expected !== $actual) {
                $warnings[] = "Temporary {$area} differs (MBZ {$expected} → Destination {$actual}).";
            }
        }
        if ($inventorysource !== null && $inventorysource !== $inventorydestination) {
            $warnings[] = "Total file inventory differs (saved Origin {$inventorysource} → Destination {$inventorydestination}).";
        }
        if ($manifest['orphaned'] > 0) {
            $warnings[] = "{$manifest['orphaned']} question file reference(s) have no restorable owner in the MBZ.";
        }
        return [
            'source' => $manifest['total'],
            'destination' => $matched,
            'match' => !$problems && $manifest['total'] === $matched,
            'problems' => array_slice($problems, 0, 20),
            'warnings' => array_slice($warnings, 0, 20),
        ];
    }
}
