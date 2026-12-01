<?php
defined('MOODLE_INTERNAL') || die();
require_once($CFG->dirroot . '/question/type/match/backup/moodle2/restore_qtype_match_plugin.class.php');

class restore_qtype_bsexactmatch_plugin extends restore_qtype_match_plugin {
    public static function convert_backup_to_questiondata(array $backupdata): stdClass {
        $questiondata = restore_qtype_plugin::convert_backup_to_questiondata($backupdata);
        $plugin = $backupdata['plugin_qtype_bsexactmatch_question'];
        $questiondata->options = (object)$plugin['matchoptions'][0];
        $questiondata->options->subquestions = array_map(
            static fn($match) => (object)$match, $plugin['matches']['match'] ?? []
        );
        return $questiondata;
    }
}
