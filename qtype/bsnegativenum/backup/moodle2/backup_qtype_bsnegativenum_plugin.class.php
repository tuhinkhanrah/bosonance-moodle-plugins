<?php
defined('MOODLE_INTERNAL') || die();

class backup_qtype_bsnegativenum_plugin extends backup_qtype_plugin {
    protected function define_question_plugin_structure() {
        $plugin = $this->get_plugin_element(null, '../../qtype', 'bsnegativenum');
        $wrapper = new backup_nested_element($this->get_recommended_name());
        $plugin->add_child($wrapper);
        $this->add_question_question_answers($wrapper);
        $this->add_question_numerical_units($wrapper);
        $this->add_question_numerical_options($wrapper);
        $records = new backup_nested_element('numerical_records');
        $record = new backup_nested_element('numerical_record', ['id'], ['answer', 'tolerance']);
        $wrapper->add_child($records);
        $records->add_child($record);
        $record->set_source_table('question_numerical', ['question' => backup::VAR_PARENTID]);
        return $plugin;
    }
}
