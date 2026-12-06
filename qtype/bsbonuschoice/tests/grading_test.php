<?php
namespace qtype_bsbonuschoice;
defined('MOODLE_INTERNAL') || die();
global $CFG;
require_once($CFG->dirroot . '/question/engine/tests/helpers.php');

final class grading_test extends \qbehaviour_walkthrough_test_base {
    public function test_full_credit_for_all_single_choice_responses(): void {
        $choices = count(\test_question_maker::make_question('bsbonuschoice', 'one_of_four')->answers);
        for ($position = -1; $position < $choices; $position++) {
            $question = \test_question_maker::make_question('bsbonuschoice', 'one_of_four');
            $this->start_attempt_at_question($question, 'deferredfeedback', 4);
            if ($position >= 0) {
                $this->process_submission(['answer' => $position]);
            }
            $this->finish();
            $this->check_current_mark(4);
            if ($position < 0) {
                $this->assertNull($question->summarise_response([]));
                $this->assertNotEmpty($question->classify_response([]));
            }
        }
    }

    public function test_full_credit_for_all_multiple_choice_responses(): void {
        for ($mask = 0; $mask < 16; $mask++) {
            $question = \test_question_maker::make_question('bsbonuschoice', 'two_of_four');
            $this->start_attempt_at_question($question, 'deferredfeedback', 4);
            $response = [];
            for ($position = 0; $position < 4; $position++) {
                if ($mask & (1 << $position)) {
                    $response["choice$position"] = 1;
                }
            }
            if ($response) {
                $this->process_submission($response);
            }
            $this->finish();
            $this->check_current_mark(4);
        }
    }

    public function test_unsupported_behaviour_is_rejected(): void {
        $this->expectException(\moodle_exception::class);
        $this->start_attempt_at_question(\test_question_maker::make_question('bsbonuschoice', 'two_of_four'),
                'interactive', 4);
    }

    public function test_wrong_quiz_mark_is_rejected(): void {
        $this->expectException(\moodle_exception::class);
        $this->start_attempt_at_question(\test_question_maker::make_question('bsbonuschoice', 'two_of_four'),
                'deferredfeedback', 1);
    }
}
