<?php
defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/question/type/multichoice/backup/moodle2/restore_qtype_multichoice_plugin.class.php');

class restore_qtype_bsconditional_plugin extends restore_qtype_multichoice_plugin {
    protected function define_question_plugin_structure() {
        $paths = parent::define_question_plugin_structure();
        $paths[] = new restore_path_element('grading', $this->get_pathfor('/grading'));
        return $paths;
    }

    public function process_grading($data) {
        global $DB;
        $oldquestionid = $this->get_old_parentid('question');
        if ($this->get_mappingid('question_created', $oldquestionid)) {
            $record = (object)$data;
            unset($record->id);
            $record->questionid = $this->get_new_parentid('question');
            $DB->insert_record('qtype_bsconditional_options', $record);
        }
    }

    public static function convert_backup_to_questiondata(array $backupdata): stdClass {
        $plugin = 'plugin_qtype_bsconditional_question';
        $backupdata[$plugin]['bsconditional'] = $backupdata[$plugin]['multichoice'] ?? [];
        $question = parent::convert_backup_to_questiondata($backupdata);
        $grading = $backupdata[$plugin]['grading'][0] ?? null;
        if ($grading === null) {
            throw new moodle_exception('invalidoptions', 'qtype_bsconditional');
        }
        $question->options->partialfraction = $grading['partialfraction'];
        $question->options->wrongfraction = $grading['wrongfraction'];
        $question->options->exactonly = $grading['exactonly'] ?? 0;
        $question->options->acceptedsets = $grading['acceptedsets'] ?? '';
        return $question;
    }
}
