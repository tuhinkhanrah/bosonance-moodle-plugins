<?php
namespace local_bosonancecoursemanager;

use core_external\external_api;
use local_bosonancecoursemanager\external\managed_delete as endpoint;

defined('MOODLE_INTERNAL') || die();

class managed_delete_test extends \advanced_testcase {
    private function fixture(): array {
        global $CFG, $DB;

        $this->resetAfterTest();
        $this->setAdminUser();
        $CFG->wwwroot = 'http://localhost';
        $category = $this->getDataGenerator()->create_category(['name' => 'Managed deletion test']);
        $course = $this->getDataGenerator()->create_course([
            'category' => $category->id, 'idnumber' => 'bcm:course:delete-test', 'visible' => 0,
        ]);
        $DB->insert_record('local_bcm_courses', (object)[
            'courseid' => $course->id, 'identity' => 'delete-test', 'idnumber' => $course->idnumber,
            'ownership' => 'created',
        ]);
        $module = $this->getDataGenerator()->create_module('page', [
            'course' => $course->id, 'name' => 'Managed page', 'idnumber' => 'bcm:page:delete-test',
        ]);
        return [$course, $module];
    }

    private function params(\stdClass $course, \stdClass $module): array {
        global $DB;

        $cm = $DB->get_record('course_modules', ['id' => $module->cmid], '*', MUST_EXIST);
        return [
            (int)$course->id, $course->idnumber, 'module', (int)$module->cmid, 'Managed page',
            $cm->idnumber, 'page',
        ];
    }

    private function call(array $params, bool $dryrun = true, string $hash = '',
            bool $confirm = false, bool $allowpopulated = false): array {
        return external_api::clean_returnvalue(endpoint::execute_returns(),
            endpoint::execute(...array_merge($params, [$dryrun, $hash, $confirm, $allowpopulated])));
    }

    public function test_preview_is_exact_and_apply_requires_fresh_hash_and_enabled_setting(): void {
        global $DB;

        [$course, $module] = $this->fixture();
        $params = $this->params($course, $module);
        $preview = $this->call($params);
        $this->assertTrue($preview['dryrun']);
        $this->assertSame((int)$course->id, $preview['courseid']);
        $this->assertSame((int)$module->cmid, $preview['targetid']);
        $this->assertSame('Managed page', $preview['targetname']);
        $this->assertSame('bcm:page:delete-test', $preview['targetidnumber']);
        $this->assertSame(1, $preview['modulecount']);
        $this->assertTrue($DB->record_exists('course_modules', ['id' => $module->cmid]));

        set_config('enablemanageddeletes', 1, 'local_bosonancecoursemanager');
        try {
            $this->call($params, false, str_repeat('0', 64), true);
            $this->fail('A stale deletion preview must be refused');
        } catch (\moodle_exception $exception) {
            $this->assertSame('pilotstale', $exception->errorcode);
        }
        $this->assertTrue($DB->record_exists('course_modules', ['id' => $module->cmid]));

        $result = $this->call($params, false, $preview['planhash'], true);
        $this->assertFalse($result['dryrun']);
        $this->assertFalse($DB->record_exists('course_modules', ['id' => $module->cmid]));
    }

    public function test_deletion_is_disabled_by_default_and_requires_confirmation(): void {
        global $DB;

        [$course, $module] = $this->fixture();
        $params = $this->params($course, $module);
        $preview = $this->call($params);
        try {
            $this->call($params, false, $preview['planhash'], true);
            $this->fail('Deletion must be disabled by default');
        } catch (\moodle_exception $exception) {
            $this->assertSame('manageddeletedisabled', $exception->errorcode);
        }
        set_config('enablemanageddeletes', 1, 'local_bosonancecoursemanager');
        try {
            $this->call($params, false, $preview['planhash']);
            $this->fail('Deletion requires explicit confirmation');
        } catch (\moodle_exception $exception) {
            $this->assertSame('manageddeleteapproval', $exception->errorcode);
        }
        $this->assertTrue($DB->record_exists('course_modules', ['id' => $module->cmid]));
    }

