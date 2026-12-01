<?php
namespace local_bosonancecoursemanager;

defined('MOODLE_INTERNAL') || die();

class site_policy_test extends \advanced_testcase {
    public function test_remote_writes_require_exact_configured_https_hostname(): void {
        global $CFG;

        $this->resetAfterTest();
        $CFG->wwwroot = 'https://courses.example.org';
        site_policy::require_write_host(true);

        try {
            site_policy::require_write_host(false);
            $this->fail('An unlisted remote hostname must not be writable.');
        } catch (\moodle_exception $exception) {
            $this->assertSame('writehostnotallowed', $exception->errorcode);
        }

        set_config('writehosts', "other.example.org\ncourses.example.org", 'local_bosonancecoursemanager');
        site_policy::require_write_host(false);

        set_config('writehosts', "courses.example.org\n*.example.org", 'local_bosonancecoursemanager');
        try {
            site_policy::require_write_host(false);
            $this->fail('Invalid allowlist entries must fail closed.');
        } catch (\moodle_exception $exception) {
            $this->assertSame('writehostsinvalid', $exception->errorcode);
        }

        set_config('writehosts', 'courses.example.org', 'local_bosonancecoursemanager');
        $CFG->wwwroot = 'https://sub.courses.example.org';
        try {
            site_policy::require_write_host(false);
            $this->fail('A parent hostname allowlist entry must not allow a subdomain.');
        } catch (\moodle_exception $exception) {
            $this->assertSame('writehostnotallowed', $exception->errorcode);
        }
    }

    public function test_localhost_writes_remain_available_and_remote_http_is_rejected(): void {
        global $CFG;

        $this->resetAfterTest();
        $CFG->wwwroot = 'http://localhost';
        site_policy::require_write_host(false);
        $CFG->wwwroot = 'http://127.0.0.2';
        site_policy::require_write_host(false);

        $CFG->wwwroot = 'http://courses.example.org';
        try {
            site_policy::require_write_host(true);
            $this->fail('Remote Moodle previews and writes must use HTTPS.');
        } catch (\moodle_exception $exception) {
            $this->assertSame('remotehttpsrequired', $exception->errorcode);
        }
    }
}
