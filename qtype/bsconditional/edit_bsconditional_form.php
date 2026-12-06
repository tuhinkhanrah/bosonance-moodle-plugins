<?php
defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/question/type/multichoice/edit_multichoice_form.php');
require_once($CFG->dirroot . '/question/type/bsconditional/questiontype.php');

class qtype_bsconditional_edit_form extends qtype_multichoice_edit_form {
    protected function definition_inner($mform) {
        parent::definition_inner($mform);
        $mform->setDefault('single', 0);
        $mform->addElement('text', 'partialfraction', get_string('partialfraction', 'qtype_bsconditional'));
        $mform->setType('partialfraction', PARAM_RAW_TRIMMED);
        $mform->addElement('text', 'wrongfraction', get_string('wrongfraction', 'qtype_bsconditional'));
        $mform->setType('wrongfraction', PARAM_RAW_TRIMMED);
        $mform->addElement('advcheckbox', 'exactonly', get_string('exactonly', 'qtype_bsconditional'));
        $mform->setDefault('exactonly', 0);
        $mform->addElement('text', 'acceptedsets', get_string('acceptedsets', 'qtype_bsconditional'));
        $mform->setType('acceptedsets', PARAM_RAW_TRIMMED);
        $mform->addHelpButton('acceptedsets', 'acceptedsets', 'qtype_bsconditional');
    }

    protected function data_preprocessing($question) {
        $question = parent::data_preprocessing($question);
        if (!empty($question->options)) {
            $question->partialfraction = $question->options->partialfraction;
            $question->wrongfraction = $question->options->wrongfraction;
            $question->exactonly = $question->options->exactonly;
            $question->acceptedsets = $question->options->acceptedsets;
        }
        return $question;
    }

    public function qtype() {
        return 'bsconditional';
    }

    public function validation($data, $files) {
        $errors = parent::validation($data, $files);
        if (!qtype_bsconditional::valid_exam_options((object)$data)) {
            $errors['fraction[0]'] = get_string('invalidoptions', 'qtype_bsconditional');
        }
        return $errors;
    }
}
