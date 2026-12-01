<?php
namespace local_bosonancecoursemanager;

use core_external\external_api;
use local_bosonancecoursemanager\external\subject_adoption as endpoint;

defined('MOODLE_INTERNAL') || die();

class subject_adoption_test extends \advanced_testcase {
    private function fixture(): array {
        global $CFG, $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $CFG->wwwroot = 'http://localhost';
        require_once($CFG->dirroot . '/course/lib.php');
        $identity = 'neet-ug:ncert:class11:english';
        $idnumber = 'bcm:course:' . substr(hash('sha256', $identity), 0, 32);
        $course = $this->getDataGenerator()->create_course([
            'idnumber' => $idnumber, 'visible' => 0, 'format' => 'topics',
        ]);
        $DB->insert_record('local_bcm_courses', (object)[
            'courseid' => $course->id, 'identity' => $identity, 'idnumber' => $idnumber,
        ]);
        $section = course_create_section($course);
        course_update_section($course, $section, ['name' => 'Physics', 'visible' => 0]);
        return [$course, $section, [(int)$course->id, (int)$section->id, $identity, 'physics', str_repeat('a', 64)]];
    }

    private function call(array $params, bool $dryrun = true, string $hash = '', bool $approve = false): array {
        return external_api::clean_returnvalue(endpoint::execute_returns(),
            endpoint::execute(...array_merge($params, [$dryrun, $hash, $approve])));
    }

    public function test_mapping_empty_section_and_repeats(): void {
        global $DB;
        [$course, $section, $params] = $this->fixture();
        $preview = $this->call($params);
        $this->assertSame('adopt', $preview['action']);
        $this->assertSame(0, $preview['modulecount']);
        $this->assertFalse($DB->record_exists('local_bcm_subjects', ['courseid' => $course->id]));
        set_config('enablesubjectadoption', 1, 'local_bosonancecoursemanager');
        $sink = $this->redirectEvents();
        $this->assertSame('adopt', $this->call($params, false, $preview['planhash'], true)['action']);
        $events = $sink->get_events();
        $sink->close();
        $this->assertCount(1, $events);
        $this->assertInstanceOf(event\subject_adopted::class, $events[0]);
        $keep = $this->call($params);
        $this->assertSame('keep', $keep['action']);
        $this->assertSame('keep', $this->call($params, false, $keep['planhash'], true)['action']);
        $this->assertSame(1, $DB->count_records('local_bcm_subjects', ['courseid' => $course->id]));
        $chapterid = 'neet-ug:ncert:class11:physics:keph101';
        $moduleidentity = $chapterid . ':english';
        $chapter = primary_chapter::run((int)$course->id, str_repeat('b', 64), $chapterid, 'Units and Measurements',
            'bcm:chapter:' . substr(hash('sha256', $moduleidentity), 0, 32),
            'bcm:quiz:' . substr(hash('sha256', $moduleidentity), 0, 32), true, '', false);
        $this->assertSame('create', $chapter['action']);
        $this->assertSame((int)$section->id, $chapter['subjectsectionid']);
    }

    public function test_nonempty_section_cannot_be_implicitly_mapped(): void {
        global $DB;
        [$course, $section, $params] = $this->fixture();
        $page = $this->getDataGenerator()->create_module('page', [
            'course' => $course->id, 'section' => $section->section, 'name' => 'Existing',
        ]);
        try {
            $this->call($params);
            $this->fail('Existing activities require separate mapping');
        } catch (\moodle_exception $exception) {
            $this->assertSame('subjectadoptionconflict', $exception->errorcode);
        }
        $this->assertTrue($DB->record_exists('course_modules', ['id' => $page->cmid]));
        $this->assertFalse($DB->record_exists('local_bcm_subjects', ['courseid' => $course->id]));
    }

    public function test_explicit_populated_section_mapping_preserves_contents_and_rechecks_snapshot(): void {
        global $DB;
        [$course, $section, $params] = $this->fixture();
        $page = $this->getDataGenerator()->create_module('page', [
            'course' => $course->id, 'section' => $section->section, 'name' => 'Existing',
            'idnumber' => 'external-id',
        ]);
        $before = $DB->get_record('course_modules', ['id' => $page->cmid], '*', MUST_EXIST);
        $preview = endpoint::execute(...array_merge($params, [true, '', false, true]));
        $this->assertSame(1, $preview['modulecount']);
        set_config('enablesubjectadoption', 1, 'local_bosonancecoursemanager');
        $DB->set_field('page', 'name', 'Changed', ['id' => $page->id]);
        try {
            endpoint::execute(...array_merge($params, [false, $preview['planhash'], true, true]));
            $this->fail('Changed contents must invalidate the preview');
        } catch (\moodle_exception $exception) {
            $this->assertSame('pilotstale', $exception->errorcode);
        }
        $this->assertFalse($DB->record_exists('local_bcm_subjects', ['courseid' => $course->id]));
        $preview = endpoint::execute(...array_merge($params, [true, '', false, true]));
        $result = endpoint::execute(...array_merge($params, [false, $preview['planhash'], true, true]));
        $this->assertSame('adopt', $result['action']);
        $this->assertEquals($before, $DB->get_record('course_modules', ['id' => $page->cmid], '*', MUST_EXIST));
        $this->assertSame('Changed', $DB->get_field('page', 'name', ['id' => $page->id]));
    }

