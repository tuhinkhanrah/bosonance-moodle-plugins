<?php
namespace qtype_bsconditional;
defined('MOODLE_INTERNAL') || die();
global $CFG;
require_once($CFG->dirroot . '/question/engine/tests/helpers.php');
require_once($CFG->dirroot . '/question/format/xml/format.php');

final class persistence_test extends \advanced_testcase {
    public function test_alternative_sets_roundtrip(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator()->get_plugin_generator('core_question');
        $category = $generator->create_question_category();
        $created = $generator->create_question('bsconditional', 'two_of_four', [
            'category' => $category->id, 'partialfraction' => 0, 'wrongfraction' => -0.5,
            'exactonly' => 1, 'acceptedsets' => '[[1],[1,3]]',
        ]);
        $loaded = \question_bank::load_question($created->id);
        $this->assertSame([[1], [1, 3]], $loaded->acceptedsets);
        $data = \question_load_questions([$created->id], 'qbe.idnumber')[$created->id];
        \question_bank::get_qtype('bsconditional')->get_question_options($data);
        $format = new \qformat_xml();
        $xml = $format->writequestion($data);
        $imported = $format->readquestions(["<quiz>\n", $xml, "</quiz>\n"]);
        $this->assertCount(1, $imported);
        $this->assertSame('[[1],[1,3]]', $imported[0]->acceptedsets);
    }
    public function test_save_load_and_xml_roundtrip(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator()->get_plugin_generator('core_question');
        $category = $generator->create_question_category();
        $created = $generator->create_question('bsconditional', 'two_of_four', ['category' => $category->id]);
        $question = \question_bank::load_question($created->id);
        $this->assertInstanceOf(\qtype_bsconditional_question::class, $question);
        $data = \question_load_questions([$created->id], 'qbe.idnumber')[$created->id];
        \question_bank::get_qtype('bsconditional')->get_question_options($data);
        $format = new \qformat_xml();
        $xml = $format->writequestion($data);
        $this->assertStringContainsString('type="bsconditional"', $xml);
        $imported = $format->readquestions(["<quiz>\n", $xml, "</quiz>\n"]);
        $this->assertCount(1, $imported);
        $this->assertSame('bsconditional', $imported[0]->qtype);
        $this->assertEquals(4, $imported[0]->defaultmark);
        $this->assertEquals(0, $imported[0]->single);
        $this->assertEquals(0.25, $imported[0]->partialfraction);
        $this->assertEquals(-0.25, $imported[0]->wrongfraction);
        $this->assertSame('0', $imported[0]->exactonly);
    }

    public function test_exact_only_xml_and_database_roundtrip(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator()->get_plugin_generator('core_question');
        $category = $generator->create_question_category();
        $created = $generator->create_question('bsconditional', 'two_of_four', [
            'category' => $category->id, 'partialfraction' => 0, 'wrongfraction' => -0.5, 'exactonly' => 1,
        ]);
        $this->assertEquals(1, $DB->get_field('qtype_bsconditional_options', 'exactonly', ['questionid' => $created->id]));
        $question = \question_bank::load_question($created->id);
        $this->assertEquals(1, $question->exactonly);
        $data = \question_load_questions([$created->id], 'qbe.idnumber')[$created->id];
        \question_bank::get_qtype('bsconditional')->get_question_options($data);
        $format = new \qformat_xml();
        $xml = $format->writequestion($data);
        $this->assertStringContainsString('<exactonly>1</exactonly>', $xml);
        $imported = $format->readquestions(["<quiz>\n", $xml, "</quiz>\n"]);
        $this->assertCount(1, $imported);
        $this->assertSame('1', $imported[0]->exactonly);
        $this->assertEquals(-0.5, $imported[0]->wrongfraction);
    }

    public function test_missing_options_fail_closed(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator()->get_plugin_generator('core_question');
        $category = $generator->create_question_category();
        $created = $generator->create_question('bsconditional', 'two_of_four', ['category' => $category->id]);
        $DB->delete_records('qtype_multichoice_options', ['questionid' => $created->id]);
        $this->expectException(\moodle_exception::class);
        \question_load_questions([$created->id], 'qbe.idnumber');
    }

