<?php
defined('MOODLE_INTERNAL') || die();
require_once($CFG->dirroot . '/question/type/numerical/tests/helper.php');

class qtype_bsbonusnum_test_helper extends qtype_numerical_test_helper {
    public function get_test_questions() {
        return ['pi'];
    }

    public function get_bsbonusnum_question_form_data_pi() {
        $form = $this->get_numerical_question_form_data_pi();
        $form->qtype = 'bsbonusnum';
        $form->defaultmark = 4;
        return $form;
    }

    public function make_bsbonusnum_question_pi() {
        question_bank::load_question_definition_classes('bsbonusnum');
        $native = $this->make_numerical_question_pi();
        $question = new qtype_bsbonusnum_question();
        foreach (get_object_vars($native) as $key => $value) {
            $question->$key = $value;
        }
        $question->qtype = question_bank::get_qtype('bsbonusnum');
        $question->defaultmark = 4;
        return $question;
    }
}
