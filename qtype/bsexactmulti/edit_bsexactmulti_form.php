<?php
defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/question/type/multichoice/edit_multichoice_form.php');
require_once($CFG->dirroot . '/question/type/bsexactmulti/questiontype.php');

class qtype_bsexactmulti_edit_form extends qtype_multichoice_edit_form {
    protected function definition_inner($mform) {
        parent::definition_inner($mform);
        $mform->setDefault('defaultmark', 4);
        $mform->setDefault('single', 0);
    }

    public function qtype() {
        return 'bsexactmulti';
    }

    public function validation($data, $files) {
        $errors = parent::validation($data, $files);
        if (!qtype_bsexactmulti::valid_exam_options((object)$data)) {
            $errors['fraction[0]'] = get_string('invalidoptions', 'qtype_bsexactmulti');
        }
        return $errors;
    }
}