    public function test_disabled_unapproved_and_stale_writes_are_rejected(): void {
        global $DB;
        [$course, $section, $params] = $this->fixture();
        $preview = $this->call($params);
        try {
            $this->call($params, false, $preview['planhash'], true);
            $this->fail('Disabled subject adoption must fail');
        } catch (\moodle_exception $exception) {
            $this->assertSame('subjectadoptiondisabled', $exception->errorcode);
        }
        set_config('enablesubjectadoption', 1, 'local_bosonancecoursemanager');
        try {
            $this->call($params, false, $preview['planhash']);
            $this->fail('Subject adoption needs explicit approval');
        } catch (\moodle_exception $exception) {
            $this->assertSame('subjectadoptionapproval', $exception->errorcode);
        }
        $DB->set_field('course_sections', 'summary', 'Changed', ['id' => $section->id]);
        try {
            $this->call($params, false, $preview['planhash'], true);
            $this->fail('Changed section must invalidate preview');
        } catch (\moodle_exception $exception) {
            $this->assertSame('pilotstale', $exception->errorcode);
        }
        $this->assertFalse($DB->record_exists('local_bcm_subjects', ['courseid' => $course->id]));
    }

    public function test_wrong_course_identity_and_existing_section_mapping_are_rejected(): void {
        global $DB;
        [$course, $section, $params] = $this->fixture();
        $otheridentity = $params;
        $otheridentity[2] = 'jee-main:syllabus:class11:english';
        try {
            $this->call($otheridentity);
            $this->fail('Course identity must match');
        } catch (\moodle_exception $exception) {
            $this->assertSame('subjectadoptionconflict', $exception->errorcode);
        }
        $DB->insert_record('local_bcm_subjects', (object)[
            'courseid' => $course->id, 'sectionid' => $section->id, 'subjectkey' => 'chemistry',
        ]);
        $this->expectExceptionMessage(get_string('subjectadoptionconflict', 'local_bosonancecoursemanager'));
        $this->call($params);
    }

    public function test_section_must_be_hidden_and_belong_to_course(): void {
        global $DB;
        [, $section, $params] = $this->fixture();
        $DB->set_field('course_sections', 'visible', 1, ['id' => $section->id]);
        $this->expectExceptionMessage(get_string('subjectadoptionconflict', 'local_bosonancecoursemanager'));
        $this->call($params);
    }

    public function test_assessment_section_mapping_is_class12_only(): void {
        global $DB;
        [$class11, $section, $params] = $this->fixture();
        $params[3] = 'assessment:previous-year-papers';
        try {
            $this->call($params);
            $this->fail('Class 11 must not adopt an assessment section');
        } catch (\moodle_exception $exception) {
            $this->assertSame('subjectadoptionconflict', $exception->errorcode);
        }
        $identity = 'neet-ug:ncert:class12:english';
        $idnumber = 'bcm:course:' . substr(hash('sha256', $identity), 0, 32);
        $course = $this->getDataGenerator()->create_course([
            'idnumber' => $idnumber, 'visible' => 0, 'format' => 'topics',
        ]);
        $DB->insert_record('local_bcm_courses', (object)[
            'courseid' => $course->id, 'identity' => $identity, 'idnumber' => $idnumber,
        ]);
        $section = course_create_section($course);
        course_update_section($course, $section, ['name' => 'Previous Year Papers', 'visible' => 0]);
        $params = [(int)$course->id, (int)$section->id, $identity, 'assessment:previous-year-papers', str_repeat('a', 64)];
        $preview = $this->call($params);
        set_config('enablesubjectadoption', 1, 'local_bosonancecoursemanager');
        $this->assertSame('adopt', $this->call($params, false, $preview['planhash'], true)['action']);
        $this->assertTrue($DB->record_exists('local_bcm_subjects', [
            'courseid' => $course->id, 'sectionid' => $section->id, 'subjectkey' => 'assessment:previous-year-papers',
        ]));
    }
}
