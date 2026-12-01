<?php
namespace qtype_bsexactmatch;
defined('MOODLE_INTERNAL') || die();
global $CFG;
require_once($CFG->dirroot . '/question/engine/tests/helpers.php');
require_once($CFG->dirroot . '/question/format/xml/format.php');

final class persistence_test extends \advanced_testcase {
    public function test_xml_import_export_and_subquestion_file(): void {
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
        $record = $DB->get_record('question', ['name' => 'Imported exam matching'], '*', MUST_EXIST);
        $question = \question_bank::load_question($record->id);
        $this->assertInstanceOf(\qtype_bsexactmatch_question::class, $question);
        $stemid = array_key_first($question->stems);
        $file = get_file_storage()->get_file($question->contextid, 'qtype_bsexactmatch',
            'subquestion', $stemid, '/', 'frog.png');
        $this->assertNotFalse($file);
        $this->assertSame('test image', $file->get_content());
        $data = \question_load_questions([$record->id], 'qbe.idnumber')[$record->id];
        $xml = $format->writequestion($data);
        $this->assertStringContainsString('type="bsexactmatch"', $xml);
        $this->assertStringContainsString('dGVzdCBpbWFnZQ==', $xml);
        $imported = $format->readquestions(["<quiz>\n", $xml, "</quiz>\n"]);
        $this->assertSame('bsexactmatch', $imported[0]->qtype);
        $this->assertEquals(4, $imported[0]->defaultmark);
    }

    public function test_missing_options_fail_closed(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator()->get_plugin_generator('core_question');
        $category = $generator->create_question_category();
        $created = $generator->create_question('bsexactmatch', 'foursubq', ['category' => $category->id]);
        $DB->delete_records('qtype_match_options', ['questionid' => $created->id]);
        $this->expectException(\moodle_exception::class);
        \question_load_questions([$created->id], 'qbe.idnumber');
    }

    public function test_subquestion_files_move_and_delete_with_question(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $qgenerator = $generator->get_plugin_generator('core_question');
        $category = $qgenerator->create_question_category();
        $created = $qgenerator->create_question('bsexactmatch', 'foursubq', ['category' => $category->id]);
        $subs = $DB->get_records('qtype_match_subquestions', ['questionid' => $created->id], 'id');
        $stem = reset($subs);
        $fs = get_file_storage();
        $fs->create_file_from_string([
            'contextid' => $category->contextid, 'component' => 'qtype_bsexactmatch', 'filearea' => 'subquestion',
            'itemid' => $stem->id, 'filepath' => '/', 'filename' => 'stem.png',
        ], 'stem');
        $destination = \context_course::instance($generator->create_course()->id);
        $type = \question_bank::get_qtype('bsexactmatch');
        $type->move_files($created->id, $category->contextid, $destination->id);
        $this->assertFalse($fs->get_file($category->contextid, 'qtype_bsexactmatch', 'subquestion',
            $stem->id, '/', 'stem.png'));
        $this->assertNotFalse($fs->get_file($destination->id, 'qtype_bsexactmatch', 'subquestion',
            $stem->id, '/', 'stem.png'));
        $type->delete_question($created->id, $destination->id);
        $this->assertFalse($fs->get_file($destination->id, 'qtype_bsexactmatch', 'subquestion',
            $stem->id, '/', 'stem.png'));
    }

    public function test_xml_rejects_duplicate_answer_fields(): void {
        $this->resetAfterTest();
        $xml = file_get_contents(__DIR__ . '/fixtures/import.xml');
        $xml = str_replace('<answer><text>Amphibian</text></answer>',
            '<answer><text>Amphibian</text></answer><answer><text>Mammal</text></answer>', $xml);
        $this->expectException(\moodle_exception::class);
        (new \qformat_xml())->readquestions([$xml]);
    }

    public function test_edit_form_accepts_valid_configuration(): void {
        global $CFG;
        require_once($CFG->dirroot . '/question/type/edit_question_form.php');
        require_once($CFG->dirroot . '/question/type/bsexactmatch/edit_bsexactmatch_form.php');
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator()->get_plugin_generator('core_question');
        $category = $generator->create_question_category();
        $created = $generator->create_question('bsexactmatch', 'foursubq', ['category' => $category->id]);
        $data = \question_load_questions([$created->id], 'qbe.idnumber')[$created->id];
        $formdata = \test_question_maker::get_question_form_data('bsexactmatch');
        $formdata->category = "{$category->id},{$category->contextid}";
        \qtype_bsexactmatch_edit_form::mock_submit((array)$formdata);
        $form = \qtype_bsexactmatch_test_helper::get_question_editing_form($category, $data);
        $this->assertTrue($form->is_validated());
    }

    public function test_editing_form_loads_stem_files_into_draft(): void {
        global $CFG, $DB, $USER;
        require_once($CFG->dirroot . '/question/type/edit_question_form.php');
        require_once($CFG->dirroot . '/question/type/bsexactmatch/edit_bsexactmatch_form.php');
        $this->resetAfterTest();
        $this->setAdminUser();
        $generator = $this->getDataGenerator()->get_plugin_generator('core_question');
        $category = $generator->create_question_category();
        $created = $generator->create_question('bsexactmatch', 'foursubq', ['category' => $category->id]);
        $subs = $DB->get_records('qtype_match_subquestions', ['questionid' => $created->id], 'id');
        $stem = reset($subs);
        $DB->set_field('qtype_match_subquestions', 'questiontext',
            $stem->questiontext . ' <img src="@@PLUGINFILE@@/stem.png">', ['id' => $stem->id]);
        $fs = get_file_storage();
        $fs->create_file_from_string([
            'contextid' => $category->contextid, 'component' => 'qtype_bsexactmatch', 'filearea' => 'subquestion',
            'itemid' => $stem->id, 'filepath' => '/', 'filename' => 'stem.png',
        ], 'stem');
        $data = \question_load_questions([$created->id], 'qbe.idnumber')[$created->id];
        $form = \qtype_bsexactmatch_test_helper::get_question_editing_form($category, $data);
        $form->set_data($data);
        $draftid = $data->subquestions[0]['itemid'];
        $this->assertNotFalse($fs->get_file(\context_user::instance($USER->id)->id,
            'user', 'draft', $draftid, '/', 'stem.png'));
    }

