<?php
namespace qtype_bsnegativenum;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/question/engine/tests/helpers.php');
require_once($CFG->dirroot . '/question/format/xml/format.php');

final class persistence_test extends \advanced_testcase {
    public function test_save_load_and_xml_roundtrip(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator()->get_plugin_generator('core_question');
        $category = $generator->create_question_category();
        $created = $generator->create_question('bsnegativenum', 'pi', ['category' => $category->id]);
        $question = \question_bank::load_question($created->id);
        $this->assertInstanceOf(\qtype_bsnegativenum_question::class, $question);
        $this->assertEquals([1, \question_state::$gradedright], $question->grade_response(['answer' => '3.145']));
        $this->assertEquals([-0.25, \question_state::$gradedwrong], $question->grade_response(['answer' => '5']));

        $data = \question_load_questions([$created->id], 'qbe.idnumber')[$created->id];
        \question_bank::get_qtype('bsnegativenum')->get_question_options($data);
        $format = new \qformat_xml();
        $xml = $format->writequestion($data);
        $this->assertStringContainsString('type="bsnegativenum"', $xml);
        $this->assertStringContainsString('<tolerance>0.01</tolerance>', $xml);
        $imported = $format->readquestions(["<quiz>\n", $xml, "</quiz>\n"]);
        $this->assertCount(1, $imported);
        $this->assertSame('bsnegativenum', $imported[0]->qtype);
        $this->assertEquals(4, $imported[0]->defaultmark);
        $this->assertEquals([1, -0.25], $imported[0]->fraction);
        $this->assertEquals([0.01, 0], $imported[0]->tolerance);
    }

    public function test_invalid_stored_answers_fail_closed(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator()->get_plugin_generator('core_question');
        $category = $generator->create_question_category();
        $created = $generator->create_question('bsnegativenum', 'pi', ['category' => $category->id]);
        $DB->set_field('question_answers', 'fraction', 0, ['question' => $created->id]);
        $this->expectException(\moodle_exception::class);
        \question_load_questions([$created->id], 'qbe.idnumber');
    }

    public function test_missing_tolerance_record_fails_closed(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator()->get_plugin_generator('core_question');
        $category = $generator->create_question_category();
        $created = $generator->create_question('bsnegativenum', 'pi', ['category' => $category->id]);
        $DB->delete_records('question_numerical', ['question' => $created->id]);
        $this->expectException(\moodle_exception::class);
        \question_load_questions([$created->id], 'qbe.idnumber');
    }

    public function test_xml_rejects_wildcard(): void {
        $this->resetAfterTest();
        $format = new \qformat_xml();
        $xml = '<quiz><question type="bsnegativenum"><name><text>x</text></name>'
                . '<questiontext><text>Calculate.</text></questiontext><defaultgrade>4</defaultgrade>'
                . '<answer fraction="100"><text>*</text><tolerance>0</tolerance></answer></question></quiz>';
        $this->expectException(\moodle_exception::class);
        $format->readquestions([$xml]);
    }

    public function test_xml_import_saves_a_gradable_question(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $course = $this->getDataGenerator()->create_course();
        $context = \context_course::instance($course->id);
        $generator = $this->getDataGenerator()->get_plugin_generator('core_question');
        $category = $generator->create_question_category(['contextid' => $context->id]);
        $format = new \qformat_xml();
        $format->setContexts([$context]);
        $format->setCourse($course);
        $format->setCategory($category);
        $format->setFilename(__DIR__ . '/fixtures/import.xml');
        $format->setRealfilename('import.xml');
        $format->setMatchgrades('error');
        $format->setCatfromfile(0);
        $format->setContextfromfile(0);
        $format->setStoponerror(1);
        $format->set_display_progress(false);
        $this->assertTrue($format->importprocess());
        $record = $DB->get_record('question', ['name' => 'Imported exam number'], '*', MUST_EXIST);
        $question = \question_bank::load_question($record->id);
        $this->assertInstanceOf(\qtype_bsnegativenum_question::class, $question);
        $this->assertEquals([1, \question_state::$gradedright], $question->grade_response(['answer' => '2.55']));
        $this->assertEquals([-0.25, \question_state::$gradedwrong], $question->grade_response(['answer' => '3']));
    }

