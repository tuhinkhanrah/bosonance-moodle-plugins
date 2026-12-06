<?php
namespace qtype_bsconditional;
defined('MOODLE_INTERNAL') || die();
global $CFG;
require_once($CFG->dirroot . '/question/engine/tests/helpers.php');
require_once($CFG->dirroot . '/question/type/bsconditional/questiontype.php');

final class grading_test extends \qbehaviour_walkthrough_test_base {
    public function test_alternative_exact_sets_with_shuffling(): void {
        for ($mask = 0; $mask < 16; $mask++) {
            $question = \test_question_maker::make_question('bsconditional');
            $question->partialfraction = 0;
            $question->wrongfraction = -0.5;
            $question->exactonly = 1;
            $question->acceptedsets = [[1], [1, 3]];
            $ids = array_keys($question->answers);
            foreach ($ids as $i => $id) {
                $question->answers[$id]->fraction = in_array($i, [0, 2], true) ? 0.5 : 0;
            }
            $this->start_attempt_at_question($question, 'deferredfeedback', 4);
            $response = [];
            foreach ($question->get_order($this->quba->get_question_attempt($this->slot)) as $position => $id) {
                if ($mask & (1 << array_search($id, $ids))) {
                    $response["choice$position"] = 1;
                }
            }
            if ($response) {
                $this->process_submission($response);
            }
            $this->finish();
            $this->check_current_mark($mask === 0 ? null : (in_array($mask, [1, 5], true) ? 4 : -2));
        }
    }

    public function test_exact_only_all_response_masks(): void {
        foreach ([2, 4] as $mark) {
            for ($correctmask = 1; $correctmask < 16; $correctmask++) {
                for ($mask = 0; $mask < 16; $mask++) {
                    $question = \test_question_maker::make_question('bsconditional');
                    $question->defaultmark = $mark;
                    $question->partialfraction = 0;
                    $question->wrongfraction = -0.5;
                    $question->exactonly = 1;
                    $ids = array_keys($question->answers);
                    $count = substr_count(decbin($correctmask), '1');
                    foreach ($ids as $i => $id) {
                        $question->answers[$id]->fraction = ($correctmask & (1 << $i)) ? 1 / $count : 0;
                    }
                    $this->start_attempt_at_question($question, 'deferredfeedback', $mark);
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
                    $this->check_current_mark($mask === 0 ? null : ($mask === $correctmask ? $mark : -$mark / 2));
                }
            }
        }
    }

    public function test_all_masks_with_shuffled_choices(): void {
        for ($correctmask = 1; $correctmask < 16; $correctmask++) {
            for ($mask = 0; $mask < 16; $mask++) {
                $question = \test_question_maker::make_question('bsconditional');
                $ids = array_keys($question->answers);
                $count = substr_count(decbin($correctmask), '1');
                foreach ($ids as $i => $id) {
                    $question->answers[$id]->fraction = ($correctmask & (1 << $i)) ? 1 / $count : 0;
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
                $expected = $mask === 0 ? null : (
                    ($mask & ~$correctmask) ? -1
                    : ($mask === $correctmask ? 4 : substr_count(decbin($mask), '1'))
                );
                $this->check_current_mark($expected);
            }
        }
    }

    public function test_unsupported_behaviour_is_rejected(): void {
        $this->expectException(\moodle_exception::class);
        $this->start_attempt_at_question(\test_question_maker::make_question('bsconditional'), 'interactive', 4);
    }

    public function test_wrong_quiz_mark_is_rejected(): void {
        $this->expectException(\moodle_exception::class);
        $this->start_attempt_at_question(\test_question_maker::make_question('bsconditional'), 'deferredfeedback', 1);
    }

    public function test_native_renderer_renders_choices(): void {
        $question = \test_question_maker::make_question('bsconditional');
        $this->start_attempt_at_question($question, 'deferredfeedback', 4);
        $html = $this->quba->render_question($this->slot, $this->displayoptions, 1);
        $this->assertStringContainsString('type="checkbox"', $html);
    }

    public function test_invalid_options_are_rejected(): void {
        $form = \test_question_maker::get_question_form_data('bsconditional');
        $this->assertTrue(\qtype_bsconditional::valid_exam_options($form));
        foreach ([['defaultmark', 0], ['single', 1], ['fraction', [0, 0, 0, 0]],
                ['fraction', [1.01, 0, 0, 0]], ['fraction', ['NaN', 0, 0, 0]],
                ['fraction', [1, 0.000000001, 0, 0]], ['partialfraction', 1.01],
                ['wrongfraction', 0.5], ['wrongfraction', -0.00000001]] as [$property, $value]) {
            $invalid = clone $form;
            $invalid->$property = $value;
            $this->assertFalse(\qtype_bsconditional::valid_exam_options($invalid));
        }
        $form->exactonly = 1;
        $this->assertFalse(\qtype_bsconditional::valid_exam_options($form));
        $form->partialfraction = 0;
        $this->assertTrue(\qtype_bsconditional::valid_exam_options($form));
        $form->exactonly = 2;
        $this->assertFalse(\qtype_bsconditional::valid_exam_options($form));
    }

    public function test_alternative_sets_are_validated(): void {
        $form = \test_question_maker::get_question_form_data('bsconditional');
        $form->partialfraction = 0;
        $form->exactonly = 1;
        $form->acceptedsets = '[[1],[1,3]]';
        $this->assertTrue(\qtype_bsconditional::valid_exam_options($form));
        foreach (['[]', '[[3,1]]', '[[1],[1]]', '[[1,5]]', '[[1]]', '[[1,"3"]]'] as $invalid) {
            $form->acceptedsets = $invalid;
            $this->assertFalse(\qtype_bsconditional::valid_exam_options($form), $invalid);
        }
        $form->acceptedsets = '[[1],[1,3]]';
        $form->exactonly = 0;
        $this->assertFalse(\qtype_bsconditional::valid_exam_options($form));
    }

    public function test_other_declared_marks_and_fraction(): void {
        $question = \test_question_maker::make_question('bsconditional');
        $question->defaultmark = 6;
        $question->partialfraction = 0.5;
        $question->wrongfraction = -0.5;
        $question->shuffleanswers = false;
        $this->start_attempt_at_question($question, 'deferredfeedback', 6);
        $this->process_submission(['choice0' => 1]);
        $this->finish();
        $this->check_current_mark(3);
    }

    public function test_either_of_two_correct_options_can_earn_full_credit(): void {
        for ($mask = 0; $mask < 16; $mask++) {
            $question = \test_question_maker::make_question('bsconditional');
            $question->partialfraction = 1;
            $question->wrongfraction = -0.5;
            $question->shuffleanswers = false;
            $this->start_attempt_at_question($question, 'deferredfeedback', 4);
            $ids = array_keys($question->answers);
            $correctmask = 0;
            $response = [];
            foreach ($ids as $position => $id) {
                if ($question->answers[$id]->fraction > 0) {
                    $correctmask |= 1 << $position;
                }
                if ($mask & (1 << $position)) {
                    $response['choice' . $position] = 1;
                }
            }
            if ($response) {
                $this->process_submission($response);
            }
            $this->finish();
            $this->check_current_mark($mask === 0 ? null : (($mask & ~$correctmask) ? -2 : 4));
        }
    }
}
