<?php
namespace local_bosonanceboostunion;

defined('MOODLE_INTERNAL') || die();

class access {
    public static function require_admin(): void {
        \core_external\external_api::validate_context(\context_system::instance());
        if (!is_siteadmin()) {
            throw new \moodle_exception('adminrequired', 'local_bosonanceboostunion');
        }
        require_capability('moodle/site:config', \context_system::instance());
        require_capability('theme/boost_union:configure', \context_system::instance());
        require_capability('local/bosonanceboostunion:manage', \context_system::instance());
    }

    public static function require_writes(bool $backupconfirmed): void {
        global $CFG;
        if (!get_config('local_bosonanceboostunion', 'enablewrites')) {
            throw new \moodle_exception('writesdisabled', 'local_bosonanceboostunion');
        }
        if (!$backupconfirmed) {
            throw new \moodle_exception('backuprequired', 'local_bosonanceboostunion');
        }
        $host = strtolower((string)parse_url($CFG->wwwroot, PHP_URL_HOST));
        if (!in_array($host, ['localhost', '127.0.0.1', '[::1]'], true)
                && parse_url($CFG->wwwroot, PHP_URL_SCHEME) !== 'https') {
            throw new \moodle_exception('httpsrequired', 'local_bosonanceboostunion');
        }
    }
}
