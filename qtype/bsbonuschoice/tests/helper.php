<?php
defined('MOODLE_INTERNAL') || die();
require_once($CFG->dirroot . '/question/type/multichoice/tests/helper.php');

class qtype_bsbonuschoice_test_helper extends qtype_multichoice_test_helper {
    public function get_test_questions() {
        return ['one_of_four', 'two_of_four'];
    }

    public function get_bsbonuschoice_question_form_data_one_of_four() {
        $form = $this->get_multichoice_question_form_data_one_of_four();
        $form->qtype = 'bsbonuschoice';
        $form->defaultmark = 4;
        return $form;
    }

    public function get_bsbonuschoice_question_form_data_two_of_four() {
        $form = $this->get_multichoice_question_form_data_two_of_four();
        $form->qtype = 'bsbonuschoice';
        $form->defaultmark = 4;
        return $form;
    }

    private function convert_question($native, $question) {
        foreach (get_object_vars($native) as $key => $value) {
            $question->$key = $value;
        }
        $question->qtype = question_bank::get_qtype('bsbonuschoice');
        $question->defaultmark = 4;
        return $question;
    }

    public function make_bsbonuschoice_question_one_of_four() {
        question_bank::load_question_definition_classes('bsbonuschoice');
        return $this->convert_question(test_question_maker::make_a_multichoice_single_question(),
                new qtype_bsbonuschoice_single_question());
    }

    public function make_bsbonuschoice_question_two_of_four() {
        question_bank::load_question_definition_classes('bsbonuschoice');
        return $this->convert_question(test_question_maker::make_a_multichoice_multi_question(),
                new qtype_bsbonuschoice_multi_question());
    }
}
