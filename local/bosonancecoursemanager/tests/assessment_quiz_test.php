<?php
namespace local_bosonancecoursemanager;

defined('MOODLE_INTERNAL') || die();

use core_external\external_api;
use local_bosonancecoursemanager\external\assessment_quiz as assessment_endpoint;

final class assessment_quiz_test extends \advanced_testcase {
    private function fixture(string $courseidentity = 'neet-ug:ncert:class12:english',
            string $path = 'previous-year-question-bank/neet-ug/2026/neet-ug-2026/english'): array {
        global $CFG, $DB, $USER;

        $this->resetAfterTest();
        $this->setAdminUser();
        $CFG->wwwroot = 'http://localhost';
        require_once($CFG->libdir . '/questionlib.php');
        $idnumber = 'bcm:course:' . substr(hash('sha256', $courseidentity), 0, 32);
        $course = $this->getDataGenerator()->create_course([
            'visible' => 0, 'format' => 'topics', 'idnumber' => $idnumber,
        ]);
        $DB->insert_record('local_bcm_courses', (object)[
            'courseid' => $course->id, 'identity' => $courseidentity, 'idnumber' => $idnumber,
        ]);
        $section = course_create_section($course);
        course_update_section($course, $section, ['name' => 'Previous Year Papers', 'visible' => 0]);
        $DB->insert_record('local_bcm_subjects', (object)[
            'courseid' => $course->id, 'subjectkey' => 'assessment:previous-year-papers',
            'sectionid' => $section->id,
        ]);
        $bank = $this->getDataGenerator()->create_module('qbank', ['course' => $course->id]);
        $context = \context_module::instance($bank->cmid);
        $generator = $this->getDataGenerator()->get_plugin_generator('core_question');
        $category = question_get_top_category($context->id, true);
        foreach (explode('/', $path) as $segment) {
            $category = $generator->create_question_category([
                'name' => $segment, 'parent' => $category->id, 'contextid' => $context->id,
            ]);
        }
        $question = $generator->create_question('multichoice', null, [
            'category' => $category->id, 'defaultmark' => 4,
        ]);
        $sha = hash('sha256', 'assessment-fixture');
        $importid = $DB->insert_record('local_bosonanceqbank_import', (object)[
            'previewid' => 0, 'userid' => $USER->id, 'contextid' => $context->id,
            'categoryid' => $category->id, 'sha256' => $sha, 'filename' => 'paper.xml',
            'questioncount' => 1, 'questionids' => json_encode([(int)$question->id]),
            'duplicateoverride' => 0, 'timecreated' => time(),
        ]);
        $kind = 'previous-year';
        $quizid = 'bcm:assessment:' . substr(hash('sha256', $courseidentity . ':' . $kind . ':' . $path), 0, 32);
        return [(int)$course->id, $kind, $path, 'Year 1',
            $quizid, (int)$context->id, (int)$importid, $sha, 60, 60];
    }

    public function test_preview_apply_and_repeat_preserve_question_mark_and_timing(): void {
        global $DB;

        $parameters = $this->fixture();
        $preview = external_api::clean_returnvalue(assessment_endpoint::execute_returns(),
            assessment_endpoint::execute(...$parameters));
        $this->assertSame('create', $preview['action']);
        $this->assertSame(1, $preview['questioncount']);
        $this->assertEquals(4, $preview['questions'][0]['maxmark']);
        set_config('enableassessmentquiz', 1, 'local_bosonancecoursemanager');
        try {
            assessment_endpoint::execute(...array_merge($parameters, [false, str_repeat('0', 64)]));
            $this->fail('A stale preview must not create a quiz');
        } catch (\moodle_exception $exception) {
            $this->assertSame('pilotstale', $exception->errorcode);
        }
        $applied = external_api::clean_returnvalue(assessment_endpoint::execute_returns(),
            assessment_endpoint::execute(...array_merge($parameters, [false, $preview['planhash']])));
        $this->assertSame('populate', $applied['action']);
        $cm = get_coursemodule_from_id('quiz', $applied['quizcmid'], $parameters[0], false, MUST_EXIST);
        $mapping = $DB->get_record('local_bcm_subjects', [
            'courseid' => $parameters[0], 'subjectkey' => 'assessment:previous-year-papers',
        ], '*', MUST_EXIST);
        $this->assertSame((int)$mapping->sectionid, (int)$cm->section);
        $quiz = $DB->get_record('quiz', ['id' => $cm->instance], '*', MUST_EXIST);
        $this->assertSame(0, (int)$quiz->attempts);
        $this->assertSame(60, (int)$quiz->timelimit);
        $this->assertSame('graceperiod', $quiz->overduehandling);
        $this->assertSame(60, (int)$quiz->graceperiod);
        $this->assertEquals(4, $quiz->grade);
        $repeat = assessment_endpoint::execute(...$parameters);
        $this->assertSame('keep', $repeat['action']);
        $this->assertSame($applied['quizcmid'], $repeat['quizcmid']);
        $DB->set_field('quiz', 'timelimit', 120, ['id' => $quiz->id]);
        $this->expectException(\moodle_exception::class);
        assessment_endpoint::execute(...$parameters);
    }

