<?php
defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/question/type/multichoice/question.php');

trait qtype_bsbonuschoice_grading {
    public function make_behaviour(question_attempt $qa, $preferredbehaviour) {
        if ($preferredbehaviour !== 'deferredfeedback') {
            throw new moodle_exception('unsupportedbehaviour', 'qtype_bsbonuschoice');
        }
        if ((float)$this->defaultmark <= 0 || (float)$qa->get_max_mark() !== (float)$this->defaultmark) {
            throw new moodle_exception('invalidmaxmark', 'qtype_bsbonuschoice');
        }
        return parent::make_behaviour($qa, $preferredbehaviour);
    }

    public function is_gradable_response(array $response) {
        return true;
    }

    public function is_complete_response(array $response) {
        return true;
    }

    public function grade_response(array $response) {
        return [1.0, question_state::$gradedright];
    }

    public function get_correct_response() {
        return [];
    }

    public function get_min_fraction() {
        return 0;
    }
}

class qtype_bsbonuschoice_single_question extends qtype_multichoice_single_question {
    use qtype_bsbonuschoice_grading;

    public function summarise_response(array $response) {
        if (!isset($response['answer']) || !array_key_exists($response['answer'], $this->order)) {
            return null;
        }
        return parent::summarise_response($response);
    }

    public function classify_response(array $response) {
        $summary = $this->summarise_response($response);
        if ($summary === null) {
            return [$this->id => question_classified_response::no_response()];
        }
        return [$this->id => new question_classified_response($this->order[$response['answer']], $summary, 1.0)];
    }

    public function get_renderer(moodle_page $page) {
        return $page->get_renderer('qtype_bsbonuschoice', 'single');
    }
}

class qtype_bsbonuschoice_multi_question extends qtype_multichoice_multi_question {
    use qtype_bsbonuschoice_grading;

    public function get_renderer(moodle_page $page) {
        return $page->get_renderer('qtype_bsbonuschoice', 'multi');
    }
}
