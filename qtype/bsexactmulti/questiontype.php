<?php
defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/question/type/multichoice/questiontype.php');

class qtype_bsexactmulti extends qtype_multichoice {
    public static function valid_fraction($fraction): bool {
        if (!is_numeric($fraction) || !is_finite((float)$fraction)
                || (float)$fraction < -1.0 || (float)$fraction > 1.0) {
            return false;
        }
        if ((float)$fraction === 0.0) {
            return !preg_match('/[1-9]/', preg_replace('/[eE].*$/', '', (string)$fraction));
        }
        return (float)$fraction < 0 || round((float)$fraction, 7) !== 0.0;
    }

    public static function valid_exam_options(stdClass $question): bool {
        if (!isset($question->defaultmark) || !is_numeric($question->defaultmark)
                || (float)$question->defaultmark !== 4.0
                || !isset($question->single) || !is_numeric($question->single)
                || (float)$question->single !== 0.0) {
            return false;
        }
        $count = 0;
        $positive = 0.0;
        foreach ($question->answer ?? [] as $key => $answer) {
            $text = is_array($answer) ? ($answer['text'] ?? '') : $answer;
            $fraction = $question->fraction[$key] ?? null;
            if (trim((string)$text) === '' && self::valid_fraction($fraction) && (float)$fraction === 0.0) {
                continue;
            }
            if (trim((string)$text) === '' || !self::valid_fraction($fraction)) {
                return false;
            }
            $count++;
            $positive += max(0, (float)$fraction);
        }
        return $count >= 2 && abs($positive - 1.0) <= 0.000001;
    }

    public function get_question_options($question) {
        global $DB;
        if (!$DB->record_exists('qtype_multichoice_options', ['questionid' => $question->id])) {
            throw new moodle_exception('invalidoptions', 'qtype_bsexactmulti');
        }
        parent::get_question_options($question);
        $options = (object)[
            'defaultmark' => $question->defaultmark,
            'single' => $question->options->single,
            'answer' => [],
            'fraction' => [],
        ];
        foreach ($question->options->answers ?: [] as $answer) {
            $options->answer[] = $answer->answer;
            $options->fraction[] = $answer->fraction;
        }
        if (!self::valid_exam_options($options)) {
            throw new moodle_exception('invalidoptions', 'qtype_bsexactmulti');
        }
        return true;
    }

    protected function make_question_instance($questiondata) {
        question_bank::load_question_definition_classes($this->name());
        return new qtype_bsexactmulti_question();
    }

    public function can_analyse_responses() {
        return false;
    }

    public function save_question_options($question) {
        if (!self::valid_exam_options($question)) {
            throw new moodle_exception('invalidoptions', 'qtype_bsexactmulti');
        }
        return parent::save_question_options($question);
    }

    public function import_from_xml($data, $question, qformat_xml $format, $extra = null) {
        if (($data['@']['type'] ?? '') !== $this->name()) {
            return false;
        }
        if (count($data['#']['defaultgrade'] ?? []) !== 1 || count($data['#']['single'] ?? []) !== 1
                || empty($data['#']['answer'])) {
            throw new moodle_exception('invalidoptions', 'qtype_bsexactmulti');
        }
        foreach ($data['#']['answer'] as $answer) {
            $fraction = $answer['@']['fraction'] ?? null;
            if (count($answer['#']['text'] ?? []) !== 1 || !empty($answer['#']['fraction'])
                    || !is_numeric($fraction) || (((float)$fraction / 100) === 0.0
                    && preg_match('/[1-9]/', preg_replace('/[eE].*$/', '', (string)$fraction)))) {
                throw new moodle_exception('invalidoptions', 'qtype_bsexactmulti');
            }
        }
        $question = $format->import_multichoice($data);
        $question->qtype = $this->name();
        if (!self::valid_exam_options($question)) {
            throw new moodle_exception('invalidoptions', 'qtype_bsexactmulti');
        }
        return $question;
    }

    public function export_to_xml($question, qformat_xml $format, $extra = null) {
        $options = $question->options;
        $output = "    <single>false</single>\n";
        $output .= '    <shuffleanswers>' . $format->get_single($options->shuffleanswers) . "</shuffleanswers>\n";
        $output .= '    <answernumbering>' . $format->xml_escape($options->answernumbering) . "</answernumbering>\n";
        $output .= '    <showstandardinstruction>' . (int)$options->showstandardinstruction . "</showstandardinstruction>\n";
        $output .= $format->write_combined_feedback($options, $question->id, $question->contextid);
        return $output . $format->write_answers($options->answers);
    }
}
