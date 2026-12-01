<?php
namespace local_bosonancecoursemanager;

use core_external\external_api;
use local_bosonancecoursemanager\external\course_shell;

defined('MOODLE_INTERNAL') || die();

class course_shell_test extends \advanced_testcase {
    private function category_path(): array {
        $identities = [
            ['online-test-series', 'Online Test Series'],
            ['exam:neet-ug', '🩺NEET (UG)'],
            ['class:neet-ug:11', '🟢Class 11'],
        ];
        return array_map(static function(array $node): array {
            return [
                'identity' => $node[0],
                'idnumber' => 'bcm:category:' . substr(hash('sha256', $node[0]), 0, 32),
                'name' => $node[1],
            ];
        }, $identities);
    }

    private function params(array $categorypath, int $courseid = 0): array {
        $identity = 'neet-ug:ncert:class11:english';
        return [$categorypath, $courseid, $identity, 'bcm:course:' . substr(hash('sha256', $identity), 0, 32),
            'NEET Class 11 (English)', 'NEET-C11-LOCAL', str_repeat('a', 64)];
    }

    private function call(array $params, bool $dryrun = true, string $hash = '', bool $allowupdate = false): array {
        return external_api::clean_returnvalue(course_shell::execute_returns(),
            course_shell::execute(...array_merge($params, [$dryrun, $hash, $allowupdate])));
    }

    private function setup_fixture(): array {
        global $CFG;
        $this->resetAfterTest();
        $this->setAdminUser();
        $CFG->wwwroot = 'http://localhost';
        return $this->category_path();
    }

    public function test_create_update_and_keep_require_ownership_and_review(): void {
        global $DB;
        $categorypath = $this->setup_fixture();
        $params = $this->params($categorypath);
        $count = $DB->count_records('course');
        $categorycount = $DB->count_records('course_categories');
        $preview = $this->call($params);
        $this->assertSame('create', $preview['action']);
        $this->assertSame(0, $preview['courseid']);
        $this->assertSame(0, $preview['categoryid']);
        $this->assertSame(['create', 'create', 'create'],
            array_column($preview['categories'], 'action'));
        $this->assertSame($count, $DB->count_records('course'));
        $this->assertSame($categorycount, $DB->count_records('course_categories'));
        set_config('enablecourseshell', 1, 'local_bosonancecoursemanager');
        $created = $this->call($params, false, $preview['planhash']);
        $this->assertSame('create', $created['action']);
        $this->assertSame($count + 1, $DB->count_records('course'));
        $this->assertSame($categorycount + count($categorypath), $DB->count_records('course_categories'));
        $this->assertSame($categorypath[array_key_last($categorypath)]['idnumber'],
            $DB->get_field('course_categories', 'idnumber', ['id' => $created['categoryid']]));
        $parentid = (int)\core_course_category::top()->id;
        foreach ($created['categories'] as $index => $category) {
            $this->assertSame($parentid, $category['parentid']);
            $this->assertSame($categorypath[$index]['name'],
                $DB->get_field('course_categories', 'name', ['id' => $category['categoryid']]));
            $parentid = $category['categoryid'];
        }
        $this->assertTrue($DB->record_exists('local_bcm_courses', [
            'courseid' => $created['courseid'], 'identity' => $params[2], 'idnumber' => $params[3],
        ]));
        $course = $DB->get_record('course', ['id' => $created['courseid']], '*', MUST_EXIST);
        $this->assertSame($created['categoryid'], (int)$course->category);
        $this->assertSame('0', (string)$course->visible);
        $this->assertSame('topics', $course->format);
        $params[1] = $created['courseid'];
        $keep = $this->call($params);
        $this->assertSame('keep', $keep['action']);
        $this->assertSame('keep', $this->call($params, false, $keep['planhash'])['action']);
        $params[4] = 'Updated NEET Class 11';
        $update = $this->call($params);
        $this->assertSame('update', $update['action']);
        $this->assertSame('NEET Class 11 (English)', $update['currentfullname']);
        $this->assertSame($params[4], $update['fullname']);
        try {
            $this->call($params, false, $update['planhash']);
            $this->fail('Update approval is required');
        } catch (\moodle_exception $exception) {
            $this->assertSame('courseshellupdateapproval', $exception->errorcode);
        }
        $this->assertSame('update', $this->call($params, false, $update['planhash'], true)['action']);
        $this->assertSame($params[4], $DB->get_field('course', 'fullname', ['id' => $created['courseid']]));
        $this->assertSame('keep', $this->call($params)['action']);
    }

