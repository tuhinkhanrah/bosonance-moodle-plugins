<?php
defined('MOODLE_INTERNAL') || die();
function qtype_bsexactmatch_pluginfile($course, $cm, $context, $filearea, $args, $forcedownload, array $options = []) {
    global $CFG;
    require_once($CFG->libdir . '/questionlib.php');
    question_pluginfile($course, $context, 'qtype_bsexactmatch', $filearea, $args, $forcedownload, $options);
}