    public function test_qbank_preview_requires_installed_plugin(): void {
        $this->resetAfterTest();
        unset_config('version', 'qtype_bsconditional');
        $xml = '<quiz><question type="bsconditional"><name><text>x</text></name>'
            . '<questiontext><text>Choose.</text></questiontext><defaultgrade>4</defaultgrade>'
            . '<single>false</single><answer fraction="100"><text>A</text></answer>'
            . '<answer fraction="0"><text>B</text></answer></question></quiz>';
        $this->expectException(\moodle_exception::class);
        \local_bosonanceqbank\xml_preview::parse($xml);
    }

    public function test_edit_form_accepts_valid_configuration(): void {
        global $CFG;
        require_once($CFG->dirroot . '/question/type/edit_question_form.php');
        require_once($CFG->dirroot . '/question/type/bsconditional/edit_bsconditional_form.php');
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator()->get_plugin_generator('core_question');
        $category = $generator->create_question_category();
        $created = $generator->create_question('bsconditional', 'two_of_four', ['category' => $category->id]);
        $data = \question_load_questions([$created->id], 'qbe.idnumber')[$created->id];
        $formdata = \test_question_maker::get_question_form_data('bsconditional');
        $formdata->category = "{$category->id},{$category->contextid}";
        \qtype_bsconditional_edit_form::mock_submit((array)$formdata);
        $form = \qtype_bsconditional_test_helper::get_question_editing_form($category, $data);
        $this->assertTrue($form->is_validated());
    }

    public function test_backup_reuses_identical_question(): void {
        $this->check_backup_restore(false);
    }

    public function test_backup_restores_deleted_question(): void {
        $this->check_backup_restore(true);
    }

    public function test_backup_restores_exact_set_policy(): void {
        $this->check_backup_restore(true, true);
    }

    public function test_backup_restores_alternative_exact_sets(): void {
        $this->check_backup_restore(true, true, true);
    }

    public function test_quiz_usage_combines_positive_and_negative_marks(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $course = $generator->create_course();
        $quiz = $generator->get_plugin_generator('mod_quiz')->create_instance([
            'course' => $course->id, 'grade' => 8, 'sumgrades' => 8,
        ]);
        $qgenerator = $generator->get_plugin_generator('core_question');
        $category = $qgenerator->create_question_category(['contextid' => \context_module::instance($quiz->cmid)->id]);
        for ($i = 0; $i < 2; $i++) {
            $question = $qgenerator->create_question('bsconditional', 'two_of_four', [
                'category' => $category->id, 'partialfraction' => 0, 'wrongfraction' => -0.5, 'exactonly' => 1,
            ]);
            quiz_add_quiz_question($question->id, $quiz, 0, 4);
        }
        $student = $generator->create_user();
        $generator->enrol_user($student->id, $course->id, 'student');
        $this->setUser($student);
        $quizobj = \mod_quiz\quiz_settings::create($quiz->id, $student->id);
        $quba = \question_engine::make_questions_usage_by_activity('mod_quiz', $quizobj->get_context());
        $quba->set_preferred_behaviour('deferredfeedback');
        $attempt = quiz_create_attempt($quizobj, 1, null, time(), false, $student->id);
        quiz_start_new_attempt($quizobj, $quba, $attempt, 1, time());
        quiz_attempt_save_started($quizobj, $quba, $attempt);
        $correct1 = $quba->get_question_attempt(1)->get_question()->get_correct_response();
        $correct2 = $quba->get_question_attempt(2)->get_question()->get_correct_response();
        $quba->process_action(1, $correct1);
        $quba->process_action(2, [array_key_first($correct2) => 1]);
        $quba->finish_all_questions();
        $this->assertEquals(4, $quba->get_question_attempt(1)->get_mark());
        $this->assertEquals(-2, $quba->get_question_attempt(2)->get_mark());
        $this->assertEquals(2, $quba->get_total_mark());
    }

