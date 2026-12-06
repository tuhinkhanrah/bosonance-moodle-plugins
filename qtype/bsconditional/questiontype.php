<?php
defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/question/type/multichoice/questiontype.php');

class qtype_bsconditional extends qtype_multichoice {
    public static function valid_accepted_sets($raw, array $positivepositions, int $count): bool {
        if ($raw === null || $raw === '') {
            return true;
        }
        if (!is_string($raw)) {
            return false;
        }
        $sets = json_decode($raw);
        if (!is_array($sets) || !$sets || !array_is_list($sets)) {
            return false;
        }
        $seen = [];
        $union = [];
        foreach ($sets as $set) {
            if (!is_array($set) || !$set || !array_is_list($set)) {
                return false;
            }
            $previous = 0;
            foreach ($set as $position) {
                if (!is_int($position) || $position <= $previous || $position > $count) {
                    return false;
                }
                $previous = $position;
                $union[$position] = true;
            }
            $encoded = json_encode($set);
            if (isset($seen[$encoded])) {
                return false;
            }
            $seen[$encoded] = true;
        }
        $positions = array_keys($union);
        sort($positions);
        sort($positivepositions);
        return $positions === $positivepositions;
    }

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
        $exactonly = $question->exactonly ?? 0;
        if (!in_array($exactonly, [0, 1, '0', '1'], true)) {
            return false;
        }
        if (!isset($question->defaultmark) || !is_numeric($question->defaultmark)
                || !is_finite((float)$question->defaultmark) || (float)$question->defaultmark <= 0
                || !isset($question->single) || !is_numeric($question->single)
                || (float)$question->single !== 0.0) {
            return false;
        }
        if (!isset($question->partialfraction, $question->wrongfraction)
                || !self::valid_fraction($question->partialfraction)
                || !self::valid_fraction($question->wrongfraction)
                || (float)$question->partialfraction < 0 || (float)$question->wrongfraction > 0
                || ($exactonly && (float)$question->partialfraction !== 0.0)
                || abs((float)$question->partialfraction - round((float)$question->partialfraction, 7)) > 1e-10
                || abs((float)$question->wrongfraction - round((float)$question->wrongfraction, 7)) > 1e-10) {
            return false;
        }
        $count = 0;
        $correctcount = 0;
        $positive = 0.0;
        $positivepositions = [];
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
            $correctcount += (float)$fraction > 0 ? 1 : 0;
            if ((float)$fraction > 0) {
                $positivepositions[] = $count;
            }
        }
        $sets = $question->acceptedsets ?? '';
        return $count >= 2 && $correctcount > 0 && abs($positive - 1.0) <= 0.000001
                && ($correctcount - 1) * (float)$question->partialfraction <= 1
                && ($sets === '' || $sets === null || (bool)$exactonly)
                && self::valid_accepted_sets($sets, $positivepositions, $count);
    }

    public function get_question_options($question) {
        global $DB;
        if (!$DB->record_exists('qtype_multichoice_options', ['questionid' => $question->id])) {
            throw new moodle_exception('invalidoptions', 'qtype_bsconditional');
        }
        parent::get_question_options($question);
        $grading = $DB->get_record('qtype_bsconditional_options', ['questionid' => $question->id]);
        if (!$grading) {
            throw new moodle_exception('invalidoptions', 'qtype_bsconditional');
        }
        $question->options->partialfraction = $grading->partialfraction;
        $question->options->wrongfraction = $grading->wrongfraction;
        $question->options->exactonly = $grading->exactonly;
        $question->options->acceptedsets = $grading->acceptedsets ?? '';
        $options = (object)[
            'defaultmark' => $question->defaultmark,
            'single' => $question->options->single,
            'partialfraction' => $grading->partialfraction,
            'wrongfraction' => $grading->wrongfraction,
            'exactonly' => $grading->exactonly,
            'acceptedsets' => $grading->acceptedsets ?? '',
            'answer' => [],
            'fraction' => [],
        ];
        foreach ($question->options->answers ?: [] as $answer) {
            $options->answer[] = $answer->answer;
            $options->fraction[] = $answer->fraction;
        }
        if (!self::valid_exam_options($options)) {
            throw new moodle_exception('invalidoptions', 'qtype_bsconditional');
        }
        return true;
    }

    protected function make_question_instance($questiondata) {
        question_bank::load_question_definition_classes($this->name());
        return new qtype_bsconditional_question();
    }

    protected function initialise_question_instance(question_definition $question, $questiondata) {
        parent::initialise_question_instance($question, $questiondata);
        $question->partialfraction = $questiondata->options->partialfraction;
        $question->wrongfraction = $questiondata->options->wrongfraction;
        $question->exactonly = $questiondata->options->exactonly;
        $question->acceptedsets = empty($questiondata->options->acceptedsets)
                ? [] : json_decode($questiondata->options->acceptedsets, true);
    }

    public function can_analyse_responses() {
        return false;
    }

    public function save_question_options($question) {
        global $DB;
        if (!self::valid_exam_options($question)) {
            throw new moodle_exception('invalidoptions', 'qtype_bsconditional');
        }
        $transaction = $DB->start_delegated_transaction();
        $result = parent::save_question_options($question);
        if ($result && (!empty($result->error) || !empty($result->noticeyesno))) {
            throw new moodle_exception('invalidoptions', 'qtype_bsconditional');
        }
        $grading = $DB->get_record('qtype_bsconditional_options', ['questionid' => $question->id]);
        if (!$grading) {
            $grading = (object)['questionid' => $question->id];
            $grading->partialfraction = $question->partialfraction;
            $grading->wrongfraction = $question->wrongfraction;
            $grading->exactonly = $question->exactonly ?? 0;
            $grading->acceptedsets = $question->acceptedsets ?? '';
            $DB->insert_record('qtype_bsconditional_options', $grading);
        } else {
            $grading->partialfraction = $question->partialfraction;
            $grading->wrongfraction = $question->wrongfraction;
            $grading->exactonly = $question->exactonly ?? 0;
            $grading->acceptedsets = $question->acceptedsets ?? '';
            $DB->update_record('qtype_bsconditional_options', $grading);
        }
        $transaction->allow_commit();
        return $result;
    }

    public function delete_question($questionid, $contextid) {
        global $DB;
        $DB->delete_records('qtype_bsconditional_options', ['questionid' => $questionid]);
        parent::delete_question($questionid, $contextid);
    }

    public function import_from_xml($data, $question, qformat_xml $format, $extra = null) {
        if (($data['@']['type'] ?? '') !== $this->name()) {
            return false;
        }
        if (count($data['#']['defaultgrade'] ?? []) !== 1 || count($data['#']['single'] ?? []) !== 1
                || empty($data['#']['answer'])) {
            throw new moodle_exception('invalidoptions', 'qtype_bsconditional');
        }
        foreach ($data['#']['answer'] as $answer) {
            $fraction = $answer['@']['fraction'] ?? null;
            if (count($answer['#']['text'] ?? []) !== 1 || !is_numeric($fraction) || (((float)$fraction / 100) === 0.0
                    && preg_match('/[1-9]/', preg_replace('/[eE].*$/', '', (string)$fraction)))) {
                throw new moodle_exception('invalidoptions', 'qtype_bsconditional');
            }
        }
        $question = $format->import_multichoice($data);
        $question->qtype = $this->name();
        if (count($data['#']['partialfraction'] ?? []) !== 1 || count($data['#']['wrongfraction'] ?? []) !== 1) {
            throw new moodle_exception('invalidoptions', 'qtype_bsconditional');
        }
        $question->partialfraction = $data['#']['partialfraction'][0]['#'];
        $question->wrongfraction = $data['#']['wrongfraction'][0]['#'];
        if (count($data['#']['exactonly'] ?? []) > 1) {
            throw new moodle_exception('invalidoptions', 'qtype_bsconditional');
        }
        $question->exactonly = $data['#']['exactonly'][0]['#'] ?? '0';
        if (count($data['#']['acceptedsets'] ?? []) > 1) {
            throw new moodle_exception('invalidoptions', 'qtype_bsconditional');
        }
        $question->acceptedsets = $data['#']['acceptedsets'][0]['#'] ?? '';
        if (!self::valid_exam_options($question)) {
            throw new moodle_exception('invalidoptions', 'qtype_bsconditional');
        }
        return $question;
    }

    public function export_to_xml($question, qformat_xml $format, $extra = null) {
        $options = $question->options;
        $output = '    <partialfraction>' . $format->xml_escape($options->partialfraction) . "</partialfraction>\n";
        $output .= '    <wrongfraction>' . $format->xml_escape($options->wrongfraction) . "</wrongfraction>\n";
        $output .= '    <exactonly>' . (int)$options->exactonly . "</exactonly>\n";
        if (!empty($options->acceptedsets)) {
            $output .= '    <acceptedsets>' . $format->xml_escape($options->acceptedsets) . "</acceptedsets>\n";
        }
        $output .= "    <single>false</single>\n";
        $output .= '    <shuffleanswers>' . $format->get_single($options->shuffleanswers) . "</shuffleanswers>\n";
        $output .= '    <answernumbering>' . $format->xml_escape($options->answernumbering) . "</answernumbering>\n";
        $output .= '    <showstandardinstruction>' . (int)$options->showstandardinstruction . "</showstandardinstruction>\n";
        $output .= $format->write_combined_feedback($options, $question->id, $question->contextid);
        return $output . $format->write_answers($options->answers);
    }
}
