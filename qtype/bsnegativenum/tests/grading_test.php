<?php
namespace qtype_bsnegativenum;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/question/engine/tests/helpers.php');
require_once($CFG->dirroot . '/question/type/bsnegativenum/questiontype.php');

final class grading_test extends \qbehaviour_walkthrough_test_base {
    public function test_deferred_feedback_marks(): void {
        foreach ([
            ['3.14', 4],
            ['3.145', 4],
            ['3.20', -1],
            ['0', -1],
            ['1e-500', -1],
            ['1e500', -1],
            ['not a number', -1],
            ['3.14 kg', -1],
            ['', null],
        ] as [$response, $mark]) {
            $question = \test_question_maker::make_question('bsnegativenum');
            $this->start_attempt_at_question($question, 'deferredfeedback', 4);
            if ($response !== '') {
                $this->process_submission(['answer' => $response]);
            }
            $this->finish();
            $this->check_current_mark($mark);
        }
    }

    public function test_unsupported_behaviour_is_rejected(): void {
        $question = \test_question_maker::make_question('bsnegativenum');
        $this->expectException(\moodle_exception::class);
        $this->start_attempt_at_question($question, 'interactive', 4);
    }

    public function test_other_quiz_maximum_is_rejected(): void {
        $question = \test_question_maker::make_question('bsnegativenum');
        $this->expectException(\moodle_exception::class);
        $this->start_attempt_at_question($question, 'deferredfeedback', 1);
    }

    public function test_response_classification_matches_marks(): void {
        $question = \test_question_maker::make_question('bsnegativenum');
        foreach (['5', 'not a number', '3.14 kg'] as $response) {
            $classification = $question->classify_response(['answer' => $response])[$question->id];
            $this->assertSame(14, $classification->responseclassid);
            $this->assertSame(-0.25, $classification->fraction);
        }
    }

    public function test_underflow_does_not_match_zero(): void {
        $question = \test_question_maker::make_question('bsnegativenum');
        $question->answers[13] = new \qtype_numerical_answer(13, '0', 1, '', FORMAT_HTML, 0);
        $this->assertSame(1, $question->grade_response(['answer' => '0'])[0]);
        $this->assertSame(-0.25, $question->grade_response(['answer' => '1e-500'])[0]);
    }

    public function test_invalid_unit_does_not_show_correct_feedback(): void {
        $question = \test_question_maker::make_question('bsnegativenum');
        $question->answers[13]->feedback = 'Correct answer feedback';
        $this->start_attempt_at_question($question, 'deferredfeedback', 4);
        $this->process_submission(['answer' => '3.14 kg']);
        $this->finish();
        $this->displayoptions->correctness = \question_display_options::VISIBLE;
        $this->displayoptions->feedback = \question_display_options::VISIBLE;
        $html = $this->quba->render_question($this->slot, $this->displayoptions, 1);
        $this->assertStringNotContainsString('Correct answer feedback', $html);
        $this->assertStringNotContainsString('class="correct"', $html);
    }

    public function test_option_validation_fails_closed(): void {
        $form = \test_question_maker::get_question_form_data('bsnegativenum');
        $this->assertTrue(\qtype_bsnegativenum::valid_exam_options($form));
        foreach ([
            ['defaultmark', 0],
            ['answer', ['*']],
            ['answer', ['INF']],
            ['answer', ['1e-500']],
            ['fraction', [0]],
            ['tolerance', [-1]],
            ['tolerance', ['NaN']],
            ['tolerance', ['1e-500']],
            ['unitrole', 0],
            ['unit', ['m']],
        ] as [$property, $value]) {
            $invalid = clone $form;
            $invalid->$property = $value;
            $this->assertFalse(\qtype_bsnegativenum::valid_exam_options($invalid), $property);
        }
    }

    public function test_other_declared_marks_and_wrong_fraction(): void {
        $question = \test_question_maker::make_question('bsnegativenum');
        $question->defaultmark = 3;
        $question->answers[14]->fraction = -0.5;
        $this->start_attempt_at_question($question, 'deferredfeedback', 3);
        $this->process_submission(['answer' => '5']);
        $this->finish();
        $this->check_current_mark(-1.5);
    }
}