    public function test_reviewed_total_duration_is_independent_of_question_count(): void {
        global $DB;

        $parameters = $this->fixture();
        $parameters[8] = 0;
        $preview = assessment_endpoint::execute(...array_merge($parameters, [true, '', '', false, 11700]));
        $different = assessment_endpoint::execute(...array_merge($parameters, [true, '', '', false, 10800]));
        $this->assertNotSame($preview['planhash'], $different['planhash']);
        set_config('enableassessmentquiz', 1, 'local_bosonancecoursemanager');
        try {
            assessment_endpoint::execute(...array_merge($parameters, [false, $preview['planhash'], '', false, 10800]));
            $this->fail('A changed duration must invalidate the preview');
        } catch (\moodle_exception $exception) {
            $this->assertSame('pilotstale', $exception->errorcode);
        }
        $applied = assessment_endpoint::execute(...array_merge($parameters, [false, $preview['planhash'], '', false, 11700]));
        $cm = get_coursemodule_from_id('quiz', $applied['quizcmid'], $parameters[0], false, MUST_EXIST);
        $this->assertSame(11700, (int)$DB->get_field('quiz', 'timelimit', ['id' => $cm->instance]));
        $this->assertSame('keep', assessment_endpoint::execute(
            ...array_merge($parameters, [true, '', '', false, 11700]))['action']);
        $this->expectException(\moodle_exception::class);
        assessment_endpoint::execute(...array_merge($parameters, [true, '', '', false, 10800]));
    }

    public function test_class11_is_rejected(): void {
        $parameters = $this->fixture('neet-ug:ncert:class11:english');
        try {
            assessment_endpoint::execute(...$parameters);
            $this->fail('Class 11 cannot receive full-paper quizzes');
        } catch (\moodle_exception $exception) {
            $this->assertSame('sharedquizimports', $exception->errorcode);
        }
    }

    public function test_rename_populated_assessment_preserves_slots_and_rejects_stale_preview(): void {
        global $DB;

        $parameters = $this->fixture();
        $preview = assessment_endpoint::execute(...$parameters);
        set_config('enableassessmentquiz', 1, 'local_bosonancecoursemanager');
        $created = assessment_endpoint::execute(...array_merge($parameters, [false, $preview['planhash']]));
        $cm = get_coursemodule_from_id('quiz', $created['quizcmid'], $parameters[0], false, MUST_EXIST);
        $before = $DB->get_record('quiz', ['id' => $cm->instance], '*', MUST_EXIST);
        $updated = $parameters;
        $updated[3] = '2026';
        $renameparams = array_merge($updated, [true, '', 'Year 1']);
        $renamepreview = assessment_endpoint::execute(...$renameparams);
        $this->assertSame('rename', $renamepreview['action']);
        $this->assertSame($created['questions'], $renamepreview['questions']);

        $DB->set_field('quiz', 'intro', 'Changed after preview', ['id' => $before->id]);
        try {
            assessment_endpoint::execute(...array_merge($updated, [false, $renamepreview['planhash'], 'Year 1']));
            $this->fail('A changed quiz must invalidate the rename preview');
        } catch (\moodle_exception $exception) {
            $this->assertSame('pilotstale', $exception->errorcode);
        }
        $renamepreview = assessment_endpoint::execute(...$renameparams);
        $result = assessment_endpoint::execute(...array_merge($updated, [false, $renamepreview['planhash'], 'Year 1']));
        $this->assertSame('rename', $result['action']);
        $this->assertSame($created['quizcmid'], $result['quizcmid']);
        $this->assertSame($created['questions'], $result['questions']);
        $after = $DB->get_record('quiz', ['id' => $cm->instance], '*', MUST_EXIST);
        $this->assertSame('2026', $after->name);
        $gradeitem = $DB->get_record('grade_items', [
            'courseid' => $parameters[0], 'itemmodule' => 'quiz', 'iteminstance' => $before->id,
        ], '*', MUST_EXIST);
        $this->assertSame('2026', $gradeitem->itemname);
        foreach (['timelimit', 'graceperiod', 'overduehandling', 'attempts', 'grade', 'sumgrades'] as $field) {
            $this->assertEquals($before->$field, $after->$field);
        }
        $this->assertSame('keep', assessment_endpoint::execute(...$renameparams)['action']);
    }

