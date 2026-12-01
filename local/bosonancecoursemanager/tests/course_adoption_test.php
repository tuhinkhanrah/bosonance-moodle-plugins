<?php
namespace local_bosonancecoursemanager;

use core_external\external_api;
use local_bosonancecoursemanager\external\course_adoption as endpoint;

defined('MOODLE_INTERNAL') || die();

class course_adoption_test extends \advanced_testcase {
    private function fixture(): array {
        global $CFG;
        $this->resetAfterTest();
        $this->setAdminUser();
        $CFG->wwwroot = 'http://localhost';
        $root = $this->getDataGenerator()->create_category(['name' => 'Online Test Series', 'idnumber' => 'native-root']);
        $leaf = $this->getDataGenerator()->create_category([
            'name' => 'Class 11', 'parent' => $root->id, 'idnumber' => 'native-leaf',
        ]);
        $course = $this->getDataGenerator()->create_course([
            'category' => $leaf->id, 'idnumber' => 'native-course', 'visible' => 0, 'format' => 'topics',
        ]);
        $params = [(int)$course->id, 'neet-ug:ncert:class11:english', 'native-course', 'Proposed Course',
            str_repeat('a', 64), [
                ['categoryid' => (int)$root->id, 'name' => 'Online Test Series'],
                ['categoryid' => (int)$leaf->id, 'name' => 'Class 11'],
            ]];
        return [$course, $root, $leaf, $params];
    }

    private function call(array $params, bool $dryrun = true, string $hash = '', bool $approve = false): array {
        return external_api::clean_returnvalue(endpoint::execute_returns(),
            endpoint::execute(...array_merge($params, [$dryrun, $hash, $approve])));
    }

