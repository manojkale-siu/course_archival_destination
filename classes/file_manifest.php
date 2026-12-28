<?php
// Read important course and activity file references from a validated Moodle backup.

namespace local_coursemigrator;

defined('MOODLE_INTERNAL') || die();

final class file_manifest {
    private const QUESTION_OWNERS = [
        'question_created' => 'question',
        'question_answer' => 'answer',
        'question_hint' => 'question_hint',
        'qtype_ddimageortext_drags' => 'drag',
        'qtype_match_subquestions' => 'match',
    ];

    /** Only these XML documents are needed when checking a retained archive. */
    public static function metadata_member(string $name): bool {
        if (in_array($name, ['moodle_backup.xml', 'files.xml', 'questions.xml'], true)) {
            return true;
        }
        return (bool)preg_match('~^(?:activities/([a-z][a-z0-9_]*)_[0-9]+/(?:\1|module)\.xml|'
            . 'sections/section_[0-9]+/section\.xml)$~D', $name);
    }

    public static function read(string $path, ?array $archivemembers = null): array {
        global $CFG;

        $info = self::xml($path . '/moodle_backup.xml');
        $context = (int)$info->information->original_course_contextid;
        if ($info->getName() !== 'moodle_backup' || $context <= 0 || (string)$info->information->include_files !== '1') {
            throw new \RuntimeException('The MBZ does not include a valid course file manifest.');
        }
        $contexts = [$context => ['key' => 'course', 'label' => 'Course']] + self::activity_contexts($path, $info);

        // Moodle can annotate question files in bulk, but restore maps the owning item ID.
        // The restore plan normally loads these classes later, while building the question steps.
        foreach (\core_component::get_plugin_list('qtype') as $name => $directory) {
            $plugin = $directory . '/backup/moodle2/backup_qtype_' . $name . '_plugin.class.php';
            if (is_file($plugin)) {
                require_once($plugin);
            }
        }
        $areas = \backup_qtype_plugin::get_components_and_fileareas();
        $areas['question'] = [
            'questiontext' => 'question_created', 'generalfeedback' => 'question_created',
            'correctfeedback' => 'question_created', 'partiallycorrectfeedback' => 'question_created',
            'incorrectfeedback' => 'question_created', 'answer' => 'question_answer',
            'answerfeedback' => 'question_answer', 'hint' => 'question_hint',
        ];
        $owners = [];
        $hasquestions = is_file($path . '/questions.xml');
        if ($hasquestions) {
            foreach (self::elements($path . '/questions.xml', 'question_categories') as $reader) {
                if (in_array($reader->localName, self::QUESTION_OWNERS, true)) {
                    $owners[$reader->localName][(int)$reader->getAttribute('id')] = true;
                }
            }
        }

        $manifest = ['total' => 0, 'groups' => [], 'temporary' => [], 'orphaned' => 0];
        foreach (self::elements($path . '/files.xml', 'files') as $reader) {
            if ($reader->depth !== 1 || $reader->localName !== 'file') {
                continue;
            }
            $file = simplexml_load_string($reader->readOuterXml(), \SimpleXMLElement::class, LIBXML_NONET);
            if ($file === false || !isset($file->contextid, $file->component, $file->filearea, $file->itemid, $file->filename)) {
                throw new \RuntimeException('Invalid file entry in the MBZ manifest.');
            }
            $component = (string)$file->component;
            $area = (string)$file->filearea;
            $context = $contexts[(int)$file->contextid] ?? null;
            if ($context === null || (string)$file->filename === '.') {
                continue;
            }
            $owner = self::QUESTION_OWNERS[$areas[$component][$area] ?? ''] ?? null;
            $filearea = $component . '/' . $area;
            if ($component === 'assignfeedback_editpdf' && in_array($area, file_verification::TEMPORARY, true)) {
                $manifest['temporary'][$filearea] = ($manifest['temporary'][$filearea] ?? 0) + 1;
                continue;
            }
            $questionimage = $owner !== null && str_starts_with($component, 'qtype_')
                && in_array($area, ['bgimage', 'dragimage', 'subquestion'], true);
            if (!file_verification::important($component, $area) && !$questionimage) {
                continue;
            }
            if ($owner !== null && !$hasquestions) {
                throw new \RuntimeException('The MBZ question file references have no question manifest.');
            }
            if ($owner !== null && !isset($owners[$owner][(int)$file->itemid])) {
                $manifest['orphaned']++;
                continue;
            }
            if ((string)$file->reference === '' || (string)$file->reference === '$@NULL@$') {
                $hash = (string)$file->contenthash;
                if (!preg_match('/\A[a-f0-9]{40}\z/', $hash)) {
                    throw new \RuntimeException('Invalid content hash in the MBZ file manifest.');
                }
                $member = 'files/' . substr($hash, 0, 2) . '/' . $hash;
                $present = $archivemembers === null ? is_file($path . '/' . $member) : isset($archivemembers[$member]);
                if (!$present) {
                    throw new \RuntimeException('A restorable file reference is missing its content in the MBZ.');
                }
            }
            $key = $context['key'];
            $manifest['groups'][$key]['label'] = $context['label'];
            $manifest['groups'][$key]['areas'][$filearea] = ($manifest['groups'][$key]['areas'][$filearea] ?? 0) + 1;
            $manifest['total']++;
        }
        return $manifest;
    }

