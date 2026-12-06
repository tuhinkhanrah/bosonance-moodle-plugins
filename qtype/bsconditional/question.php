<?php
defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/question/type/multichoice/question.php');

class qtype_bsconditional_question extends qtype_multichoice_multi_question {
    public $partialfraction;
    public $wrongfraction;
    public $exactonly = 0;
    public $acceptedsets = [];

    public function get_min_fraction() {
        return (float)$this->wrongfraction;
    }

    public function make_behaviour(question_attempt $qa, $preferredbehaviour) {
        if ($preferredbehaviour !== 'deferredfeedback') {
            throw new moodle_exception('unsupportedbehaviour', 'qtype_bsconditional');
        }
        if ((float)$qa->get_max_mark() !== (float)$this->defaultmark) {
            throw new moodle_exception('invalidmaxmark', 'qtype_bsconditional');
        }
        return parent::make_behaviour($qa, $preferredbehaviour);
    }

    public function grade_response(array $response) {
        if (!$this->is_gradable_response($response)) {
            return [0, question_state::$gradedwrong];
        }
        if ($this->acceptedsets) {
            $positions = array_flip(array_keys($this->answers));
            $selected = [];
            foreach ($this->order as $key => $answerid) {
                if (!empty($response[$this->field($key)])) {
                    $selected[] = $positions[$answerid] + 1;
                }
            }
            sort($selected);
            $fraction = in_array($selected, $this->acceptedsets, true) ? 1.0 : (float)$this->wrongfraction;
            return [$fraction, question_state::graded_state_for_fraction($fraction)];
        }
        $correct = 0;
        $selected = 0;
        foreach ($this->order as $key => $answerid) {
            $iscorrect = $this->answers[$answerid]->fraction > 0;
            $correct += $iscorrect ? 1 : 0;
            if (!empty($response[$this->field($key)])) {
                if (!$iscorrect) {
                    return [(float)$this->wrongfraction, question_state::$gradedwrong];
                }
                $selected++;
            }
        }
        if ($selected !== $correct && $this->exactonly) {
            return [(float)$this->wrongfraction, question_state::$gradedwrong];
        }
        $fraction = $selected === $correct ? 1.0 : $selected * (float)$this->partialfraction;
        return [$fraction, question_state::graded_state_for_fraction($fraction)];
    }

    public function get_correct_response() {
        if (!$this->acceptedsets) {
            return parent::get_correct_response();
        }
        $ids = array_keys($this->answers);
        $accepted = $this->acceptedsets[0];
        $response = [];
        foreach ($this->order as $key => $answerid) {
            $position = array_search($answerid, $ids, true) + 1;
            if (in_array($position, $accepted, true)) {
                $response[$this->field($key)] = 1;
            }
        }
        return $response;
    }

    public function get_right_answer_summary() {
        return $this->acceptedsets ? null : parent::get_right_answer_summary();
    }

    public function get_renderer(moodle_page $page) {
        return $this->acceptedsets ? $page->get_renderer('qtype_bsconditional') : parent::get_renderer($page);
    }
}
