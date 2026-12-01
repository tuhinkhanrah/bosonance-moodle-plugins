<?php
// Based on Moodle's qtype_match (GPL v3 or later).
defined('MOODLE_INTERNAL') || die();
require_once($CFG->dirroot . '/question/type/match/questiontype.php');

class qtype_bsexactmatch extends qtype_match {
    public static function valid_exam_options(stdClass $question): bool {
        if (!isset($question->defaultmark) || !is_numeric($question->defaultmark)
                || (float)$question->defaultmark !== 4.0
                || !is_array($question->subquestions ?? null) || !is_array($question->subanswers ?? null)) {
            return false;
        }
        $stems = 0;
        $choices = [];
        $pairs = [];
        $count = 0;
        foreach ($question->subquestions as $key => $subquestion) {
            $stem = is_array($subquestion) ? ($subquestion['text'] ?? '') : $subquestion;
            $answer = $question->subanswers[$key] ?? null;
            if (!is_string($stem) || !is_string($answer)) {
                return false;
            }
            $stem = trim(preg_replace("/\r\n|\r/", "\n", core_text::trim_ctrl_chars($stem)));
            $answer = trim(preg_replace("/\r\n|\r/", "\n", core_text::trim_ctrl_chars($answer)));
            if ($stem === '' && $answer === '') {
                continue;
            }
            if ($answer === '' || core_text::strlen($answer) > 255) {
                return false;
            }
            $pair = json_encode([$stem, $answer], JSON_INVALID_UTF8_SUBSTITUTE);
            if (isset($pairs[$pair])) {
                return false;
            }
            $pairs[$pair] = true;
            $choices[$answer] = true;
            $stems += $stem !== '' ? 1 : 0;
            $count++;
        }
        return $stems >= 2 && $count >= 3 && count($choices) >= 2;
    }

    public function get_question_options($question) {
        global $DB;
        if (!$DB->record_exists('qtype_match_options', ['questionid' => $question->id])) {
            throw new moodle_exception('invalidoptions', 'qtype_bsexactmatch');
        }
        parent::get_question_options($question);
        $options = (object)['defaultmark' => $question->defaultmark, 'subquestions' => [], 'subanswers' => []];
        foreach ($question->options->subquestions as $subquestion) {
            $options->subquestions[] = $subquestion->questiontext;
            $options->subanswers[] = $subquestion->answertext;
        }
        if (!self::valid_exam_options($options)) {
            throw new moodle_exception('invalidoptions', 'qtype_bsexactmatch');
        }
        return true;
    }

    public function can_analyse_responses() {
        return false;
    }

    public function get_random_guess_score($questiondata) {
        return null;
    }

    public function save_question_options($question) {
        global $DB;
        if (!self::valid_exam_options($question)) {
            throw new moodle_exception('invalidoptions', 'qtype_bsexactmatch');
        }
        $context = $question->context;
        $old = $DB->get_records('qtype_match_subquestions', ['questionid' => $question->id], 'id ASC');
        foreach ($question->subquestions as $key => $text) {
            if (trim($text['text']) === '' && trim($question->subanswers[$key]) === '') {
                continue;
            }
            $sub = array_shift($old);
            if (!$sub) {
                $sub = (object)['questionid' => $question->id, 'questiontext' => '', 'answertext' => ''];
                $sub->id = $DB->insert_record('qtype_match_subquestions', $sub);
            }
            $sub->questiontext = $this->import_or_save_files($text, $context,
                'qtype_bsexactmatch', 'subquestion', $sub->id);
            $sub->questiontextformat = $text['format'];
            $sub->answertext = trim($question->subanswers[$key]);
            $DB->update_record('qtype_match_subquestions', $sub);
        }
        $fs = get_file_storage();
        foreach ($old as $sub) {
            $fs->delete_area_files($context->id, 'qtype_bsexactmatch', 'subquestion', $sub->id);
            $DB->delete_records('qtype_match_subquestions', ['id' => $sub->id]);
        }
        $options = $DB->get_record('qtype_match_options', ['questionid' => $question->id]);
        if (!$options) {
            $options = (object)['questionid' => $question->id, 'correctfeedback' => '',
                'partiallycorrectfeedback' => '', 'incorrectfeedback' => ''];
            $options->id = $DB->insert_record('qtype_match_options', $options);
        }
        $options->shuffleanswers = $question->shuffleanswers;
        $options = $this->save_combined_feedback_helper($options, $question, $context, true);
        $DB->update_record('qtype_match_options', $options);
        $this->save_hints($question, true);
        return true;
    }

    public function move_files($questionid, $oldcontextid, $newcontextid) {
        global $DB;
        parent::move_files($questionid, $oldcontextid, $newcontextid);
        $ids = $DB->get_records_menu('qtype_match_subquestions', ['questionid' => $questionid], 'id', 'id,1');
        foreach ($ids as $id => $unused) {
            get_file_storage()->move_area_files_to_new_context($oldcontextid, $newcontextid,
                'qtype_bsexactmatch', 'subquestion', $id);
        }

    }

    public function delete_question($questionid, $contextid) {
        global $DB;
        $ids = $DB->get_records_menu('qtype_match_subquestions', ['questionid' => $questionid], 'id', 'id,1');
        parent::delete_question($questionid, $contextid);
        foreach ($ids as $id => $unused) {
            get_file_storage()->delete_area_files($contextid, 'qtype_bsexactmatch', 'subquestion', $id);
        }
    }

    protected function delete_files($questionid, $contextid) {
        global $DB;
        parent::delete_files($questionid, $contextid);
        $ids = $DB->get_records_menu('qtype_match_subquestions', ['questionid' => $questionid], 'id', 'id,1');
        foreach ($ids as $id => $unused) {
            get_file_storage()->delete_area_files($contextid, 'qtype_bsexactmatch', 'subquestion', $id);
        }
    }

    public function import_from_xml($data, $question, qformat_xml $format, $extra = null) {
        if (($data['@']['type'] ?? '') !== $this->name()) {
            return false;
        }
        if (count($data['#']['defaultgrade'] ?? []) !== 1 || empty($data['#']['subquestion'])) {
            throw new moodle_exception('invalidoptions', 'qtype_bsexactmatch');
        }
        foreach ($data['#']['subquestion'] as $subquestion) {
            if (count($subquestion['#']['text'] ?? []) !== 1
                    || count($subquestion['#']['answer'] ?? []) !== 1
                    || count($subquestion['#']['answer'][0]['#']['text'] ?? []) !== 1) {
                throw new moodle_exception('invalidoptions', 'qtype_bsexactmatch');
            }
        }
        $question = $format->import_match($data);
        $question->qtype = $this->name();
        if (!self::valid_exam_options($question)) {
            throw new moodle_exception('invalidoptions', 'qtype_bsexactmatch');
        }
        return $question;
    }

    public function export_to_xml($question, qformat_xml $format, $extra = null) {
        $output = '    <shuffleanswers>' . $format->get_single($question->options->shuffleanswers) . "</shuffleanswers>\n";
        $output .= $format->write_combined_feedback($question->options, $question->id, $question->contextid);
        foreach ($question->options->subquestions as $sub) {
            $files = get_file_storage()->get_area_files($question->contextid, 'qtype_bsexactmatch', 'subquestion', $sub->id);
            $output .= '    <subquestion ' . $format->format($sub->questiontextformat) . ">\n";
            $output .= $format->writetext($sub->questiontext, 3) . $format->write_files($files);
            $output .= "      <answer>\n" . $format->writetext($sub->answertext, 4) . "      </answer>\n";
            $output .= "    </subquestion>\n";
        }
        return $output;
    }
}
