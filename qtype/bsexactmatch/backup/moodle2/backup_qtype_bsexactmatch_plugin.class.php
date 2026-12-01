<?php
defined('MOODLE_INTERNAL') || die();
class backup_qtype_bsexactmatch_plugin extends backup_qtype_plugin {
    protected function define_question_plugin_structure() {
        $plugin = $this->get_plugin_element(null, '../../qtype', 'bsexactmatch');
        $wrapper = new backup_nested_element($this->get_recommended_name());
        $plugin->add_child($wrapper);
        $options = new backup_nested_element('matchoptions', ['id'], [
            'shuffleanswers', 'correctfeedback', 'correctfeedbackformat', 'partiallycorrectfeedback',
            'partiallycorrectfeedbackformat', 'incorrectfeedback', 'incorrectfeedbackformat', 'shownumcorrect',
        ]);
        $matches = new backup_nested_element('matches');
        $match = new backup_nested_element('match', ['id'], ['questiontext', 'questiontextformat', 'answertext']);
        $wrapper->add_child($options);
        $wrapper->add_child($matches);
        $matches->add_child($match);
        $options->set_source_table('qtype_match_options', ['questionid' => backup::VAR_PARENTID]);
        $match->set_source_table('qtype_match_subquestions', ['questionid' => backup::VAR_PARENTID], 'id ASC');
        return $plugin;
    }

    public static function get_qtype_fileareas() {
        return ['subquestion' => 'qtype_match_subquestions'];
    }
}