    public function test_existing_unowned_and_colliding_courses_are_never_adopted(): void {
        $categorypath = $this->setup_fixture();
        $params = $this->params($categorypath);
        $categoryid = (int)\core_course_category::get_default()->id;
        $existing = $this->getDataGenerator()->create_course([
            'category' => $categoryid, 'idnumber' => $params[3], 'shortname' => $params[5], 'visible' => 0,
        ]);
        foreach ([0, (int)$existing->id] as $courseid) {
            $params[1] = $courseid;
            try {
                $this->call($params);
                $this->fail('Unowned course must be rejected');
            } catch (\moodle_exception $exception) {
                $this->assertSame('courseshellconflict', $exception->errorcode);
            }
        }
    }

    public function test_unmanaged_same_name_category_is_not_adopted(): void {
        global $DB;
        $categorypath = $this->setup_fixture();
        $params = $this->params($categorypath);
        $this->getDataGenerator()->create_category([
            'name' => mb_strtolower($categorypath[0]['name']),
            'parent' => (int)\core_course_category::top()->id,
        ]);
        $categorycount = $DB->count_records('course_categories');
        try {
            $this->call($params);
            $this->fail('Unmanaged category must not be adopted');
        } catch (\moodle_exception $exception) {
            $this->assertSame('courseshellconflict', $exception->errorcode);
            $this->assertSame($categorycount, $DB->count_records('course_categories'));
            $this->assertFalse($DB->record_exists('local_bcm_courses', ['idnumber' => $params[3]]));
        }
    }

    public function test_existing_root_and_children_are_reused_for_another_course(): void {
        global $DB;
        $categorypath = $this->setup_fixture();
        $params = $this->params($categorypath);
        $preview = $this->call($params);
        set_config('enablecourseshell', 1, 'local_bosonancecoursemanager');
        $created = $this->call($params, false, $preview['planhash']);
        $categorycount = $DB->count_records('course_categories');
        $params[2] = 'neet-ug:ncert:class11:english+bengali';
        $params[3] = 'bcm:course:' . substr(hash('sha256', $params[2]), 0, 32);
        $params[4] = 'NEET Class 11 (English + Bengali)';
        $params[5] = 'NEET-C11-BN-LOCAL';
        $next = $this->call($params);
        $this->assertSame(['keep', 'keep', 'keep'], array_column($next['categories'], 'action'));
        $this->assertSame(0, $next['categories'][0]['parentid']);
        $this->assertSame($created['categoryid'], $next['categoryid']);
        $second = $this->call($params, false, $next['planhash']);
        $this->assertSame($created['categoryid'], $second['categoryid']);
        $this->assertSame($categorycount, $DB->count_records('course_categories'));
    }

    public function test_stale_plan_and_disabled_writes_fail_without_creation(): void {
        global $DB;
        $categorypath = $this->setup_fixture();
        $params = $this->params($categorypath);
        $preview = $this->call($params);
        try {
            $this->call($params, false, $preview['planhash']);
            $this->fail('Disabled writes must fail');
        } catch (\moodle_exception $exception) {
            $this->assertSame('courseshelldisabled', $exception->errorcode);
        }
        set_config('enablecourseshell', 1, 'local_bosonancecoursemanager');
        $params[4] = 'Changed after preview';
        try {
            $this->call($params, false, $preview['planhash']);
            $this->fail('Stale plan must fail');
        } catch (\moodle_exception $exception) {
            $this->assertSame('pilotstale', $exception->errorcode);
        }
        $this->assertFalse($DB->record_exists('local_bcm_courses', ['idnumber' => $params[3]]));
    }

