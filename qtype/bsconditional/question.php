<?php
defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/question/type/multichoice/question.php');

class qtype_bsconditional_question extends qtype_multichoice_multi_question {
    public $partialfraction;
    public $wrongfraction;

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
        $fraction = $selected === $correct ? 1.0 : $selected * (float)$this->partialfraction;
        return [$fraction, question_state::graded_state_for_fraction($fraction)];
    }
}
