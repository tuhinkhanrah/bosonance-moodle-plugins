<?php
defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/question/type/multichoice/questiontype.php');

class qtype_bsbonuschoice extends qtype_multichoice {
    protected function make_question_instance($questiondata) {
        question_bank::load_question_definition_classes($this->name());
        return $questiondata->options->single
                ? new qtype_bsbonuschoice_single_question()
                : new qtype_bsbonuschoice_multi_question();
    }

    public function can_analyse_responses() {
        return false;
    }

    public function import_from_xml($data, $question, qformat_xml $format, $extra = null) {
        if (($data['@']['type'] ?? '') !== $this->name()) {
            return false;
        }
        $grade = $data['#']['defaultgrade'][0]['#'] ?? null;
        $single = $data['#']['single'][0]['#'] ?? null;
        if (count($data['#']['defaultgrade'] ?? []) !== 1 || !is_numeric($grade)
                || !is_finite((float)$grade) || (float)$grade <= 0
                || count($data['#']['single'] ?? []) !== 1
                || !in_array($single, ['true', 'false', '1', '0'], true)
                || count($data['#']['answer'] ?? []) < 2) {
            throw new moodle_exception('invalidoptions', 'qtype_bsbonuschoice');
        }
        foreach ($data['#']['answer'] as $answer) {
            $fraction = $answer['@']['fraction'] ?? null;
            $text = $answer['#']['text'][0]['#'] ?? null;
            if (count($answer['#']['text'] ?? []) !== 1 || !is_string($text) || trim($text) === ''
                    || !is_numeric($fraction) || !is_finite((float)$fraction)
                    || (float)$fraction < -100 || (float)$fraction > 100) {
                throw new moodle_exception('invalidoptions', 'qtype_bsbonuschoice');
            }
        }
        $question = $format->import_multichoice($data);
        $question->qtype = $this->name();
        return $question;
    }

    public function export_to_xml($question, qformat_xml $format, $extra = null) {
        $options = $question->options;
        $output = '    <single>' . $format->get_single($options->single) . "</single>\n";
        $output .= '    <shuffleanswers>' . $format->get_single($options->shuffleanswers) . "</shuffleanswers>\n";
        $output .= '    <answernumbering>' . $format->xml_escape($options->answernumbering) . "</answernumbering>\n";
        $output .= '    <showstandardinstruction>' . (int)$options->showstandardinstruction . "</showstandardinstruction>\n";
        $output .= $format->write_combined_feedback($options, $question->id, $question->contextid);
        return $output . $format->write_answers($options->answers);
    }
}
