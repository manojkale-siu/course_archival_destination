<?php
namespace local_coursemigrator;

defined('MOODLE_INTERNAL') || die();

final class archive {
    /** Keep a readable part of the uploaded name after the unique Destination receipt ID. */
    public static function https_filename(int $receiptid, string $submittedfilename): string {
        $prefix = 'https-' . $receiptid . '-';
        $stem = self::folder_name(pathinfo($submittedfilename, PATHINFO_FILENAME));
        return $prefix . substr($stem, 0, 160 - strlen($prefix)) . '.mbz';
    }

    /** Copy a backup into a new archive file without replacing an existing entry. */
    public static function store(string $source, string $destination): void {
        $input = @fopen($source, 'rb');
        if ($input === false) {
            throw new \RuntimeException('Failed to save MBZ file. The incoming backup is unreadable.');
        }
        try {
            $output = @fopen($destination, 'xb');
            if ($output === false) {
                throw new \RuntimeException('Failed to save MBZ file. The archive path is occupied or unwritable.');
            }
            $complete = false;
            try {
                $size = fstat($input)['size'] ?? 0;
                $complete = $size > 0 && stream_copy_to_stream($input, $output) === $size && fflush($output);
            } finally {
                fclose($output);
                if (!$complete) {
                    unlink($destination);
                }
            }
            if (!$complete) {
                throw new \RuntimeException('Failed to save MBZ file. The archive copy is incomplete.');
            }
        } finally {
            fclose($input);
        }
    }

    /** Extract once and check the source ID before creating or restoring a course. */
    public static function extract_for_course(string $filepath, string $backupid, int $sourcecourseid, string $sourceurl = ''): string {
        $backuppath = make_backup_temp_directory($backupid);
        try {
            $packer = get_file_packer('application/vnd.moodle.backup');
            if (!$packer->extract_to_pathname($filepath, $backuppath)) {
                throw new \RuntimeException('Failed to extract MBZ backup.');
            }
            self::check_identity($backupid, $sourcecourseid, $sourceurl);
            return $backuppath;
        } catch (\Throwable $e) {
            fulldelete($backuppath);
            throw $e;
        }
    }

    /** Read the manifests of an older backup without unpacking its file payloads. */
    public static function inspect(string $filepath, \stdClass $receipt, string $submitted = ''): array {
        global $CFG;
        require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');

        $packer = get_file_packer('application/vnd.moodle.backup');
        $members = $packer->list_files($filepath);
        if (!is_array($members)) {
            throw new \RuntimeException('Unable to read the retained MBZ.');
        }
        $xmlfiles = [];
        $archivemembers = [];
        foreach ($members as $member) {
            if (file_manifest::metadata_member($member->pathname)) {
                $xmlfiles[] = $member->pathname;
            }
            if (!$member->is_directory) {
                $archivemembers[$member->pathname] = true;
            }
        }
        $backupid = 'coursemigrator-' . bin2hex(random_bytes(16));
        $path = make_backup_temp_directory($backupid);
        try {
            if (!$packer->extract_to_pathname($filepath, $path, $xmlfiles, null, true)) {
                throw new \RuntimeException('Unable to extract the retained MBZ manifests.');
            }
            self::check_identity($backupid, (int)$receipt->source_course_id, (string)$receipt->source_moodle_url);
            if ($submitted !== '') {
                $info = simplexml_load_file($path . '/moodle_backup.xml', \SimpleXMLElement::class, LIBXML_NONET);
                if ((string)$info->information->name !== $submitted) {
                    throw new \RuntimeException('The recovery MBZ was created under a different backup filename.');
                }
            }
            return file_manifest::read($path, $archivemembers);
        } finally {
            fulldelete($path);
        }
    }

    private static function check_identity(string $backupid, int $sourcecourseid, string $sourceurl = ''): void {
        $info = \backup_general_helper::get_backup_information($backupid);
        $actual = filter_var($info->original_course_id ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 2]]);
        if ($actual === false) {
            throw new \RuntimeException('The MBZ does not contain a valid source course ID. Restore stopped.');
        }
        if ($actual !== $sourcecourseid || ($sourceurl !== '' && rtrim($info->original_wwwroot, '/') !== rtrim($sourceurl, '/'))) {
            throw new \RuntimeException('The MBZ identifies a different Origin site or course. Restore stopped.');
        }
    }

    public static function receipt_directory(\stdClass $receipt): string {
        return self::directory((string)$receipt->institute, (string)$receipt->program, (string)$receipt->batch,
            (string)$receipt->semester, (string)$receipt->specialization);
    }

    /** Resolve only a regular MBZ belonging to the stored archive path. */
    public static function retained_path(\stdClass $receipt): ?string {
        $filename = (string)$receipt->mbz_filename;
        if ($filename === '' || basename($filename) !== $filename) {
            return null;
        }
        $path = self::receipt_directory($receipt) . DIRECTORY_SEPARATOR . $filename;
        $size = !is_link($path) && is_file($path) && is_readable($path) ? filesize($path) : false;
        if (!$size) {
            return null;
        }
        if (!empty($receipt->sftp_transfer_key) && $filename === $receipt->sftp_transfer_key . '.mbz') {
            $response = json_decode((string)$receipt->sftp_response_json, true);
            $expectedsize = $response['data']['mbz']['size'] ?? null;
            if ($expectedsize !== null && $size !== $expectedsize) {
                return null;
            }
        }
        return $path;
    }

    public static function directory(string $institute, string $program, string ...$levels): string {
        $path = '/data/coursemigrator' . DIRECTORY_SEPARATOR . self::folder_name($institute)
            . DIRECTORY_SEPARATOR . self::folder_name($program);
        foreach ($levels as $level) {
            if ($level !== '') {
                $path .= DIRECTORY_SEPARATOR . self::folder_name($level);
            }
        }
        return $path;
    }

    private static function folder_name(string $name): string
    {
        $name = trim($name);

        // Replace spaces and special characters with underscores.
        $name = preg_replace('/[^A-Za-z0-9_-]+/', '_', $name);

        // Remove duplicate underscores.
        $name = preg_replace('/_+/', '_', $name);

        // Trim underscores from beginning and end.
        $name = trim($name, '_');

        return $name !== '' ? $name : 'Unknown';
    }
}
