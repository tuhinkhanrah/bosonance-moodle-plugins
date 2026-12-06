<?php
defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/question/type/numerical/questiontype.php');

class qtype_bsbonusnum extends qtype_numerical {
    public function can_analyse_responses() {
        return false;
    }

    public function import_from_xml($data, $question, qformat_xml $format, $extra = null) {
        if (($data['@']['type'] ?? '') !== $this->name()) {
            return false;
        }
        $grade = $data['#']['defaultgrade'][0]['#'] ?? null;
        if (count($data['#']['defaultgrade'] ?? []) !== 1 || !is_numeric($grade)
                || !is_finite((float)$grade) || (float)$grade <= 0 || empty($data['#']['answer'])) {
            throw new moodle_exception('invalidoptions', 'qtype_bsbonusnum');
        }
        foreach ($data['#']['answer'] as $answer) {
            $fraction = $answer['@']['fraction'] ?? null;
            $text = $answer['#']['text'][0]['#'] ?? null;
            if (count($answer['#']['text'] ?? []) !== 1 || !is_string($text) || trim($text) === ''
                    || !is_numeric($fraction) || !is_finite((float)$fraction)
                    || (float)$fraction < -100 || (float)$fraction > 100) {
                throw new moodle_exception('invalidoptions', 'qtype_bsbonusnum');
            }
        }
        $question = $format->import_numerical($data);
        $question->qtype = $this->name();
        return $question;
    }

    public function export_to_xml($question, qformat_xml $format, $extra = null) {
        $output = '';
        foreach ($question->options->answers as $answer) {
            $tolerance = $format->xml_escape($answer->tolerance);
            $output .= $format->write_answer($answer, "      <tolerance>{$tolerance}</tolerance>\n");
        }
        if ($question->options->units) {
            $output .= "    <units>\n";
            foreach ($question->options->units as $unit) {
                $output .= "      <unit>\n";
                $output .= '        <multiplier>' . $format->xml_escape($unit->multiplier) . "</multiplier>\n";
                $output .= '        <unit_name>' . $format->xml_escape($unit->unit) . "</unit_name>\n";
                $output .= "      </unit>\n";
            }
            $output .= "    </units>\n";
        }
        foreach (['unitgradingtype', 'unitpenalty', 'showunits', 'unitsleft'] as $name) {
            if (isset($question->options->$name)) {
                $output .= "    <$name>" . $format->xml_escape($question->options->$name) . "</$name>\n";
            }
        }
        return $output;
    }
}