    public function test_portable_backup_restores_graded_attempt(): void {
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
        $created = $qgenerator->create_question('bsconditional', 'two_of_four', ['category' => $category->id]);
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
        $correct = $quba->get_question_attempt(1)->get_question()->get_correct_response();
        $quba->process_action(1, [array_key_first($correct) => 1]);
        $quba->finish_all_questions();
        \question_engine::save_questions_usage_by_activity($quba);
        $this->setAdminUser();
        $bc = new \backup_controller(\backup::TYPE_1ACTIVITY, $quiz->cmid, \backup::FORMAT_MOODLE,
            \backup::INTERACTIVE_NO, \backup::MODE_GENERAL, $USER->id);
        $bc->execute_plan();
        $backupid = 'conditional-portable';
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
        $this->assertEquals(0.25, $restored->get_question_attempt(1)->get_fraction());
        $restoredquestion = $restored->get_question_attempt(1)->get_question();
        $this->assertEquals(0.25, $restoredquestion->partialfraction);
        $this->assertEquals(-0.25, $restoredquestion->wrongfraction);
    }

    private function check_backup_restore(bool $deleteoriginal, bool $exactonly = false, bool $alternatives = false): void {
        global $CFG, $DB, $USER;
        require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
        require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $source = $generator->create_course();
        $destination = $deleteoriginal ? $generator->create_course() : $source;
        $qgenerator = $generator->get_plugin_generator('core_question');
        $category = $qgenerator->create_question_category(['contextid' => \context_course::instance($source->id)->id]);
        $options = ['category' => $category->id];
        if ($exactonly) {
            $options += ['partialfraction' => 0, 'wrongfraction' => -0.5, 'exactonly' => 1];
        }
        if ($alternatives) {
            $options['acceptedsets'] = '[[1],[1,3]]';
        }
        $created = $qgenerator->create_question('bsconditional', 'two_of_four', $options);
        if (!$deleteoriginal) {
            $answers = $DB->get_records('question_answers', ['question' => $created->id], 'id');
            $firstanswer = reset($answers);
            $DB->set_field('question_answers', 'answer', $firstanswer->answer . ' <img src="@@PLUGINFILE@@/image.png">',
                ['id' => $firstanswer->id]);
            get_file_storage()->create_file_from_string([
                'contextid' => $category->contextid, 'component' => 'question', 'filearea' => 'answer',
                'itemid' => $firstanswer->id, 'filepath' => '/', 'filename' => 'image.png',
            ], 'test image content');
        }
        $quiz = $generator->get_plugin_generator('mod_quiz')->create_instance(['course' => $source->id]);
        quiz_add_quiz_question($created->id, $quiz);
        $bc = new \backup_controller(\backup::TYPE_1ACTIVITY, $quiz->cmid, \backup::FORMAT_MOODLE,
                \backup::INTERACTIVE_NO, \backup::MODE_IMPORT, $USER->id);
        $backupid = $bc->get_backupid();
        $bc->execute_plan();
        $bc->destroy();
        if ($deleteoriginal) {
            \core_courseformat\formatactions::cm($source->id)->delete($quiz->cmid);
            question_delete_question($created->id);
        }
        $rc = new \restore_controller($backupid, $destination->id, \backup::INTERACTIVE_NO,
                \backup::MODE_IMPORT, $USER->id, \backup::TARGET_CURRENT_ADDING);
        $this->assertTrue($rc->execute_precheck());
        $rc->execute_plan();
        $rc->destroy();
        $questions = $DB->get_records('question', ['qtype' => 'bsconditional']);
        $this->assertCount(1, $questions);
        $question = \question_bank::load_question(reset($questions)->id);
        $this->assertInstanceOf(\qtype_bsconditional_question::class, $question);
        if (!$deleteoriginal) {
            $answer = reset($question->answers);
            $file = get_file_storage()->get_file($question->contextid, 'question', 'answer', $answer->id, '/', 'image.png');
            $this->assertNotFalse($file);
            $this->assertSame('test image content', $file->get_content());
        }
        $question->shuffleanswers = false;
        $question->start_attempt(new \question_attempt_step(), 1);
        $this->assertEquals([1, \question_state::$gradedright],
            $question->grade_response(['choice0' => 1, 'choice2' => 1]));
        $this->assertEquals($alternatives ? [1, \question_state::$gradedright]
                : ($exactonly ? [-0.5, \question_state::$gradedwrong] : [0.25, \question_state::$gradedpartial]),
            $question->grade_response(['choice0' => 1]));
        $this->assertEquals((int)$exactonly, $question->exactonly);
        $this->assertSame($alternatives ? [[1], [1, 3]] : [], $question->acceptedsets);
        if (!$deleteoriginal) {
            $this->assertEquals($created->id, $question->id);
        }
    }
}
