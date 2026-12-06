<?php
defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/question/type/multichoice/backup/moodle2/restore_qtype_multichoice_plugin.class.php');

class restore_qtype_bsbonuschoice_plugin extends restore_qtype_multichoice_plugin {
    public static function convert_backup_to_questiondata(array $backupdata): stdClass {
        $plugin = 'plugin_qtype_bsbonuschoice_question';
        $backupdata[$plugin]['bsbonuschoice'] = $backupdata[$plugin]['multichoice'] ?? [];
        return parent::convert_backup_to_questiondata($backupdata);
    }
}
