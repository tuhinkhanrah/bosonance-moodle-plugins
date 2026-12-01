<?php
defined('MOODLE_INTERNAL') || die();
require_once($CFG->dirroot . '/question/type/multichoice/tests/helper.php');

class qtype_bsconditional_test_helper extends qtype_multichoice_test_helper {
    public function get_test_questions() {
        return ['two_of_four'];
    }

    public function get_bsconditional_question_form_data_two_of_four() {
        $form = $this->get_multichoice_question_form_data_two_of_four();
        $form->qtype = 'bsconditional';
        $form->defaultmark = 4;
        $form->partialfraction = 0.25;
        $form->wrongfraction = -0.25;
        return $form;
    }

    public function make_bsconditional_question_two_of_four() {
        question_bank::load_question_definition_classes('bsconditional');
        $native = test_question_maker::make_a_multichoice_multi_question();
        $question = new qtype_bsconditional_question();
        foreach (get_object_vars($native) as $key => $value) {
            $question->$key = $value;
        }
        $question->qtype = question_bank::get_qtype('bsconditional');
        $question->defaultmark = 4;
        $question->partialfraction = 0.25;
        $question->wrongfraction = -0.25;
        return $question;
    }
}
