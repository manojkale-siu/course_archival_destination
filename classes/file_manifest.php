<?php
// Count course file references in a validated Moodle backup.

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
        if (preg_match('~^activities/([a-z][a-z0-9_]*)_[0-9]+/\1\.xml$~D', $name)) {
            return true;
        }
        return (bool)preg_match('~^(?:course|activities/[a-z][a-z0-9_]*_[0-9]+)/blocks/[^/]+/block\.xml$~D', $name);
    }

    public static function count(string $path, ?array $archivemembers = null): int {
        global $CFG;

        $info = self::xml($path . '/moodle_backup.xml');
        $context = (int)$info->information->original_course_contextid;
        if ($info->getName() !== 'moodle_backup' || $context <= 0 || (string)$info->information->include_files !== '1') {
            throw new \RuntimeException('The MBZ does not include a valid course file manifest.');
        }
        $contexts = [$context => true];
        foreach ($info->information->contents->activities->activity ?? [] as $activity) {
            $directory = (string)$activity->directory;
            $module = (string)$activity->modulename;
            $member = $directory . '/' . $module . '.xml';
            if (!self::metadata_member($member)) {
                throw new \RuntimeException('Invalid activity path in the MBZ.');
            }
            // Some activity types have no restorable activity data.
            if (is_file($path . '/' . $member)) {
                $contexts[self::context_id($path . '/' . $member, 'activity')] = true;
            }
        }
        foreach (array_merge(glob($path . '/course/blocks/*/block.xml') ?: [],
                glob($path . '/activities/*/blocks/*/block.xml') ?: []) as $block) {
            $contexts[self::context_id($block, 'block')] = true;
        }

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

        $count = 0;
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
            if (!isset($contexts[(int)$file->contextid]) || (string)$file->filename === '.'
                    || ($component === 'backup' && $area === 'course')
                    || ($component === 'assignfeedback_editpdf' && in_array($area, ['combined', 'pages', 'partial'], true))) {
                continue;
            }
            $owner = self::QUESTION_OWNERS[$areas[$component][$area] ?? ''] ?? null;
            if ($owner !== null && !$hasquestions) {
                throw new \RuntimeException('The MBZ question file references have no question manifest.');
            }
            if ($owner !== null && !isset($owners[$owner][(int)$file->itemid])) {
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
            $count++;
        }
        return $count;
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