    public function test_whole_course_deletion_requires_populated_acknowledgement_and_cleans_mapping(): void {
        global $DB;

        [$course, $module] = $this->fixture();
        $cm = $DB->get_record('course_modules', ['id' => $module->cmid], '*', MUST_EXIST);
        $DB->insert_record('local_bcm_modules', (object)[
            'courseid' => $course->id, 'cmid' => $cm->id, 'identity' => 'mapped-for-test',
            'nativeidnumber' => $cm->idnumber, 'modname' => 'page', 'sectionid' => $cm->section,
        ]);
        try {
            $this->call($this->params($course, $module));
            $this->fail('Individual deletes must not leave mappings behind');
        } catch (\moodle_exception $exception) {
            $this->assertSame('moduleadoptiondeleteblocked', $exception->errorcode);
        }
        $params = [(int)$course->id, $course->idnumber, 'course', 0, $course->fullname, '', ''];
        $preview = $this->call($params, true, '', false, true);
        $this->assertTrue($preview['requiresacknowledgement']);
        $this->assertSame(1, $preview['modulecount']);
        set_config('enablemanageddeletes', 1, 'local_bosonancecoursemanager');
        $result = $this->call($params, false, $preview['planhash'], true, true);
        $this->assertFalse($result['dryrun']);
        $this->assertFalse($DB->record_exists('course', ['id' => $course->id]));
        $this->assertFalse($DB->record_exists('local_bcm_courses', ['courseid' => $course->id]));
        $this->assertFalse($DB->record_exists('local_bcm_modules', ['courseid' => $course->id]));
    }

    public function test_section_deletion_covers_its_modules_and_requires_acknowledgement(): void {
        global $DB;

        [$course] = $this->fixture();
        $section = $DB->get_record('course_sections', ['course' => $course->id, 'section' => 1], '*', MUST_EXIST);
        course_update_section($course, $section, ['name' => 'Managed section']);
        $module = $this->getDataGenerator()->create_module('page', [
            'course' => $course->id, 'section' => 1, 'name' => 'Section page',
        ]);
        $section = $DB->get_record('course_sections', ['course' => $course->id, 'section' => 1], '*', MUST_EXIST);
        $params = [(int)$course->id, $course->idnumber, 'section', (int)$section->id, 'Managed section', '', ''];
        $preview = $this->call($params);
        $this->assertSame(1, $preview['modulecount']);
        $this->assertTrue($preview['requiresacknowledgement']);
        set_config('enablemanageddeletes', 1, 'local_bosonancecoursemanager');
        try {
            $this->call($params, false, $preview['planhash'], true);
            $this->fail('Deleting populated sections requires explicit acknowledgement');
        } catch (\moodle_exception $exception) {
            $this->assertSame('manageddeletepopulated', $exception->errorcode);
        }
        $preview = $this->call($params, true, '', false, true);
        $result = $this->call($params, false, $preview['planhash'], true, true);
        $this->assertFalse($result['dryrun']);
        $this->assertFalse($DB->record_exists('course_sections', ['id' => $section->id]));
        $this->assertFalse($DB->record_exists('course_modules', ['id' => $module->cmid]));
    }

    public function test_subsection_deletion_counts_and_removes_nested_activity(): void {
        global $DB;

        [$course] = $this->fixture();
        $subsection = $this->getDataGenerator()->create_module('subsection', [
            'course' => $course->id, 'section' => 1, 'name' => 'Managed subsection',
            'idnumber' => 'bcm:subsection:test',
        ]);
        $childsection = get_fast_modinfo($course)->get_section_info_by_component(
            'mod_subsection', $subsection->id);
        $childmodule = $this->getDataGenerator()->create_module('page', [
            'course' => $course->id, 'section' => $childsection->sectionnum, 'name' => 'Nested page',
        ]);
        $cm = $DB->get_record('course_modules', ['id' => $subsection->cmid], '*', MUST_EXIST);
        $params = [(int)$course->id, $course->idnumber, 'module', (int)$subsection->cmid,
            'Managed subsection', (string)$cm->idnumber, 'subsection'];
        $preview = $this->call($params, true, '', false, true);
        $this->assertSame(2, $preview['modulecount']);
        $this->assertTrue($preview['requiresacknowledgement']);
        set_config('enablemanageddeletes', 1, 'local_bosonancecoursemanager');
        $result = $this->call($params, false, $preview['planhash'], true, true);
        $this->assertFalse($result['dryrun']);
        $this->assertFalse($DB->record_exists('course_modules', ['id' => $subsection->cmid]));
        $this->assertFalse($DB->record_exists('course_modules', ['id' => $childmodule->cmid]));
    }
}
