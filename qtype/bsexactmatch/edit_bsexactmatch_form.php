<?php
defined('MOODLE_INTERNAL') || die();
require_once($CFG->dirroot . '/question/type/match/edit_match_form.php');
require_once($CFG->dirroot . '/question/type/bsexactmatch/questiontype.php');

class qtype_bsexactmatch_edit_form extends qtype_match_edit_form {
    protected function definition_inner($mform) {
        parent::definition_inner($mform);
        $mform->setDefault('defaultmark', 4);
    }

    protected function data_preprocessing($question) {
        $subquestions = $question->options->subquestions ?? null;
        if ($subquestions !== null) {
            $question->options->subquestions = [];
        }
        $question = parent::data_preprocessing($question);
        if ($subquestions === null) {
            return $question;
        }
        $question->options->subquestions = $subquestions;
        $key = 0;
        foreach ($subquestions as $subquestion) {
            $question->subanswers[$key] = $subquestion->answertext;
            $draftid = file_get_submitted_draft_itemid('subquestions[' . $key . ']');
            $question->subquestions[$key] = [
                'text' => file_prepare_draft_area($draftid, $this->context->id, 'qtype_bsexactmatch',
                    'subquestion', (int)$subquestion->id, $this->fileoptions, $subquestion->questiontext),
                'format' => $subquestion->questiontextformat, 'itemid' => $draftid,
            ];
            $key++;
        }
        return $question;
    }

    public function validation($data, $files) {
        $errors = parent::validation($data, $files);
        if (!qtype_bsexactmatch::valid_exam_options((object)$data)) {
            $errors['subquestions[0]'] = get_string('invalidoptions', 'qtype_bsexactmatch');
        }
        return $errors;
    }

    public function qtype() {
        return 'bsexactmatch';
    }
}