    public function test_owned_course_with_enrolment_is_rejected(): void {
        $categorypath = $this->setup_fixture();
        $params = $this->params($categorypath);
        $preview = $this->call($params);
        set_config('enablecourseshell', 1, 'local_bosonancecoursemanager');
        $params[1] = $this->call($params, false, $preview['planhash'])['courseid'];
        $user = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($user->id, $params[1]);
        $this->expectExceptionMessage(get_string('courseshellconflict', 'local_bosonancecoursemanager'));
        $this->call($params);
    }

    public function test_remote_preview_is_readonly_and_non_admin_is_rejected(): void {
        global $CFG;
        $categorypath = $this->setup_fixture();
        $params = $this->params($categorypath);
        $CFG->wwwroot = 'https://example.invalid';
        $preview = $this->call($params);
        $this->assertTrue($preview['dryrun']);
        $this->assertSame('create', $preview['action']);
        $CFG->wwwroot = 'http://localhost';
        $this->setUser($this->getDataGenerator()->create_user());
        $this->expectExceptionMessage(get_string('adminrequired', 'local_bosonancecoursemanager'));
        $this->call($params);
    }

    public function test_create_plan_is_invalidated_by_category_drift(): void {
        global $DB;
        $categorypath = $this->setup_fixture();
        $params = $this->params($categorypath);
        $preview = $this->call($params);
        set_config('enablecourseshell', 1, 'local_bosonancecoursemanager');
        $first = $categorypath[0];
        \core_course_category::create((object)[
            'name' => $first['name'], 'idnumber' => $first['idnumber'],
            'parent' => (int)\core_course_category::top()->id, 'visible' => 1,
        ]);
        $this->expectExceptionMessage(get_string('pilotstale', 'local_bosonancecoursemanager'));
        $this->call($params, false, $preview['planhash']);
    }

    public function test_missing_category_context_fails_without_creating_it(): void {
        global $DB;
        $categorypath = $this->setup_fixture();
        $params = $this->params($categorypath);
        $parentid = (int)\core_course_category::top()->id;
        foreach ($categorypath as $node) {
            $category = \core_course_category::create((object)[
                'name' => $node['name'], 'idnumber' => $node['idnumber'],
                'parent' => $parentid, 'visible' => 1,
            ]);
            $parentid = (int)$category->id;
        }
        $context = \context_coursecat::instance($parentid);
        $DB->delete_records('context', ['id' => $context->id]);
        \context_helper::reset_caches();
        $count = $DB->count_records('context');
        try {
            $this->call($params);
            $this->fail('Missing context must fail');
        } catch (\moodle_exception $exception) {
            $this->assertSame('courseshellconflict', $exception->errorcode);
            $this->assertSame($count, $DB->count_records('context'));
        }
    }

    public function test_missing_course_context_fails_without_creating_it(): void {
        global $DB;
        $categorypath = $this->setup_fixture();
        $params = $this->params($categorypath);
        $preview = $this->call($params);
        set_config('enablecourseshell', 1, 'local_bosonancecoursemanager');
        $params[1] = $this->call($params, false, $preview['planhash'])['courseid'];
        $context = \context_course::instance($params[1]);
        $DB->delete_records('context', ['id' => $context->id]);
        \context_helper::reset_caches();
        $count = $DB->count_records('context');
        try {
            $this->call($params);
            $this->fail('Missing context must fail');
        } catch (\moodle_exception $exception) {
            $this->assertSame('courseshellconflict', $exception->errorcode);
            $this->assertSame($count, $DB->count_records('context'));
        }
    }
}
