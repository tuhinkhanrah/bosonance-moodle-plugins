<?php
defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/question/type/numerical/renderer.php');

class qtype_bsnegativenum_renderer extends qtype_numerical_renderer {
    public function formulation_and_controls(question_attempt $qa, question_display_options $options) {
        $question = $qa->get_question();
        $response = $qa->get_last_qt_data();
        if ($options->correctness && $question->is_gradable_response($response)
                && (!$question->is_complete_response($response)
                    || (is_numeric($response['answer'])
                        && !qtype_bsnegativenum::is_safe_number($response['answer'])))) {
            $options = clone $options;
            $options->correctness = false;
        }
        return parent::formulation_and_controls($qa, $options);
    }

    public function specific_feedback(question_attempt $qa) {
        $response = $qa->get_last_qt_data();
        if (!$qa->get_question()->is_complete_response($response)
                || (is_numeric($response['answer'])
                    && !qtype_bsnegativenum::is_safe_number($response['answer']))) {
            return '';
        }
        return parent::specific_feedback($qa);
    }
}
