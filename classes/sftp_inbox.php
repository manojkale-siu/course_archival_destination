<?php
// Validate and copy SFTP backups staged by a configured Origin.

namespace local_coursemigrator;

defined('MOODLE_INTERNAL') || die();

final class sftp_inbox {
    /**
     * Copy a completed staged backup into private storage and verify its exact bytes.
     *
     * @param string $directory Server-configured inbox for the authenticated Origin
     * @param array $transfer Transfer descriptor from the HTTPS request
     * @return string Verified private backup path
     */
    public static function verified_copy(string $directory, array $transfer): string {
        $id = $transfer['id'] ?? null;
        $size = $transfer['size'] ?? null;
        $sha256 = $transfer['sha256'] ?? null;
        if (!is_string($id) || !preg_match('/\A[a-f0-9]{32}\z/', $id)
                || !is_int($size) || $size < 1 || $size === PHP_INT_MAX
                || !is_string($sha256) || !preg_match('/\A[a-f0-9]{64}\z/', $sha256)) {
            throw new \InvalidArgumentException('Invalid SFTP transfer ID, size, or SHA-256.');
        }

        $inbox = $directory === '' ? false : realpath($directory);
        if ($inbox === false || !is_dir($inbox)) {
            throw new \RuntimeException('The configured SFTP inbox is unavailable.');
        }
        $path = $inbox . DIRECTORY_SEPARATOR . $id . '.mbz';
        $entry = @lstat($path);
        if ($entry === false || ($entry['mode'] & 0170000) !== 0100000) {
            throw new \InvalidArgumentException('Completed SFTP backup is missing or is not a regular file.');
        }

        $source = @fopen($path, 'rb');
        if ($source === false) {
            throw new \RuntimeException('Destination PHP cannot read the staged SFTP backup.');
        }
        try {
            // Check the opened file is still the same regular file that was inspected.
            $stat = fstat($source);
            if ($stat === false || $stat['dev'] !== $entry['dev'] || $stat['ino'] !== $entry['ino']
                    || ($stat['mode'] & 0170000) !== 0100000 || $stat['size'] !== $size) {
                throw new \InvalidArgumentException('Staged SFTP backup size or file identity does not match.');
            }

            $copy = make_request_directory() . DIRECTORY_SEPARATOR . $id . '.mbz';
            $output = @fopen($copy, 'xb');
            if ($output === false) {
                throw new \RuntimeException('Could not open private storage for the SFTP backup.');
            }
            try {
                $copied = stream_copy_to_stream($source, $output, $size + 1);
                if ($copied === false) {
                    throw new \RuntimeException('Could not copy the SFTP backup into private storage.');
                }
            } finally {
                fclose($output);
            }
        } finally {
            fclose($source);
        }

        $actualhash = hash_file('sha256', $copy);
        if ($copied !== $size || $actualhash === false || !hash_equals($sha256, $actualhash)) {
            throw new \InvalidArgumentException('Staged SFTP backup size or SHA-256 does not match.');
        }

        return $copy;
    }
}
