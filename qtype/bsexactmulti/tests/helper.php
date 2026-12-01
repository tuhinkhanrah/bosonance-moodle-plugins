<?php
defined('MOODLE_INTERNAL') || die();
require_once($CFG->dirroot . '/question/type/multichoice/tests/helper.php');

class qtype_bsexactmulti_test_helper extends qtype_multichoice_test_helper {
    public function get_test_questions() {
        return ['two_of_four'];
    }

    public function get_bsexactmulti_question_form_data_two_of_four() {
        $form = $this->get_multichoice_question_form_data_two_of_four();
        $form->qtype = 'bsexactmulti';
        $form->defaultmark = 4;
        return $form;
    }

    public function make_bsexactmulti_question_two_of_four() {
        question_bank::load_question_definition_classes('bsexactmulti');
        $native = test_question_maker::make_a_multichoice_multi_question();
        $question = new qtype_bsexactmulti_question();
        foreach (get_object_vars($native) as $key => $value) {
            $question->$key = $value;
        }
        $question->qtype = question_bank::get_qtype('bsexactmulti');
        $question->defaultmark = 4;
        return $question;
    }
}
