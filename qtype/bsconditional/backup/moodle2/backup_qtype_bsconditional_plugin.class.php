<?php
defined('MOODLE_INTERNAL') || die();

class backup_qtype_bsconditional_plugin extends backup_qtype_plugin {
    protected function define_question_plugin_structure() {
        $plugin = $this->get_plugin_element(null, '../../qtype', 'bsconditional');
        $wrapper = new backup_nested_element($this->get_recommended_name());
        $plugin->add_child($wrapper);
        $this->add_question_question_answers($wrapper);
        $options = new backup_nested_element('multichoice', ['id'], [
            'layout', 'single', 'shuffleanswers', 'correctfeedback', 'correctfeedbackformat',
            'partiallycorrectfeedback', 'partiallycorrectfeedbackformat', 'incorrectfeedback',
            'incorrectfeedbackformat', 'answernumbering', 'shownumcorrect', 'showstandardinstruction',
        ]);
        $wrapper->add_child($options);
        $options->set_source_table('qtype_multichoice_options', ['questionid' => backup::VAR_PARENTID]);
        $grading = new backup_nested_element('grading', ['id'], ['partialfraction', 'wrongfraction', 'exactonly', 'acceptedsets']);
        $wrapper->add_child($grading);
        $grading->set_source_table('qtype_bsconditional_options', ['questionid' => backup::VAR_PARENTID]);
        return $plugin;
    }
}
