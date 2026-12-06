<?php
namespace qtype_bsbonuschoice;
defined('MOODLE_INTERNAL') || die();
global $CFG;
require_once($CFG->dirroot . '/question/engine/tests/helpers.php');
require_once($CFG->dirroot . '/question/format/xml/format.php');

final class persistence_test extends \advanced_testcase {
    public function test_xml_rejects_missing_choice_mode(): void {
        $this->resetAfterTest();
        $this->expectException(\moodle_exception::class);
        (new \qformat_xml())->readquestions(['<quiz><question type="bsbonuschoice">'
            . '<name><text>x</text></name><questiontext><text>Question</text></questiontext>'
            . '<defaultgrade>4</defaultgrade><answer fraction="100"><text>A</text></answer>'
            . '<answer fraction="0"><text>B</text></answer></question></quiz>']);
    }

    public function test_bonus_types_survive_backup_restore(): void {
        global $CFG, $DB, $USER;
        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
        require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        foreach (['bsbonuschoice' => 'two_of_four', 'bsbonusnum' => 'pi'] as $type => $fixture) {
            $source = $generator->create_course();
            $destination = $generator->create_course();
            $qgenerator = $generator->get_plugin_generator('core_question');
            $category = $qgenerator->create_question_category(['contextid' => \context_course::instance($source->id)->id]);
            $question = $qgenerator->create_question($type, $fixture, ['category' => $category->id]);
            $quiz = $generator->get_plugin_generator('mod_quiz')->create_instance(['course' => $source->id]);
            quiz_add_quiz_question($question->id, $quiz, 0, 4);
            $bc = new \backup_controller(\backup::TYPE_1ACTIVITY, $quiz->cmid, \backup::FORMAT_MOODLE,
                    \backup::INTERACTIVE_NO, \backup::MODE_IMPORT, $USER->id);
            $backupid = $bc->get_backupid();
            $bc->execute_plan();
            $bc->destroy();
            \core_courseformat\formatactions::cm($source->id)->delete($quiz->cmid);
            question_delete_question($question->id);
            $rc = new \restore_controller($backupid, $destination->id, \backup::INTERACTIVE_NO,
                    \backup::MODE_IMPORT, $USER->id, \backup::TARGET_CURRENT_ADDING);
            $this->assertTrue($rc->execute_precheck());
            $rc->execute_plan();
            $rc->destroy();
            $questions = $DB->get_records('question', ['qtype' => $type]);
            $this->assertCount(1, $questions);
            $restored = \question_bank::load_question(reset($questions)->id);
            $usage = \question_engine::make_questions_usage_by_activity('mod_quiz', \context_course::instance($destination->id));
            $usage->set_preferred_behaviour('deferredfeedback');
            $slot = $usage->add_question($restored, 4);
            $usage->start_all_questions();
            $usage->finish_all_questions();
            $this->assertEquals(4, $usage->get_question_attempt($slot)->get_mark());
        }
    }

    public function test_xml_roundtrip_for_both_choice_modes(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator()->get_plugin_generator('core_question');
        $category = $generator->create_question_category();
        foreach (['one_of_four' => true, 'two_of_four' => false] as $fixture => $single) {
            $created = $generator->create_question('bsbonuschoice', $fixture, ['category' => $category->id]);
            $loaded = \question_bank::load_question($created->id);
            $this->assertInstanceOf($single ? \qtype_bsbonuschoice_single_question::class
                    : \qtype_bsbonuschoice_multi_question::class, $loaded);
            $data = \question_load_questions([$created->id], 'qbe.idnumber')[$created->id];
            \question_bank::get_qtype('bsbonuschoice')->get_question_options($data);
            $format = new \qformat_xml();
            $xml = $format->writequestion($data);
            $this->assertStringContainsString('type="bsbonuschoice"', $xml);
            $imported = $format->readquestions(["<quiz>\n", $xml, "</quiz>\n"]);
            $this->assertCount(1, $imported);
            $this->assertSame('bsbonuschoice', $imported[0]->qtype);
            $this->assertEquals($single, (bool)$imported[0]->single);
        }
    }

    public function test_blank_bonus_counts_in_real_quiz_and_persisted_usage(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $quiz = $generator->get_plugin_generator('mod_quiz')->create_instance([
            'course' => $course->id, 'grade' => 8, 'sumgrades' => 8,
        ]);
        $qgenerator = $generator->get_plugin_generator('core_question');
        $category = $qgenerator->create_question_category(['contextid' => \context_module::instance($quiz->cmid)->id]);
        $bonus = $qgenerator->create_question('bsbonuschoice', 'two_of_four', ['category' => $category->id]);
        $normal = $qgenerator->create_question('multichoice', 'one_of_four', ['category' => $category->id]);
        quiz_add_quiz_question($bonus->id, $quiz, 0, 4);
        quiz_add_quiz_question($normal->id, $quiz, 0, 4);
        $student = $generator->create_user();
        $generator->enrol_user($student->id, $course->id, 'student');
        $this->setUser($student);
        $quizobj = \mod_quiz\quiz_settings::create($quiz->id, $student->id);
        $quba = \question_engine::make_questions_usage_by_activity('mod_quiz', $quizobj->get_context());
        $quba->set_preferred_behaviour('deferredfeedback');
        $attempt = quiz_create_attempt($quizobj, 1, null, time(), false, $student->id);
        quiz_start_new_attempt($quizobj, $quba, $attempt, 1, time());
        quiz_attempt_save_started($quizobj, $quba, $attempt);
        $attemptobj = \mod_quiz\quiz_attempt::create($attempt->id);
        $attemptobj->process_submit(time(), false);
        $attemptobj->process_grade_submission(time());
        $loaded = \question_engine::load_questions_usage_by_activity($quba->get_id());
        $this->assertEquals(4, $loaded->get_question_attempt(1)->get_mark());
        $this->assertNull($loaded->get_question_attempt(2)->get_mark());
        $this->assertEquals(4, $loaded->get_total_mark());
        $this->assertEquals(4, $DB->get_field('quiz_grades', 'grade', ['quiz' => $quiz->id, 'userid' => $student->id]));
        $gradeitem = $DB->get_record('grade_items', ['itemmodule' => 'quiz', 'iteminstance' => $quiz->id]);
        $this->assertEquals(4, $DB->get_field('grade_grades', 'finalgrade', [
            'itemid' => $gradeitem->id, 'userid' => $student->id,
        ]));
    }
}