    public function test_question_editing_form_accepts_valid_configuration(): void {
        global $CFG;
        require_once($CFG->dirroot . '/question/type/bsnegativenum/edit_bsnegativenum_form.php');
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator()->get_plugin_generator('core_question');
        $category = $generator->create_question_category();
        $created = $generator->create_question('bsnegativenum', 'pi', ['category' => $category->id]);
        $data = \question_load_questions([$created->id], 'qbe.idnumber')[$created->id];
        $formdata = \test_question_maker::get_question_form_data('bsnegativenum');
        $formdata->category = "{$category->id},{$category->contextid}";
        \qtype_bsnegativenum_edit_form::mock_submit((array)$formdata);
        $form = \qtype_bsnegativenum_test_helper::get_question_editing_form($category, $data);
        $this->assertTrue($form->is_validated());
    }

    public function test_question_editing_form_rejects_partial_credit(): void {
        global $CFG;
        require_once($CFG->dirroot . '/question/type/bsnegativenum/edit_bsnegativenum_form.php');
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator()->get_plugin_generator('core_question');
        $category = $generator->create_question_category();
        $created = $generator->create_question('bsnegativenum', 'pi', ['category' => $category->id]);
        $data = \question_load_questions([$created->id], 'qbe.idnumber')[$created->id];
        $formdata = \test_question_maker::get_question_form_data('bsnegativenum');
        $formdata->category = "{$category->id},{$category->contextid}";
        $formdata->fraction[0] = '0.5';
        \qtype_bsnegativenum_edit_form::mock_submit((array)$formdata);
        $form = \qtype_bsnegativenum_test_helper::get_question_editing_form($category, $data);
        $this->assertFalse($form->is_validated());
    }

    public function test_backup_reuses_identical_question(): void {
        global $CFG, $DB, $USER;
        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
        require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $qgenerator = $generator->get_plugin_generator('core_question');
        $category = $qgenerator->create_question_category(['contextid' => \context_course::instance($course->id)->id]);
        $created = $qgenerator->create_question('bsnegativenum', 'pi', ['category' => $category->id]);
        $quiz = $generator->get_plugin_generator('mod_quiz')->create_instance(['course' => $course->id]);
        quiz_add_quiz_question($created->id, $quiz);
        $bc = new \backup_controller(\backup::TYPE_1ACTIVITY, $quiz->cmid, \backup::FORMAT_MOODLE,
                \backup::INTERACTIVE_NO, \backup::MODE_IMPORT, $USER->id);
        $backupid = $bc->get_backupid();
        $bc->execute_plan();
        $bc->destroy();
        $rc = new \restore_controller($backupid, $course->id, \backup::INTERACTIVE_NO,
                \backup::MODE_IMPORT, $USER->id, \backup::TARGET_CURRENT_ADDING);
        $this->assertTrue($rc->execute_precheck());
        $rc->execute_plan();
        $rc->destroy();
        $this->assertCount(1, $DB->get_records('question', ['qtype' => 'bsnegativenum']));
        $quizzes = get_fast_modinfo($course->id)->get_instances_of('quiz');
        $this->assertCount(2, $quizzes);
        foreach ($quizzes as $quiz) {
            $structure = \mod_quiz\question\bank\qbank_helper::get_question_structure($quiz->instance, $quiz->context);
            $this->assertEquals($created->id, $structure[1]->questionid);
        }
    }

