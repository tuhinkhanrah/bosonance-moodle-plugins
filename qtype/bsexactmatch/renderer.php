<?php
defined('MOODLE_INTERNAL') || die();
require_once($CFG->dirroot . '/question/type/match/renderer.php');

class qtype_bsexactmatch_renderer extends qtype_match_renderer {
    public function format_stem_text($qa, $stemid) {
        $question = $qa->get_question();
        return $question->format_text($question->stems[$stemid], $question->stemformat[$stemid],
            $qa, 'qtype_bsexactmatch', 'subquestion', $stemid);
    }
}
