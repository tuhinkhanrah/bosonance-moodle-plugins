<?php
defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/question/type/multichoice/question.php');

class qtype_bsexactmulti_question extends qtype_multichoice_multi_question {
    public function get_min_fraction() {
        return -0.25;
    }

    public function make_behaviour(question_attempt $qa, $preferredbehaviour) {
        if ($preferredbehaviour !== 'deferredfeedback') {
            throw new moodle_exception('unsupportedbehaviour', 'qtype_bsexactmulti');
        }
        if ((float)$qa->get_max_mark() !== 4.0) {
            throw new moodle_exception('invalidmaxmark', 'qtype_bsexactmulti');
        }
        return parent::make_behaviour($qa, $preferredbehaviour);
    }

    public function grade_response(array $response) {
        if (!$this->is_gradable_response($response)) {
            return [0, question_state::$gradedwrong];
        }
        foreach ($this->order as $key => $answerid) {
            $selected = !empty($response[$this->field($key)]);
            if ($selected !== ($this->answers[$answerid]->fraction > 0)) {
                return [-0.25, question_state::$gradedwrong];
            }
        }
        return [1, question_state::$gradedright];
    }
}
