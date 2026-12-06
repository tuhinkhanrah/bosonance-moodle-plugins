<?php
namespace qtype_bsbonusnum;
defined('MOODLE_INTERNAL') || die();
global $CFG;
require_once($CFG->dirroot . '/question/engine/tests/helpers.php');

final class grading_test extends \qbehaviour_walkthrough_test_base {
    public function test_full_credit_for_blank_and_all_inputs(): void {
        foreach ([[], ['answer' => '0'], ['answer' => '3.14'], ['answer' => '123'],
                ['answer' => 'invalid']] as $response) {
            $question = \test_question_maker::make_question('bsbonusnum');
            $this->start_attempt_at_question($question, 'deferredfeedback', 4);
            if ($response) {
                $this->process_submission($response);
            }
            $this->finish();
            $this->check_current_mark(4);
        }
    }

    public function test_unsupported_behaviour_is_rejected(): void {
        $this->expectException(\moodle_exception::class);
        $this->start_attempt_at_question(\test_question_maker::make_question('bsbonusnum'), 'interactive', 4);
    }

    public function test_wrong_quiz_mark_is_rejected(): void {
        $this->expectException(\moodle_exception::class);
        $this->start_attempt_at_question(\test_question_maker::make_question('bsbonusnum'), 'deferredfeedback', 1);
    }
}
