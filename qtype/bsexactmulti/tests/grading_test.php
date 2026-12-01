<?php
namespace qtype_bsexactmulti;
defined('MOODLE_INTERNAL') || die();
global $CFG;
require_once($CFG->dirroot . '/question/engine/tests/helpers.php');
require_once($CFG->dirroot . '/question/type/bsexactmulti/questiontype.php');

final class grading_test extends \qbehaviour_walkthrough_test_base {
    public function test_all_masks_with_shuffled_choices(): void {
        for ($count = 1; $count <= 4; $count++) {
            for ($mask = 0; $mask < 16; $mask++) {
                $question = \test_question_maker::make_question('bsexactmulti');
                $ids = array_keys($question->answers);
                foreach ($ids as $i => $id) {
                    $question->answers[$id]->fraction = $i < $count ? 1 / $count : 0;
                }
                $this->start_attempt_at_question($question, 'deferredfeedback', 4);
                $response = [];
                foreach ($question->get_order($this->quba->get_question_attempt($this->slot)) as $position => $id) {
                    if ($mask & (1 << array_search($id, $ids))) {
                        $response['choice' . $position] = 1;
                    }
                }
                if ($response) {
                    $this->process_submission($response);
                }
                $this->finish();
                $this->check_current_mark($mask === 0 ? null : ($mask === (1 << $count) - 1 ? 4 : -1));
            }
        }
    }

    public function test_unsupported_behaviour_is_rejected(): void {
        $this->expectException(\moodle_exception::class);
        $this->start_attempt_at_question(\test_question_maker::make_question('bsexactmulti'), 'interactive', 4);
    }

    public function test_wrong_quiz_mark_is_rejected(): void {
        $this->expectException(\moodle_exception::class);
        $this->start_attempt_at_question(\test_question_maker::make_question('bsexactmulti'), 'deferredfeedback', 1);
    }

    public function test_native_renderer_renders_choices(): void {
        $question = \test_question_maker::make_question('bsexactmulti');
        $this->start_attempt_at_question($question, 'deferredfeedback', 4);
        $html = $this->quba->render_question($this->slot, $this->displayoptions, 1);
        $this->assertStringContainsString('type="checkbox"', $html);
    }

    public function test_invalid_options_are_rejected(): void {
        $form = \test_question_maker::get_question_form_data('bsexactmulti');
        $this->assertTrue(\qtype_bsexactmulti::valid_exam_options($form));
        foreach ([['defaultmark', 1], ['single', 1], ['fraction', [0, 0, 0, 0]],
                ['fraction', [1.01, 0, 0, 0]], ['fraction', ['NaN', 0, 0, 0]],
                ['fraction', [1, 0.000000001, 0, 0]]] as [$property, $value]) {
            $invalid = clone $form;
            $invalid->$property = $value;
            $this->assertFalse(\qtype_bsexactmulti::valid_exam_options($invalid));
        }
    }
}
