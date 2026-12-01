<?php
defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/question/type/numerical/backup/moodle2/restore_qtype_numerical_plugin.class.php');

class restore_qtype_bsnegativenum_plugin extends restore_qtype_numerical_plugin {
    public static function convert_backup_to_questiondata(array $backupdata): stdClass {
        $backupdata['plugin_qtype_numerical_question'] =
                $backupdata['plugin_qtype_bsnegativenum_question'] ?? [];
        return parent::convert_backup_to_questiondata($backupdata);
    }
}
