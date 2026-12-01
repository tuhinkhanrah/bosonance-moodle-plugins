<?php
namespace local_bosonancecoursemanager;

defined('MOODLE_INTERNAL') || die();

class site_policy {
    public static function require_write_host(bool $dryrun): void {
        global $CFG;

        $url = parse_url($CFG->wwwroot);
        $host = strtolower($url['host'] ?? '');
        if (self::is_loopback($host)) {
            return;
        }
        if (($url['scheme'] ?? '') !== 'https' || !in_array($url['port'] ?? null, [null, 443], true)) {
            throw new \moodle_exception('remotehttpsrequired', 'local_bosonancecoursemanager');
        }
        if ($dryrun) {
            return;
        }

        $configured = (string)get_config('local_bosonancecoursemanager', 'writehosts');
        $entries = preg_split('/[\r\n,]+/', $configured, -1, PREG_SPLIT_NO_EMPTY);
        $hosts = [];
        foreach ($entries as $allowedhost) {
            $allowedhost = strtolower(trim($allowedhost));
            if (!self::valid_hostname($allowedhost)) {
                throw new \moodle_exception('writehostsinvalid', 'local_bosonancecoursemanager');
            }
            $hosts[] = $allowedhost;
        }
        if (in_array($host, $hosts, true)) {
            return;
        }

        throw new \moodle_exception('writehostnotallowed', 'local_bosonancecoursemanager');
    }

    private static function valid_hostname(string $host): bool {
        if ($host === '' || filter_var($host, FILTER_VALIDATE_IP)) {
            return false;
        }
        return (bool)preg_match(
            '/^(?=.{1,253}$)[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*$/D',
            $host
        );
    }

    private static function is_loopback(string $host): bool {
        if ($host === 'localhost') {
            return true;
        }
        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return explode('.', $host)[0] === '127';
        }
        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            return strtolower($host) === '::1';
        }
        return false;
    }
}
