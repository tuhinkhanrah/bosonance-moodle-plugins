<?php
defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/question/type/numerical/edit_numerical_form.php');
require_once($CFG->dirroot . '/question/type/bsnegativenum/questiontype.php');

class qtype_bsnegativenum_edit_form extends qtype_numerical_edit_form {
    protected function definition_inner($mform) {
        $this->add_per_answer_fields($mform, get_string('answerno', 'qtype_numerical', '{no}'),
                question_bank::fraction_options_full());
        $this->add_unit_options($mform);
        $this->add_unit_fields($mform);
        $this->add_interactive_settings();
    }

    public function qtype() {
        return 'bsnegativenum';
    }

    public function validation($data, $files) {
        $errors = parent::validation($data, $files);
        if (!qtype_bsnegativenum::valid_exam_options((object)$data)) {
            $errors['answeroptions[0]'] = get_string('invalidoptions', 'qtype_bsnegativenum');
        }
        return $errors;
    }
}