    public function test_backup_and_restore_to_another_course(): void {
        global $CFG, $DB, $USER;
        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
        require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $source = $generator->create_course();
        $destination = $generator->create_course();
        $qgenerator = $generator->get_plugin_generator('core_question');
        $category = $qgenerator->create_question_category(['contextid' => \context_course::instance($source->id)->id]);
        $created = $qgenerator->create_question('bsnegativenum', 'pi', ['category' => $category->id]);
        $quiz = $generator->get_plugin_generator('mod_quiz')->create_instance(['course' => $source->id]);
        quiz_add_quiz_question($created->id, $quiz);
        $bc = new \backup_controller(\backup::TYPE_1ACTIVITY, $quiz->cmid, \backup::FORMAT_MOODLE,
                \backup::INTERACTIVE_NO, \backup::MODE_IMPORT, $USER->id);
        $backupid = $bc->get_backupid();
        $bc->execute_plan();
        $bc->destroy();
        \core_courseformat\formatactions::cm($source->id)->delete($quiz->cmid);
        question_delete_question($created->id);
        $rc = new \restore_controller($backupid, $destination->id, \backup::INTERACTIVE_NO,
                \backup::MODE_IMPORT, $USER->id, \backup::TARGET_CURRENT_ADDING);
        $this->assertTrue($rc->execute_precheck());
        $rc->execute_plan();
        $rc->destroy();
        $restored = $DB->get_records('question', ['qtype' => 'bsnegativenum']);
        $this->assertCount(1, $restored);
        $question = \question_bank::load_question(reset($restored)->id);
        $this->assertEquals([1, \question_state::$gradedright], $question->grade_response(['answer' => '3.145']));
        $this->assertEquals([-0.25, \question_state::$gradedwrong], $question->grade_response(['answer' => '5']));
    }

    public function test_portable_backup_restores_negative_attempt(): void {
        global $CFG, $DB, $USER;
        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
        require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $quiz = $generator->get_plugin_generator('mod_quiz')->create_instance([
            'course' => $course->id, 'grade' => 4, 'sumgrades' => 4,
        ]);
        $qgenerator = $generator->get_plugin_generator('core_question');
        $category = $qgenerator->create_question_category(['contextid' => \context_module::instance($quiz->cmid)->id]);
        $created = $qgenerator->create_question('bsnegativenum', 'pi', ['category' => $category->id]);
        quiz_add_quiz_question($created->id, $quiz, 0, 4);
        $student = $generator->create_user();
        $generator->enrol_user($student->id, $course->id, 'student');
        $this->setUser($student);
        $quizobj = \mod_quiz\quiz_settings::create($quiz->id, $student->id);
        $quba = \question_engine::make_questions_usage_by_activity('mod_quiz', $quizobj->get_context());
        $quba->set_preferred_behaviour('deferredfeedback');
        $attempt = quiz_create_attempt($quizobj, 1, null, time(), false, $student->id);
        quiz_start_new_attempt($quizobj, $quba, $attempt, 1, time());
        quiz_attempt_save_started($quizobj, $quba, $attempt);
        $quba->process_action(1, ['answer' => '5']);
        $quba->finish_all_questions();
        \question_engine::save_questions_usage_by_activity($quba);
        $this->setAdminUser();
        $bc = new \backup_controller(\backup::TYPE_1ACTIVITY, $quiz->cmid, \backup::FORMAT_MOODLE,
            \backup::INTERACTIVE_NO, \backup::MODE_GENERAL, $USER->id);
        $bc->execute_plan();
        $backupid = 'numerical-portable';
        $bc->get_results()['backup_destination']->extract_to_pathname(
            get_file_packer('application/vnd.moodle.backup'), $CFG->dataroot . '/temp/backup/' . $backupid);
        $bc->destroy();
        \core_courseformat\formatactions::cm($course->id)->delete($quiz->cmid);
        question_delete_question($created->id);
        $destination = $generator->create_course();
        $rc = new \restore_controller($backupid, $destination->id, \backup::INTERACTIVE_NO,
            \backup::MODE_GENERAL, $USER->id, \backup::TARGET_CURRENT_ADDING);
        $this->assertTrue($rc->execute_precheck());
        $rc->execute_plan();
        $rc->destroy();
        $quizzes = get_fast_modinfo($destination->id)->get_instances_of('quiz');
        $restoredquiz = reset($quizzes);
        $attempts = $DB->get_records('quiz_attempts', ['quiz' => $restoredquiz->instance]);
        $this->assertCount(1, $attempts);
        $restored = \question_engine::load_questions_usage_by_activity(reset($attempts)->uniqueid);
        $this->assertEquals(-0.25, $restored->get_question_attempt(1)->get_fraction());
        $this->assertEquals(-0.25, $restored->get_question_attempt(1)->get_question()->get_min_fraction());
    }
}
