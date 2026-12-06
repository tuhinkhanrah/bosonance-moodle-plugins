<?php
defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/question/type/numerical/question.php');

class qtype_bsbonusnum_question extends qtype_numerical_question {
    public function make_behaviour(question_attempt $qa, $preferredbehaviour) {
        if ($preferredbehaviour !== 'deferredfeedback') {
            throw new moodle_exception('unsupportedbehaviour', 'qtype_bsbonusnum');
        }
        if ((float)$this->defaultmark <= 0 || (float)$qa->get_max_mark() !== (float)$this->defaultmark) {
            throw new moodle_exception('invalidmaxmark', 'qtype_bsbonusnum');
        }
        return parent::make_behaviour($qa, $preferredbehaviour);
    }

    public function is_gradable_response(array $response) {
        return true;
    }

    public function is_complete_response(array $response) {
        return true;
    }

    public function get_validation_error(array $response) {
        return '';
    }

    public function grade_response(array $response) {
        return [1.0, question_state::$gradedright];
    }

    public function get_correct_response() {
        return [];
    }

    public function get_renderer(moodle_page $page) {
        return $page->get_renderer('qtype_bsbonusnum');
    }
}
