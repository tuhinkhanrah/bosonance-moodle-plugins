<?php
defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/question/type/numerical/edit_numerical_form.php');

class qtype_bsbonusnum_edit_form extends qtype_numerical_edit_form {
    public function qtype() {
        return 'bsbonusnum';
    }
}
