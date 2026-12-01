<?php
defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/question/type/numerical/question.php');

class qtype_bsnegativenum_question extends qtype_numerical_question {
    public function get_min_fraction() {
        foreach ($this->answers as $answer) {
            if ($answer->answer === '*') {
                return (float)$answer->fraction;
            }
        }
        throw new moodle_exception('invalidoptions', 'qtype_bsnegativenum');
    }

    public function make_behaviour(question_attempt $qa, $preferredbehaviour) {
        if ($preferredbehaviour !== 'deferredfeedback') {
            throw new moodle_exception('unsupportedbehaviour', 'qtype_bsnegativenum');
        }
        if ((float)$qa->get_max_mark() !== (float)$this->defaultmark) {
            throw new moodle_exception('invalidmaxmark', 'qtype_bsnegativenum');
        }
        return parent::make_behaviour($qa, $preferredbehaviour);
    }

    public function grade_response(array $response) {
        if (!$this->is_gradable_response($response)) {
            return [0, question_state::$gradedwrong];
        }
        $rawanswer = $response['answer'];
        if ($this->is_complete_response($response)
                && (!is_numeric($rawanswer) || qtype_bsnegativenum::is_safe_number($rawanswer))) {
            [$fraction] = parent::grade_response($response);
            if ($fraction == 1) {
                return [1, question_state::$gradedright];
            }
        }
        return [$this->get_min_fraction(), question_state::$gradedwrong];
    }

    public function classify_response(array $response) {
        $classification = parent::classify_response($response);
        if ($this->is_gradable_response($response)) {
            [$fraction] = $this->grade_response($response);
            $classification[$this->id]->fraction = $fraction;
            if ($fraction < 0) {
                foreach ($this->answers as $answer) {
                    if ($answer->answer === '*') {
                        $classification[$this->id]->responseclassid = $answer->id;
                        break;
                    }
                }
            }
        }
        return $classification;
    }
}
