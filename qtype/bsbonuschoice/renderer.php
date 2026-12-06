<?php
defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/question/type/multichoice/renderer.php');

trait qtype_bsbonuschoice_rendering {
    public function formulation_and_controls(question_attempt $qa, question_display_options $options) {
        $options = clone $options;
        $options->correctness = false;
        $options->feedback = false;
        return parent::formulation_and_controls($qa, $options);
    }

    public function specific_feedback(question_attempt $qa) {
        return '';
    }

    public function correct_response(question_attempt $qa) {
        return '';
    }
}

class qtype_bsbonuschoice_single_renderer extends qtype_multichoice_single_renderer {
    use qtype_bsbonuschoice_rendering;
}

class qtype_bsbonuschoice_multi_renderer extends qtype_multichoice_multi_renderer {
    use qtype_bsbonuschoice_rendering;
}
