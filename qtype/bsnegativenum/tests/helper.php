<?php
defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/question/type/numerical/tests/helper.php');

class qtype_bsnegativenum_test_helper extends qtype_numerical_test_helper {
    public function get_test_questions() {
        return ['pi'];
    }

    public function get_bsnegativenum_question_form_data_pi() {
        $form = $this->get_numerical_question_form_data_pi();
        $form->qtype = 'bsnegativenum';
        $form->defaultmark = 4;
        $form->answer = ['3.14', '*', '', '', '', ''];
        $form->fraction = ['1.0', '-0.25', '0.0', '0.0', '0.0', '0.0'];
        $form->tolerance = [0.01, 0, 0, 0, 0, 0];
        $form->feedback = [$form->feedback[0], $form->feedback[5], $form->feedback[5],
                $form->feedback[5], $form->feedback[5], $form->feedback[5]];
        return $form;
    }

    public function make_bsnegativenum_question_pi() {
        question_bank::load_question_definition_classes('bsnegativenum');
        $native = $this->make_numerical_question_pi();
        $question = new qtype_bsnegativenum_question();
        foreach (get_object_vars($native) as $key => $value) {
            $question->$key = $value;
        }
        $question->answers = [
            13 => new qtype_numerical_answer(13, '3.14', 1, '', FORMAT_HTML, 0.01),
            14 => new qtype_numerical_answer(14, '*', -0.25, '', FORMAT_HTML, 0),
        ];
        $question->qtype = question_bank::get_qtype('bsnegativenum');
        $question->defaultmark = 4;
        $question->unitdisplay = qtype_numerical::UNITNONE;
        return $question;
    }
}