    public function test_reviewed_adoption_preserves_native_identity_and_does_not_adopt_contents(): void {
        global $DB;
        [$course, $root, $leaf, $params] = $this->fixture();
        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id]);
        $preview = $this->call($params);
        $this->assertSame('adopt', $preview['action']);
        $this->assertSame(1, $preview['modulecount']);
        $this->assertFalse($DB->record_exists('local_bcm_courses', ['courseid' => $course->id]));
        set_config('enablecourseadoption', 1, 'local_bosonancecoursemanager');
        $sink = $this->redirectEvents();
        $result = $this->call($params, false, $preview['planhash'], true);
        $events = $sink->get_events();
        $sink->close();
        $this->assertCount(1, $events);
        $this->assertInstanceOf(event\course_adopted::class, $events[0]);
        $this->assertSame('adopt', $result['action']);
        $this->assertSame('native-course', $DB->get_field('course', 'idnumber', ['id' => $course->id]));
        $this->assertSame('native-root', $DB->get_field('course_categories', 'idnumber', ['id' => $root->id]));
        $this->assertSame('native-leaf', $DB->get_field('course_categories', 'idnumber', ['id' => $leaf->id]));
        $this->assertSame(0, $DB->count_records('local_bcm_subjects', ['courseid' => $course->id]));
        $this->assertTrue($DB->record_exists('course_modules', ['id' => $page->cmid]));
        $this->assertSame((int)$course->id, (int)primary_chapter::guard_course($course->id)->id);
        $keep = $this->call($params);
        $this->assertSame('keep', $keep['action']);
        $this->assertSame('keep', $this->call($params, false, $keep['planhash'], true)['action']);
        $DB->set_field('course', 'idnumber', 'changed', ['id' => $course->id]);
        $this->expectExceptionMessage(get_string('primarychapterconflict', 'local_bosonancecoursemanager'));
        primary_chapter::guard_course($course->id);
    }

    public function test_disabled_unapproved_and_stale_adoption_are_rejected(): void {
        global $DB;
        [$course, , , $params] = $this->fixture();
        $preview = $this->call($params);
        try {
            $this->call($params, false, $preview['planhash'], true);
            $this->fail('Adoption must be disabled by default');
        } catch (\moodle_exception $exception) {
            $this->assertSame('courseadoptiondisabled', $exception->errorcode);
        }
        set_config('enablecourseadoption', 1, 'local_bosonancecoursemanager');
        try {
            $this->call($params, false, $preview['planhash']);
            $this->fail('Adoption requires approval');
        } catch (\moodle_exception $exception) {
            $this->assertSame('courseadoptionapproval', $exception->errorcode);
        }
        $DB->set_field('course', 'fullname', 'Changed Course', ['id' => $course->id]);
        try {
            $this->call($params, false, $preview['planhash'], true);
            $this->fail('Changed course must invalidate the preview');
        } catch (\moodle_exception $exception) {
            $this->assertSame('pilotstale', $exception->errorcode);
        }
        $this->assertFalse($DB->record_exists('local_bcm_courses', ['courseid' => $course->id]));
        $this->assertFalse($DB->record_exists('local_bcm_adoptions', ['courseid' => $course->id]));
    }

    public function test_category_mapping_and_enrolments_are_checked(): void {
        [$course, , , $params] = $this->fixture();
        $bad = $params;
        $bad[5][1]['name'] = 'Wrong Category';
        try {
            $this->call($bad);
            $this->fail('A wrong category name must be rejected');
        } catch (\moodle_exception $exception) {
            $this->assertSame('courseadoptionconflict', $exception->errorcode);
        }
        $this->getDataGenerator()->enrol_user($this->getDataGenerator()->create_user()->id, $course->id);
        $this->expectExceptionMessage(get_string('courseadoptionconflict', 'local_bosonancecoursemanager'));
        $this->call($params);
    }

    public function test_quiz_attempts_block_adoption_even_without_enrolment(): void {
        global $CFG;
        [$course, , , $params] = $this->fixture();
        $quiz = $this->getDataGenerator()->create_module('quiz', ['course' => $course->id, 'grade' => 0]);
        require_once($CFG->dirroot . '/mod/quiz/locallib.php');
        $generator = $this->getDataGenerator()->get_plugin_generator('core_question');
        $category = $generator->create_question_category();
        $question = $generator->create_question('truefalse', null, ['category' => $category->id]);
        quiz_add_quiz_question($question->id, $quiz);
        $this->getDataGenerator()->get_plugin_generator('mod_quiz')->create_attempt(
            $quiz->id, $this->getDataGenerator()->create_user()->id);
        $this->expectExceptionMessage(get_string('courseadoptionconflict', 'local_bosonancecoursemanager'));
        $this->call($params);
    }

    public function test_category_ancestry_drift_revokes_managed_access(): void {
        global $DB;
        [$course, , $leaf, $params] = $this->fixture();
        set_config('enablecourseadoption', 1, 'local_bosonancecoursemanager');
        $this->call($params, false, $this->call($params)['planhash'], true);
        $DB->set_field('course_categories', 'path', '/999/' . $leaf->id, ['id' => $leaf->id]);
        $this->expectExceptionMessage(get_string('primarychapterconflict', 'local_bosonancecoursemanager'));
        primary_chapter::guard_course($course->id);
    }

    public function test_missing_adoption_record_never_becomes_created_ownership(): void {
        global $DB;
        [$course, , , $params] = $this->fixture();
        $params[2] = 'bcm:course:' . substr(hash('sha256', $params[1]), 0, 32);
        $DB->set_field('course', 'idnumber', $params[2], ['id' => $course->id]);
        set_config('enablecourseadoption', 1, 'local_bosonancecoursemanager');
        $this->call($params, false, $this->call($params)['planhash'], true);
        $DB->delete_records('local_bcm_adoptions', ['courseid' => $course->id]);
        $this->expectExceptionMessage(get_string('primarychapterconflict', 'local_bosonancecoursemanager'));
        primary_chapter::guard_course($course->id);
    }

    public function test_guard_ignores_stale_global_course_metadata(): void {
        global $COURSE, $DB;
        [$course, , , $params] = $this->fixture();
        set_config('enablecourseadoption', 1, 'local_bosonancecoursemanager');
        $this->call($params, false, $this->call($params)['planhash'], true);
        $COURSE = clone $course;
        $DB->set_field('course', 'idnumber', 'changed', ['id' => $course->id]);
        $this->expectExceptionMessage(get_string('primarychapterconflict', 'local_bosonancecoursemanager'));
        primary_chapter::guard_course($course->id);
    }

    public function test_existing_identity_and_pilot_course_cannot_be_adopted(): void {
        global $DB;
        [, , , $params] = $this->fixture();
        $another = $this->getDataGenerator()->create_course(['visible' => 0, 'format' => 'topics']);
        $DB->insert_record('local_bcm_courses', (object)[
            'courseid' => $another->id, 'identity' => $params[1],
            'idnumber' => 'bcm:course:' . substr(hash('sha256', $params[1]), 0, 32),
        ]);
        try {
            $this->call($params);
            $this->fail('A course identity cannot be mapped twice');
        } catch (\moodle_exception $exception) {
            $this->assertSame('courseadoptionconflict', $exception->errorcode);
        }
        $params[2] = shared_quiz::COURSE_IDNUMBER;
        $this->expectExceptionMessage(get_string('courseadoptioninvalid', 'local_bosonancecoursemanager'));
        $this->call($params);
    }

    public function test_unowned_course_with_existing_subject_mapping_is_rejected(): void {
        global $DB;
        [$course, , , $params] = $this->fixture();
        $section = $DB->get_record('course_sections', ['course' => $course->id, 'section' => 0], '*', MUST_EXIST);
        $DB->insert_record('local_bcm_subjects', (object)[
            'courseid' => $course->id, 'sectionid' => $section->id, 'subjectkey' => 'physics',
        ]);
        $this->expectExceptionMessage(get_string('courseadoptionconflict', 'local_bosonancecoursemanager'));
        $this->call($params);
    }

    public function test_blank_native_idnumber_is_preserved(): void {
        global $DB;
        [$course, , , $params] = $this->fixture();
        $DB->set_field('course', 'idnumber', '', ['id' => $course->id]);
        $params[2] = '';
        set_config('enablecourseadoption', 1, 'local_bosonancecoursemanager');
        $this->call($params, false, $this->call($params)['planhash'], true);
        $this->assertSame('', $DB->get_field('course', 'idnumber', ['id' => $course->id]));
        $this->assertSame((int)$course->id, (int)primary_chapter::guard_course($course->id)->id);
    }

    public function test_adopted_course_supports_managed_chapter_create_and_repeat(): void {
        global $DB;
        [$course, , , $params] = $this->fixture();
        $page = $this->getDataGenerator()->create_module('page', ['course' => $course->id, 'name' => 'Unmanaged']);
        set_config('enablecourseadoption', 1, 'local_bosonancecoursemanager');
        $this->call($params, false, $this->call($params)['planhash'], true);
        set_config('enableprimarystructure', 1, 'local_bosonancecoursemanager');
        $chapterid = 'neet-ug:ncert:class11:physics:keph101';
        $moduleidentity = $chapterid . ':english';
        $args = [(int)$course->id, str_repeat('b', 64), $chapterid, 'Units and Measurements',
            'bcm:chapter:' . substr(hash('sha256', $moduleidentity), 0, 32),
            'bcm:quiz:' . substr(hash('sha256', $moduleidentity), 0, 32)];
        $preview = primary_chapter::run(...array_merge($args, [true, '', false]));
        $created = primary_chapter::run(...array_merge($args, [false, $preview['planhash'], false]));
        $this->assertSame('create', $created['action']);
        $this->assertSame('keep', primary_chapter::run(...array_merge($args, [true, '', false]))['action']);
        $this->assertSame('native-course', $DB->get_field('course', 'idnumber', ['id' => $course->id]));
        $this->assertTrue($DB->record_exists('course_modules', ['id' => $page->cmid]));
    }

    public function test_adopted_course_subject_and_chapter_lifecycle(): void {
        global $CFG, $DB;
        [$course, , , $params] = $this->fixture();
        require_once($CFG->dirroot . '/course/lib.php');
        $section = course_create_section($course);
        course_update_section($course, $section, ['name' => 'Physics', 'visible' => 0]);
        set_config('enablecourseadoption', 1, 'local_bosonancecoursemanager');
        $this->call($params, false, $this->call($params)['planhash'], true);
        set_config('enablesubjectadoption', 1, 'local_bosonancecoursemanager');
        $subjectargs = [(int)$course->id, (int)$section->id, $params[1], 'physics', str_repeat('a', 64)];
        $subject = subject_adoption::run(...array_merge($subjectargs, [true, '', false]));
        $this->assertSame('adopt', subject_adoption::run(
            ...array_merge($subjectargs, [false, $subject['planhash'], true]))['action']);
        set_config('enableprimarystructure', 1, 'local_bosonancecoursemanager');
        $chapterid = 'neet-ug:ncert:class11:physics:keph101';
        $moduleidentity = $chapterid . ':english';
        $args = [(int)$course->id, str_repeat('b', 64), $chapterid, 'Units and Measurements',
            'bcm:chapter:' . substr(hash('sha256', $moduleidentity), 0, 32),
            'bcm:quiz:' . substr(hash('sha256', $moduleidentity), 0, 32)];
        $preview = primary_chapter::run(...array_merge($args, [true, '', false]));
        $created = primary_chapter::run(...array_merge($args, [false, $preview['planhash'], false]));
        $this->assertSame('create', $created['action']);
        $this->assertSame((int)$section->id, $created['subjectsectionid']);
        $this->assertSame('keep', primary_chapter::run(...array_merge($args, [true, '', false]))['action']);
        $this->assertSame('native-course', $DB->get_field('course', 'idnumber', ['id' => $course->id]));
    }

    public function test_remote_preview_is_readonly_and_non_admin_is_rejected(): void {
        global $CFG;
        [, , , $params] = $this->fixture();
        $CFG->wwwroot = 'https://example.invalid';
        $preview = $this->call($params);
        $this->assertTrue($preview['dryrun']);
        $this->assertSame('adopt', $preview['action']);
        $CFG->wwwroot = 'http://localhost';
        $this->setUser($this->getDataGenerator()->create_user());
        $this->expectExceptionMessage(get_string('adminrequired', 'local_bosonancecoursemanager'));
        $this->call($params);
    }
}