    public function test_backup_reuses_identical_question_with_file(): void {
        $this->backup_restore(false);
    }

    public function test_backup_recreates_question_with_file(): void {
        $this->backup_restore(true);
    }

    private function backup_restore(bool $deleteoriginal): void {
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
        $questioncontext = $deleteoriginal ? \context_module::instance($quiz->cmid) : \context_course::instance($course->id);
        $category = $qgenerator->create_question_category(['contextid' => $questioncontext->id]);
        $created = $qgenerator->create_question('bsexactmatch', 'foursubq', ['category' => $category->id]);
        $subquestions = $DB->get_records('qtype_match_subquestions', ['questionid' => $created->id], 'id');
        $first = reset($subquestions);
        $DB->set_field('qtype_match_subquestions', 'questiontext',
            $first->questiontext . ' <img src="@@PLUGINFILE@@/image.png">', ['id' => $first->id]);
        get_file_storage()->create_file_from_string([
            'contextid' => $category->contextid, 'component' => 'qtype_bsexactmatch', 'filearea' => 'subquestion',
            'itemid' => $first->id, 'filepath' => '/', 'filename' => 'image.png',
        ], 'test stem image');
        quiz_add_quiz_question($created->id, $quiz, 0, 4);
        if ($deleteoriginal) {
            $student = $generator->create_user();
            $generator->enrol_user($student->id, $course->id, 'student');
            $this->setUser($student);
            $quizobj = \mod_quiz\quiz_settings::create($quiz->id, $student->id);
            $quba = \question_engine::make_questions_usage_by_activity('mod_quiz', $quizobj->get_context());
            $quba->set_preferred_behaviour('deferredfeedback');
            $attempt = quiz_create_attempt($quizobj, 1, null, time(), false, $student->id);
            quiz_start_new_attempt($quizobj, $quba, $attempt, 1, time());
            quiz_attempt_save_started($quizobj, $quba, $attempt);
            $quba->process_action(1, $quba->get_question_attempt(1)->get_question()->get_correct_response());
            $quba->finish_all_questions();
            \question_engine::save_questions_usage_by_activity($quba);
            $this->setAdminUser();
        }
        $mode = $deleteoriginal ? \backup::MODE_GENERAL : \backup::MODE_IMPORT;
        $bc = new \backup_controller(\backup::TYPE_1ACTIVITY, $quiz->cmid, \backup::FORMAT_MOODLE,
            \backup::INTERACTIVE_NO, $mode, $USER->id);
        $backupid = $deleteoriginal ? 'exactmatch-portable-backup' : $bc->get_backupid();
        $bc->execute_plan();
        if ($deleteoriginal) {
            $archive = $bc->get_results()['backup_destination'];
            $archive->extract_to_pathname(get_file_packer('application/vnd.moodle.backup'),
                $CFG->dataroot . '/temp/backup/' . $backupid);
        }
        $bc->destroy();
        if ($deleteoriginal) {
            \core_courseformat\formatactions::cm($course->id)->delete($quiz->cmid);
            question_delete_question($created->id);
        }
        $destination = $deleteoriginal ? $generator->create_course() : $course;
        $rc = new \restore_controller($backupid, $destination->id, \backup::INTERACTIVE_NO,
            $mode, $USER->id, \backup::TARGET_CURRENT_ADDING);
        $this->assertTrue($rc->execute_precheck());
        $rc->execute_plan();
        $rc->destroy();
        $questions = $DB->get_records('question', ['qtype' => 'bsexactmatch']);
        $this->assertCount(1, $questions);
        $question = \question_bank::load_question(reset($questions)->id);
        $this->assertInstanceOf(\qtype_bsexactmatch_question::class, $question);
        $stemid = array_key_first($question->stems);
        $file = get_file_storage()->get_file($question->contextid, 'qtype_bsexactmatch',
            'subquestion', $stemid, '/', 'image.png');
        $this->assertNotFalse($file);
        $this->assertSame('test stem image', $file->get_content());
        if ($deleteoriginal) {
            $modules = get_fast_modinfo($destination->id)->get_instances_of('quiz');
            $restoredquiz = reset($modules);
            $attempts = $DB->get_records('quiz_attempts', ['quiz' => $restoredquiz->instance]);
            $this->assertCount(1, $attempts);
            $quba = \question_engine::load_questions_usage_by_activity(reset($attempts)->uniqueid);
            $this->assertEquals(1, $quba->get_question_attempt(1)->get_fraction());
            $this->assertEquals([1, \question_state::$gradedright],
                $quba->get_question_attempt(1)->get_question()->grade_response(
                    $quba->get_question_attempt(1)->get_last_qt_data()));
        }
        if (!$deleteoriginal) {
            $this->assertEquals($created->id, $question->id);
        }
        $question->start_attempt(new \question_attempt_step(), 1);
        $correct = $question->get_correct_response();
        $this->assertEquals([1, \question_state::$gradedright], $question->grade_response($correct));
        $correct[array_key_first($correct)] = 0;
        $this->assertEquals([-0.25, \question_state::$gradedwrong], $question->grade_response($correct));
    }
}
