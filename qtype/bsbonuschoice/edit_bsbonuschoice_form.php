<?php
defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/question/type/multichoice/edit_multichoice_form.php');

class qtype_bsbonuschoice_edit_form extends qtype_multichoice_edit_form {
    public function qtype() {
        return 'bsbonuschoice';
    }
}