    /** Use backup section order to distinguish activities with the same name and type. */
    private static function activity_contexts(string $path, \SimpleXMLElement $info): array {
        $activities = [];
        foreach ($info->information->contents->activities->activity ?? [] as $activity) {
            $directory = (string)$activity->directory;
            $module = (string)$activity->modulename;
            $member = $directory . '/' . $module . '.xml';
            if (!self::metadata_member($member)) {
                throw new \RuntimeException('Invalid activity path in the MBZ.');
            }
            if (is_file($path . '/' . $member)) {
                $activities[(int)$activity->moduleid] = [
                    'context' => self::context_id($path . '/' . $member, 'activity'),
                    'section' => (int)self::xml($path . '/' . $directory . '/module.xml')->sectionnumber,
                    'module' => $module,
                    'name' => (string)$activity->title,
                ];
            }
        }
        $ordered = [];
        foreach ($info->information->contents->sections->section ?? [] as $section) {
            $member = (string)$section->directory . '/section.xml';
            if (!self::metadata_member($member)) {
                throw new \RuntimeException('Invalid section path in the MBZ.');
            }
            if (is_file($path . '/' . $member)) {
                foreach (explode(',', (string)self::xml($path . '/' . $member)->sequence) as $id) {
                    if (isset($activities[(int)$id])) {
                        $ordered[(int)$id] = $activities[(int)$id];
                    }
                }
            }
        }
        $contexts = [];
        $occurrences = [];
        foreach ($ordered + $activities as $id => $activity) {
            ['section' => $section, 'module' => $module, 'name' => $name] = $activity;
            $contexts[$activity['context']] = [
                'key' => file_verification::activity_key($section, $module, $name, $occurrences),
                'label' => "Section {$section}, {$module} {$name} (Origin activity {$id})",
            ];
        }
        return $contexts;
    }

    private static function xml(string $path): \SimpleXMLElement {
        $xml = @simplexml_load_file($path, \SimpleXMLElement::class, LIBXML_NONET);
        if ($xml === false) {
            throw new \RuntimeException('Unable to read the MBZ file manifest.');
        }
        return $xml;
    }

    private static function context_id(string $path, string $root): int {
        foreach (self::elements($path, $root) as $reader) {
            $context = (int)$reader->getAttribute('contextid');
            if ($reader->localName === $root && $context > 0) {
                return $context;
            }
            break;
        }
        throw new \RuntimeException('Invalid course activity or block context in the MBZ.');
    }

    /** Stream the potentially large files and questions manifests. */
    private static function elements(string $path, string $root): \Generator {
        $previous = libxml_use_internal_errors(true);
        $reader = new \XMLReader();
        $opened = false;
        try {
            $opened = $reader->open($path, null, LIBXML_NONET);
            if (!$opened) {
                throw new \RuntimeException('Unable to open the MBZ file manifest.');
            }
            $seenroot = false;
            while ($reader->read()) {
                if ($reader->nodeType === \XMLReader::ELEMENT) {
                    if ($reader->depth === 0) {
                        $seenroot = $reader->localName === $root;
                    }
                    yield $reader;
                }
            }
            if (!$seenroot || libxml_get_errors()) {
                throw new \RuntimeException('Invalid XML in the MBZ file manifest.');
            }
        } finally {
            if ($opened) {
                $reader->close();
            }
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }
}
