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
    public static function extract_for_course(string $filepath, string $backupid, int $sourcecourseid): string {
        $backuppath = make_backup_temp_directory($backupid);
        try {
            $packer = get_file_packer('application/vnd.moodle.backup');
            if (!$packer->extract_to_pathname($filepath, $backuppath)) {
                throw new \RuntimeException('Failed to extract MBZ backup.');
            }
            $info = \backup_general_helper::get_backup_information($backupid);
            $actual = filter_var($info->original_course_id ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 2]]);
            if ($actual === false) {
                throw new \RuntimeException('The MBZ does not contain a valid source course ID. Restore stopped.');
            }
            if ($actual !== $sourcecourseid) {
                throw new \RuntimeException("MBZ source course ID mismatch. Expected {$sourcecourseid}, found {$actual}. Restore stopped.");
            }
            return $backuppath;
        } catch (\Throwable $e) {
            fulldelete($backuppath);
            throw $e;
        }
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
