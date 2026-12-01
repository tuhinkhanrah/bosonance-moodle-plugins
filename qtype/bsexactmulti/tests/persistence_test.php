<?php
namespace qtype_bsexactmulti;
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
        $created = $generator->create_question('bsexactmulti', 'two_of_four', ['category' => $category->id]);
        $question = \question_bank::load_question($created->id);
        $this->assertInstanceOf(\qtype_bsexactmulti_question::class, $question);
        $data = \question_load_questions([$created->id], 'qbe.idnumber')[$created->id];
        \question_bank::get_qtype('bsexactmulti')->get_question_options($data);
        $format = new \qformat_xml();
        $xml = $format->writequestion($data);
        $this->assertStringContainsString('type="bsexactmulti"', $xml);
        $imported = $format->readquestions(["<quiz>\n", $xml, "</quiz>\n"]);
        $this->assertCount(1, $imported);
        $this->assertSame('bsexactmulti', $imported[0]->qtype);
        $this->assertEquals(4, $imported[0]->defaultmark);
        $this->assertEquals(0, $imported[0]->single);
    }

    public function test_missing_options_fail_closed(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator()->get_plugin_generator('core_question');
        $category = $generator->create_question_category();
        $created = $generator->create_question('bsexactmulti', 'two_of_four', ['category' => $category->id]);
        $DB->delete_records('qtype_multichoice_options', ['questionid' => $created->id]);
        $this->expectException(\moodle_exception::class);
        \question_load_questions([$created->id], 'qbe.idnumber');
    }

    public function test_edit_form_accepts_valid_configuration(): void {
        global $CFG;
        require_once($CFG->dirroot . '/question/type/edit_question_form.php');
        require_once($CFG->dirroot . '/question/type/bsexactmulti/edit_bsexactmulti_form.php');
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator()->get_plugin_generator('core_question');
        $category = $generator->create_question_category();
        $created = $generator->create_question('bsexactmulti', 'two_of_four', ['category' => $category->id]);
        $data = \question_load_questions([$created->id], 'qbe.idnumber')[$created->id];
        $formdata = \test_question_maker::get_question_form_data('bsexactmulti');
        $formdata->category = "{$category->id},{$category->contextid}";
        \qtype_bsexactmulti_edit_form::mock_submit((array)$formdata);
        $form = \qtype_bsexactmulti_test_helper::get_question_editing_form($category, $data);
        $this->assertTrue($form->is_validated());
    }

    public function test_backup_reuses_identical_question(): void {
        $this->check_backup_restore(false);
    }

    public function test_backup_restores_deleted_question(): void {
        $this->check_backup_restore(true);
    }

    private function check_backup_restore(bool $deleteoriginal): void {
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
        $created = $qgenerator->create_question('bsexactmulti', 'two_of_four', ['category' => $category->id]);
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
        $questions = $DB->get_records('question', ['qtype' => 'bsexactmulti']);
        $this->assertCount(1, $questions);
        $question = \question_bank::load_question(reset($questions)->id);
        $this->assertInstanceOf(\qtype_bsexactmulti_question::class, $question);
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
        $this->assertEquals([-0.25, \question_state::$gradedwrong],
            $question->grade_response(['choice0' => 1]));
        if (!$deleteoriginal) {
            $this->assertEquals($created->id, $question->id);
        }
    }
}
