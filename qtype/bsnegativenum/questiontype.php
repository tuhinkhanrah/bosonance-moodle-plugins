<?php
defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/question/type/numerical/questiontype.php');

class qtype_bsnegativenum extends qtype_numerical {
    public static function is_safe_number($number): bool {
        if (!is_numeric($number) || !is_finite((float)$number)) {
            return false;
        }
        if ((float)$number === 0.0) {
            $significand = preg_replace('/[eE].*$/', '', (string)$number);
            return !preg_match('/[1-9]/', $significand);
        }
        return true;
    }

    public function get_question_options($question) {
        global $DB;
        $result = parent::get_question_options($question);
        $records = $DB->get_records('question_numerical', ['question' => $question->id], '', 'id, answer');
        $answerids = array_keys($question->options->answers ?: []);
        $recordanswers = array_map(static fn($record) => (int)$record->answer, array_values($records));
        sort($answerids);
        sort($recordanswers);
        if ($answerids != $recordanswers) {
            throw new moodle_exception('invalidoptions', 'qtype_bsnegativenum');
        }
        $options = (object)[
            'defaultmark' => $question->defaultmark,
            'showunits' => $question->options->showunits,
            'unitgradingtype' => $question->options->unitgradingtype,
            'unit' => array_map(static fn($unit) => $unit->unit, $question->options->units),
            'answer' => [],
            'fraction' => [],
            'tolerance' => [],
        ];
        foreach ($question->options->answers ?: [] as $answer) {
            $options->answer[] = $answer->answer;
            $options->fraction[] = $answer->fraction;
            $options->tolerance[] = $answer->tolerance;
        }
        if (!self::valid_exam_options($options)) {
            throw new moodle_exception('invalidoptions', 'qtype_bsnegativenum');
        }
        return $result;
    }

    /**
     * Reject configurations for which the fixed exam marking scheme is ambiguous.
     * Called both for XML and before writing numerical options.
     */
    public static function valid_exam_options(stdClass $question): bool {
        if (!isset($question->defaultmark) || !is_numeric($question->defaultmark)
                || !is_finite((float)$question->defaultmark) || (float)$question->defaultmark <= 0
                || (isset($question->unitrole) && (!is_numeric($question->unitrole)
                    || (float)$question->unitrole !== (float)self::UNITNONE))
                || (isset($question->showunits) && (!is_numeric($question->showunits)
                    || (float)$question->showunits !== (float)self::UNITNONE))
                || (isset($question->unitgradingtype) && (!is_numeric($question->unitgradingtype)
                    || (float)$question->unitgradingtype !== 0.0))) {
            return false;
        }
        foreach ($question->unit ?? [] as $unit) {
            if (trim((string)$unit) !== '') {
                return false;
            }
        }
        $count = 0;
        $wildcard = false;
        foreach ($question->answer ?? [] as $key => $answer) {
            $answer = trim((string)$answer);
            if ($answer === '' && (float)($question->fraction[$key] ?? 0) === 0.0
                    && html_is_blank($question->feedback[$key]['text'] ?? '')) {
                continue;
            }
            $tolerance = $question->tolerance[$key] ?? 0;
            if ($tolerance === '') {
                $tolerance = 0;
            }
            if (!isset($question->fraction[$key]) || !is_numeric($question->fraction[$key])
                    || !is_finite((float)$question->fraction[$key])
                    || !self::is_safe_number($tolerance) || (float)$tolerance < 0) {
                return false;
            }
            $fraction = (float)$question->fraction[$key];
            if ($answer === '*') {
                if ($wildcard || $count === 0 || $fraction >= 0 || $fraction < -1 || (float)$tolerance !== 0.0
                        || abs($fraction - round($fraction, 7)) > 1e-10) {
                    return false;
                }
                $wildcard = true;
            } else {
                if ($wildcard || !self::is_safe_number($answer) || $fraction !== 1.0) {
                    return false;
                }
                $count++;
            }
        }
        return $count > 0 && $wildcard;
    }

    public function save_question_options($question) {
        if (!self::valid_exam_options($question)) {
            throw new moodle_exception('invalidoptions', 'qtype_bsnegativenum');
        }
        return parent::save_question_options($question);
    }

    public function get_possible_responses($questiondata) {
        return parent::get_possible_responses($questiondata);
    }

    public function get_random_guess_score($questiondata) {
        foreach ($questiondata->options->answers as $answer) {
            if ($answer->answer === '*') {
                return (float)$answer->fraction;
            }
        }
        throw new moodle_exception('invalidoptions', 'qtype_bsnegativenum');
    }

    public function import_from_xml($data, $question, qformat_xml $format, $extra = null) {
        if (($data['@']['type'] ?? '') !== $this->name()) {
            return false;
        }
        if (count($data['#']['defaultgrade'] ?? []) !== 1 || empty($data['#']['answer'])) {
            throw new moodle_exception('invalidoptions', 'qtype_bsnegativenum');
        }
        foreach ($data['#']['answer'] as $answer) {
            if (!isset($answer['@']['fraction']) || count($answer['#']['text'] ?? []) !== 1
                    || count($answer['#']['tolerance'] ?? []) !== 1 || !empty($answer['#']['fraction'])) {
                throw new moodle_exception('invalidoptions', 'qtype_bsnegativenum');
            }
        }
        $question = $format->import_numerical($data);
        $question->qtype = $this->name();
        if (!self::valid_exam_options($question)) {
            throw new moodle_exception('invalidoptions', 'qtype_bsnegativenum');
        }
        return $question;
    }

    public function export_to_xml($question, qformat_xml $format, $extra = null) {
        $output = '';
        foreach ($question->options->answers as $answer) {
            $tolerance = $format->xml_escape($answer->tolerance);
            $output .= $format->write_answer($answer, "      <tolerance>{$tolerance}</tolerance>\n");
        }
        $output .= "    <unitgradingtype>0</unitgradingtype>\n";
        $output .= '    <unitpenalty>' . $format->xml_escape($question->options->unitpenalty) . "</unitpenalty>\n";
        $output .= "    <showunits>3</showunits>\n";
        $output .= '    <unitsleft>' . $format->xml_escape($question->options->unitsleft) . "</unitsleft>\n";
        return $output;
    }
}
