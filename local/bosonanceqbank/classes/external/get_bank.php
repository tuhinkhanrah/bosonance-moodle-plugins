<?php
namespace local_bosonanceqbank\external;

defined('MOODLE_INTERNAL') || die();

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;

class get_bank extends external_api {
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'contextid' => new external_value(PARAM_INT, 'Exact shared question-bank module context ID'),
        ]);
    }

    public static function execute(int $contextid): array {
        global $CFG;

        self::validate_parameters(self::execute_parameters(), compact('contextid'));
        $context = access::bank($contextid);
        $cm = get_coursemodule_from_id(null, $context->instanceid, 0, false, MUST_EXIST);
        if ($cm->modname !== 'qbank') {
            throw new \moodle_exception('invalidbank', 'local_bosonanceqbank');
        }
        return [
            'schema_version' => 1,
            'document_type' => 'moodle-shared-bank-discovery',
            'readonly' => true,
            'site_url' => rtrim($CFG->wwwroot, '/'),
            'courseid' => (int)$cm->course,
            'banks' => [[
                'courseid' => (int)$cm->course,
                'cmid' => (int)$cm->id,
                'contextid' => (int)$context->id,
                'instance' => (int)$cm->instance,
                'name' => $cm->name,
                'modname' => 'qbank',
            ]],
        ];
    }

    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'schema_version' => new external_value(PARAM_INT, 'Discovery schema version'),
            'document_type' => new external_value(PARAM_TEXT, 'Shared-bank discovery document type'),
            'readonly' => new external_value(PARAM_BOOL, 'No state changed'),
            'site_url' => new external_value(PARAM_URL, 'Configured Moodle site URL'),
            'courseid' => new external_value(PARAM_INT, 'Owning course, including site home'),
            'banks' => new external_multiple_structure(new external_single_structure([
                'courseid' => new external_value(PARAM_INT, 'Owning course ID'),
                'cmid' => new external_value(PARAM_INT, 'Question-bank course module ID'),
                'contextid' => new external_value(PARAM_INT, 'Exact question-bank module context ID'),
                'instance' => new external_value(PARAM_INT, 'Question-bank activity instance ID'),
                'name' => new external_value(PARAM_RAW, 'Question-bank name'),
                'modname' => new external_value(PARAM_PLUGIN, 'Shared bank module type'),
            ])),
        ]);
    }
}
