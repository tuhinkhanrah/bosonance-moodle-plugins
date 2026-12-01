<?php
defined('MOODLE_INTERNAL') || die();
require_once($CFG->dirroot . '/question/type/match/tests/helper.php');

class qtype_bsexactmatch_test_helper extends qtype_match_test_helper {
    public function get_test_questions() {
        return ['foursubq'];
    }

    public function get_bsexactmatch_question_form_data_foursubq() {
        $form = $this->get_match_question_form_data_foursubq();
        $form->qtype = 'bsexactmatch';
        $form->defaultmark = 4;
        return $form;
    }

    public function make_bsexactmatch_question_foursubq() {
        question_bank::load_question_definition_classes('bsexactmatch');
        $native = self::make_match_question_foursubq();
        $question = new qtype_bsexactmatch_question();
        foreach (get_object_vars($native) as $key => $value) {
            $question->$key = $value;
        }
        $question->qtype = question_bank::get_qtype('bsexactmatch');
        $question->defaultmark = 4;
        return $question;
    }
}
