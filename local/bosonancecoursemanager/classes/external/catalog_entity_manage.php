<?php
namespace local_bosonancecoursemanager\external;

defined('MOODLE_INTERNAL') || die();

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;
use local_bosonancecoursemanager\catalog_entity as manager;

class catalog_entity_manage extends external_api {
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'entitytype' => new external_value(PARAM_ALPHA, 'course or category'),
            'operation' => new external_value(PARAM_ALPHA, 'create, update, or delete'),
            'entityid' => new external_value(PARAM_INT, 'Exact Moodle course/category ID, or zero to create'),
            'expectedname' => new external_value(PARAM_RAW, 'Current fullname/category name identity'),
            'expectedidnumber' => new external_value(PARAM_RAW, 'Current idnumber identity'),
            'fieldsjson' => new external_value(PARAM_RAW, 'JSON object of supported Moodle core fields'),
            'dryrun' => new external_value(PARAM_BOOL, 'Return a plan without writing'),
            'expectedhash' => new external_value(PARAM_ALPHANUMEXT, 'Hash returned by the matching dry run'),
            'confirm' => new external_value(PARAM_BOOL, 'Explicitly confirm the planned operation'),
            'allowpopulated' => new external_value(PARAM_BOOL, 'Acknowledge deletion of course data'),
            'allowunmanaged' => new external_value(PARAM_BOOL, 'Allow deleting a course not managed by this plugin'),
        ]);
    }

    public static function execute(string $entitytype, string $operation, int $entityid, string $expectedname,
            string $expectedidnumber, string $fieldsjson, bool $dryrun, string $expectedhash,
            bool $confirm, bool $allowpopulated, bool $allowunmanaged): array {
        $params = self::validate_parameters(self::execute_parameters(), compact(
            'entitytype', 'operation', 'entityid', 'expectedname', 'expectedidnumber', 'fieldsjson',
            'dryrun', 'expectedhash', 'confirm', 'allowpopulated', 'allowunmanaged'
        ));
        return manager::run(
            $params['entitytype'],
            $params['operation'],
            $params['entityid'],
            $params['expectedname'],
            $params['expectedidnumber'],
            $params['fieldsjson'],
            $params['dryrun'],
            $params['expectedhash'],
            $params['confirm'],
            $params['allowpopulated'],
            $params['allowunmanaged']
        );
    }

    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'dryrun' => new external_value(PARAM_BOOL, 'Whether this was a plan-only result'),
            'planhash' => new external_value(PARAM_ALPHANUMEXT, 'Hash of the exact reviewed plan'),
            'entitytype' => new external_value(PARAM_ALPHA, 'course or category'),
            'operation' => new external_value(PARAM_ALPHA, 'create, update, or delete'),
            'entityid' => new external_value(PARAM_INT, 'Target or newly created ID'),
            'action' => new external_value(PARAM_ALPHA, 'Performed action'),
            'fieldsjson' => new external_value(PARAM_RAW, 'Validated field values'),
            'snapshotjson' => new external_value(PARAM_RAW, 'Current or resulting core fields'),
            'requiresacknowledgement' => new external_value(PARAM_BOOL, 'Whether course data requires acknowledgement'),
            'modulecount' => new external_value(PARAM_INT, 'Course module count'),
            'enrolmentcount' => new external_value(PARAM_INT, 'Course enrolment count'),
            'attemptcount' => new external_value(PARAM_INT, 'Quiz attempt count'),
        ]);
    }
}
