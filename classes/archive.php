<?php
namespace local_coursemigrator;

defined('MOODLE_INTERNAL') || die();

final class archive {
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