    public function test_rename_rejects_wrong_expected_name_and_unrelated_year(): void {
        $parameters = $this->fixture();
        $preview = assessment_endpoint::execute(...$parameters);
        set_config('enableassessmentquiz', 1, 'local_bosonancecoursemanager');
        assessment_endpoint::execute(...array_merge($parameters, [false, $preview['planhash']]));
        $parameters[3] = '2026';
        try {
            assessment_endpoint::execute(...array_merge($parameters, [true, '', 'Year 2']));
            $this->fail('The expected old name must match');
        } catch (\moodle_exception $exception) {
            $this->assertSame('pilotquizconflict', $exception->errorcode);
        }
        $parameters[3] = '2025';
        try {
            assessment_endpoint::execute(...array_merge($parameters, [true, '', 'Year 1']));
            $this->fail('The new name must match the source category');
        } catch (\moodle_exception $exception) {
            $this->assertSame('sharedquizimports', $exception->errorcode);
        }
    }

    public function test_rename_preserves_phase_from_category(): void {
        $parameters = $this->fixture('neet-ug:ncert:class12:english',
            'previous-year-question-bank/neet-ug/2015-pii/neet-ug-2015-phase-ii/english');
        $preview = assessment_endpoint::execute(...$parameters);
        set_config('enableassessmentquiz', 1, 'local_bosonancecoursemanager');
        assessment_endpoint::execute(...array_merge($parameters, [false, $preview['planhash']]));
        $parameters[3] = '2015 - Phase II';
        $preview = assessment_endpoint::execute(...array_merge($parameters, [true, '', 'Year 1']));
        $this->assertSame('rename', $preview['action']);
        $result = assessment_endpoint::execute(...array_merge($parameters, [false, $preview['planhash'], 'Year 1']));
        $this->assertSame('rename', $result['action']);
    }

    public function test_rename_rejects_a_colliding_quiz_name(): void {
        global $DB;

        $parameters = $this->fixture();
        $preview = assessment_endpoint::execute(...$parameters);
        set_config('enableassessmentquiz', 1, 'local_bosonancecoursemanager');
        assessment_endpoint::execute(...array_merge($parameters, [false, $preview['planhash']]));
        $mapping = $DB->get_record('local_bcm_subjects', [
            'courseid' => $parameters[0], 'subjectkey' => 'assessment:previous-year-papers',
        ], '*', MUST_EXIST);
        $section = $DB->get_record('course_sections', ['id' => $mapping->sectionid], '*', MUST_EXIST);
        $this->getDataGenerator()->create_module('quiz', [
            'course' => $parameters[0], 'section' => $section->section, 'name' => '2026',
        ]);
        $parameters[3] = '2026';
        $this->expectException(\moodle_exception::class);
        assessment_endpoint::execute(...array_merge($parameters, [true, '', 'Year 1']));
    }

    public function test_rename_rejects_attempted_quiz(): void {
        $parameters = $this->fixture();
        $preview = assessment_endpoint::execute(...$parameters);
        set_config('enableassessmentquiz', 1, 'local_bosonancecoursemanager');
        $created = assessment_endpoint::execute(...array_merge($parameters, [false, $preview['planhash']]));
        $cm = get_coursemodule_from_id('quiz', $created['quizcmid'], $parameters[0], false, MUST_EXIST);
        $student = $this->getDataGenerator()->create_user();
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_quiz');
        $generator->create_attempt($cm->instance, $student->id);
        $parameters[3] = '2026';
        $this->expectException(\moodle_exception::class);
        assessment_endpoint::execute(...array_merge($parameters, [true, '', 'Year 1']));
    }

    public function test_disabled_stale_source_and_wrong_language_are_rejected_without_writes(): void {
        global $DB;

        $parameters = $this->fixture();
        $preview = assessment_endpoint::execute(...$parameters);
        try {
            assessment_endpoint::execute(...array_merge($parameters, [false, $preview['planhash']]));
            $this->fail('Assessment writes must be disabled by default');
        } catch (\moodle_exception $exception) {
            $this->assertSame('sharedquizdisabled', $exception->errorcode);
        }
        $wrongsource = $parameters;
        $wrongsource[7] = str_repeat('0', 64);
        try {
            assessment_endpoint::execute(...$wrongsource);
            $this->fail('The audit must match the source hash');
        } catch (\moodle_exception $exception) {
            $this->assertSame('sharedquizimports', $exception->errorcode);
        }
        $wronglanguage = $parameters;
        $wronglanguage[2] = str_replace('/english', '/english_hindi', $parameters[2]);
        try {
            assessment_endpoint::execute(...$wronglanguage);
            $this->fail('A bilingual category must not enter the English course');
        } catch (\moodle_exception $exception) {
            $this->assertSame('sharedquizimports', $exception->errorcode);
        }
        $this->assertSame(0, $DB->count_records('quiz', ['course' => $parameters[0]]));
    }
}
