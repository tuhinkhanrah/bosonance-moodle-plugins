<?php
defined('MOODLE_INTERNAL') || die();
require_once($CFG->dirroot . '/question/type/match/question.php');

class qtype_bsexactmatch_question extends qtype_match_question {
    public function get_min_fraction() {
        return -0.25;
    }

    public function make_behaviour(question_attempt $qa, $preferredbehaviour) {
        if ($preferredbehaviour !== 'deferredfeedback') {
            throw new moodle_exception('unsupportedbehaviour', 'qtype_bsexactmatch');
        }
        if ((float)$qa->get_max_mark() !== 4.0) {
            throw new moodle_exception('invalidmaxmark', 'qtype_bsexactmatch');
        }
        return parent::make_behaviour($qa, $preferredbehaviour);
    }

    public function grade_response(array $response) {
        if (!$this->is_gradable_response($response)) {
            return [0, question_state::$gradedwrong];
        }
        foreach ($this->stemorder as $key => $stemid) {
            $choice = $response[$this->field($key)] ?? 0;
            if (!$choice || !isset($this->choiceorder[$choice])
                    || $this->choiceorder[$choice] != $this->right[$stemid]) {
                return [-0.25, question_state::$gradedwrong];
            }
        }
        return [1, question_state::$gradedright];
    }

    private function safe_choices(array $response): array {
        foreach ($this->stemorder as $key => $unused) {
            $field = $this->field($key);
            if (!empty($response[$field]) && !isset($this->choiceorder[$response[$field]])) {
                $response[$field] = 0;
            }
        }
        return $response;
    }

    public function summarise_response(array $response) {
        return parent::summarise_response($this->safe_choices($response));
    }

    public function classify_response(array $response) {
        return parent::classify_response($this->safe_choices($response));
    }

    public function get_num_parts_right(array $response) {
        return parent::get_num_parts_right($this->safe_choices($response));
    }

    public function check_file_access($qa, $options, $component, $filearea, $args, $forcedownload) {
        if ($component === 'qtype_bsexactmatch' && $filearea === 'subquestion') {
            return array_key_exists(reset($args), $this->stems);
        }
        if ($component === 'qtype_match' && $filearea === 'subquestion') {
            return false;
        }
        return parent::check_file_access($qa, $options, $component, $filearea, $args, $forcedownload);
    }
}
