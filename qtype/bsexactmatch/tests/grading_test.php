<?php
namespace qtype_bsexactmatch;
defined('MOODLE_INTERNAL') || die();
global $CFG;
require_once($CFG->dirroot . '/question/engine/tests/helpers.php');
require_once($CFG->dirroot . '/question/type/bsexactmatch/questiontype.php');

final class grading_test extends \qbehaviour_walkthrough_test_base {
    public function test_all_shuffled_response_combinations(): void {
        for ($encoded = 0; $encoded < 64; $encoded++) {
            $question = \test_question_maker::make_question('bsexactmatch');
            $this->start_attempt_at_question($question, 'deferredfeedback', 4);
            $right = $question->get_correct_response();
            $response = [];
            $value = $encoded;
            $hasresponse = false;
            $perfect = true;
            foreach ($right as $field => $correct) {
                $choice = $value % 4;
                $value = intdiv($value, 4);
                $response[$field] = $choice;
                $hasresponse = $hasresponse || $choice !== 0;
                $perfect = $perfect && $choice == $correct;
            }
            if ($hasresponse) {
                $this->process_submission($response);
            }
            $this->finish();
            $this->check_current_mark(!$hasresponse ? null : ($perfect ? 4 : -1));
        }
    }

    public function test_unsupported_behaviour_is_rejected(): void {
        $this->expectException(\moodle_exception::class);
        $this->start_attempt_at_question(\test_question_maker::make_question('bsexactmatch'), 'interactive', 4);
    }

    public function test_wrong_quiz_mark_is_rejected(): void {
        $this->expectException(\moodle_exception::class);
        $this->start_attempt_at_question(\test_question_maker::make_question('bsexactmatch'), 'deferredfeedback', 1);
    }

    public function test_invalid_choice_is_wrong_without_breaking_response_handling(): void {
        $question = \test_question_maker::make_question('bsexactmatch');
        $this->start_attempt_at_question($question, 'deferredfeedback', 4);
        $this->process_submission(['sub0' => 99999]);
        $this->finish();
        $this->check_current_mark(-1);
        $this->assertIsArray($question->classify_response(['sub0' => 99999]));
    }

    public function test_stem_file_rendering_and_access(): void {
        $question = \test_question_maker::make_question('bsexactmatch');
        $stemid = array_key_first($question->stems);
        $question->stems[$stemid] .= ' <img src="@@PLUGINFILE@@/stem.png">';
        $this->start_attempt_at_question($question, 'deferredfeedback', 4);
        $attempt = $this->quba->get_question_attempt($this->slot);
        $this->assertTrue($question->check_file_access($attempt, $this->displayoptions,
            'qtype_bsexactmatch', 'subquestion', [$stemid], false));
        $this->assertFalse($question->check_file_access($attempt, $this->displayoptions,
            'qtype_bsexactmatch', 'subquestion', [99999], false));
        $html = $this->quba->render_question($this->slot, $this->displayoptions, 1);
        $this->assertStringContainsString('/qtype_bsexactmatch/subquestion/', $html);
    }

    public function test_invalid_configurations_are_rejected(): void {
        $form = \test_question_maker::get_question_form_data('bsexactmatch');
        $this->assertTrue(\qtype_bsexactmatch::valid_exam_options($form));
        foreach ([
            ['defaultmark', 1],
            ['subanswers', ['', 'mammal', 'amphibian', 'insect']],
            ['subanswers', ['same', 'same', 'same', 'same']],
            ['subquestions', [$form->subquestions[0], $form->subquestions[0], $form->subquestions[2],
                $form->subquestions[3]]],
        ] as [$property, $value]) {
            $invalid = clone $form;
            $invalid->$property = $value;
            if ($property === 'subquestions') {
                $invalid->subanswers[1] = $invalid->subanswers[0];
            }
            $this->assertFalse(\qtype_bsexactmatch::valid_exam_options($invalid));
        }
    }
}
