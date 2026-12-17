<?php
namespace local_coursemigrator;

defined('MOODLE_INTERNAL') || die();

final class receiver_config {
    public const ARCHIVE = '/data/coursemigrator';
    public const BOOTSTRAP = 'https://cdn.jsdelivr.net/npm/bootstrap@5.3.8/dist/css/bootstrap.min.css';
    public const BACKUP_OPTIONS = [
        'users' => true, 'anonymize' => false, 'role_assignments' => true, 'activities' => true, 'blocks' => true,
        'files' => true, 'filters' => true, 'comments' => true, 'badges' => true, 'calendarevents' => true,
        'userscompletion' => true, 'logs' => true, 'grade_histories' => true, 'questionbank' => true, 'groups' => true,
        'competencies' => true, 'customfield' => true, 'contentbankcontent' => true, 'xapistate' => true, 'legacyfiles' => true,
    ];

    public static function value(string $name, $default) {
        $value = get_config('local_coursemigrator', $name);
        return $value === false ? $default : $value;
    }

    public static function archive(): string {
        return rtrim(self::value('archivedirectory', self::ARCHIVE) ?: self::ARCHIVE, '/\\');
    }

    public static function directory_mode(): int {
        $mode = (string)self::value('archivemode', '0755');
        return preg_match('/\A0[0-7]{3}\z/', $mode) ? octdec($mode) : 0755;
    }

    public static function parse_origins(string $data): array {
        $decoded = json_decode($data, false, 512, JSON_THROW_ON_ERROR);
        if (!$decoded instanceof \stdClass) {
            throw new \InvalidArgumentException();
        }

        $origins = [];
        foreach ($decoded as $url => $origin) {
            $url = rtrim($url, '/');
            $parts = filter_var($url, FILTER_VALIDATE_URL) ? parse_url($url) : [];
            if (!in_array($parts['scheme'] ?? '', ['https', 'http'], true)
                    || isset($parts['user']) || isset($parts['query']) || isset($parts['fragment'])
                    || !is_string($origin->token ?? null) || trim($origin->token) === ''
                    || preg_match('/[\r\n]/', $origin->token)
                    || !is_string($origin->directory ?? null) || !str_starts_with($origin->directory, '/')
                    || preg_match('/[\x00-\x1f]/', $origin->directory) || isset($origins[$url])) {
                throw new \InvalidArgumentException();
            }
            $origins[$url] = ['token' => $origin->token, 'directory' => $origin->directory];
        }
        return $origins;
    }

    public static function origin(string $url): array {
        global $CFG;

        $stored = self::value('sftporigins', '');
        if ($stored !== '') {
            try {
                $origins = self::parse_origins(\core\encryption::decrypt($stored));
                if (isset($origins[$url])) {
                    return $origins[$url];
                }
            } catch (\moodle_exception | \JsonException | \InvalidArgumentException $e) {
                // Fail closed when the administrator's saved mapping cannot be read.
                return [];
            }
        }
        return $CFG->local_coursemigrator_sftp_origins[$url] ?? [];
    }

    public static function backup_options(): array {
        $options = [];
        foreach (self::BACKUP_OPTIONS as $name => $default) {
            $options[$name] = (bool)self::value('backup_' . $name, (int)$default);
        }
        return $options;
    }

    public static function configure_restore(\restore_plan $plan): void {
        $settings = [
            'users' => (bool)self::value('restoreusers', 1),
            'role_assignments' => (bool)self::value('restoreroles', 1),
            'enrolments' => match (self::value('restoreenrolments', 'never')) {
                'withusers' => \backup::ENROL_WITHUSERS,
                'always' => \backup::ENROL_ALWAYS,
                default => \backup::ENROL_NEVER,
            },
        ];
        foreach ($settings as $name => $value) {
            if ($plan->setting_exists($name)) {
                $plan->get_setting($name)->set_value($value);
            }
        }
    }
}
