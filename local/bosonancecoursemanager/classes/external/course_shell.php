<?php
namespace local_bosonancecoursemanager\external;

defined('MOODLE_INTERNAL') || die();

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;
use local_bosonancecoursemanager\course_shell as manager;

class course_shell extends external_api {
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'categorypath' => new external_multiple_structure(new external_single_structure([
                'identity' => new external_value(PARAM_RAW, 'Stable semantic category identity'),
                'idnumber' => new external_value(PARAM_RAW, 'Deterministic Moodle category idnumber'),
                'name' => new external_value(PARAM_TEXT, 'Reviewed Moodle category display name'),
            ]), 'Ordered root-to-leaf course category path'),
            'courseid' => new external_value(PARAM_INT, 'Zero for creation, otherwise exact owned course ID'),
            'identity' => new external_value(PARAM_RAW, 'Course proposal identity'),
            'idnumber' => new external_value(PARAM_RAW, 'Deterministic course idnumber'),
            'fullname' => new external_value(PARAM_RAW, 'Proposed full name'),
            'shortname' => new external_value(PARAM_RAW, 'Proposed short name'),
            'templatehash' => new external_value(PARAM_ALPHANUM, 'Reviewed proposal SHA-256'),
            'dryrun' => new external_value(PARAM_BOOL, 'Preview by default', VALUE_DEFAULT, true),
            'expectedhash' => new external_value(PARAM_ALPHANUM, 'Reviewed plan hash', VALUE_DEFAULT, ''),
            'allowupdate' => new external_value(PARAM_BOOL, 'Explicitly approve metadata updates', VALUE_DEFAULT, false),
        ]);
    }

    public static function execute(array $categorypath, int $courseid, string $identity, string $idnumber,
            string $fullname, string $shortname, string $templatehash, bool $dryrun = true,
            string $expectedhash = '', bool $allowupdate = false): array {
        $params = self::validate_parameters(self::execute_parameters(), compact(
            'categorypath', 'courseid', 'identity', 'idnumber', 'fullname', 'shortname', 'templatehash',
            'dryrun', 'expectedhash', 'allowupdate'));
        return manager::run($params['categorypath'], $params['courseid'], $params['identity'], $params['idnumber'],
            $params['fullname'], $params['shortname'], $params['templatehash'], $params['dryrun'],
            $params['expectedhash'], $params['allowupdate']);
    }

    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'dryrun' => new external_value(PARAM_BOOL, 'Preview state'),
            'planhash' => new external_value(PARAM_ALPHANUM, 'Plan hash'),
            'courseid' => new external_value(PARAM_INT, 'Course ID, or zero before creation'),
            'action' => new external_value(PARAM_ALPHA, 'create, update or keep'),
            'categoryid' => new external_value(PARAM_INT, 'Resolved target course category ID, or zero before creation'),
            'categories' => new external_multiple_structure(new external_single_structure([
                'identity' => new external_value(PARAM_RAW, 'Stable semantic category identity'),
                'idnumber' => new external_value(PARAM_RAW, 'Deterministic Moodle category idnumber'),
                'name' => new external_value(PARAM_TEXT, 'Reviewed Moodle category display name'),
                'parentidentity' => new external_value(PARAM_RAW, 'Parent category identity, or empty for the root'),
                'parentid' => new external_value(PARAM_INT, 'Resolved parent category ID, or zero until created'),
                'categoryid' => new external_value(PARAM_INT, 'Resolved category ID, or zero until created'),
                'action' => new external_value(PARAM_ALPHA, 'create or keep'),
            ]), 'Resolved parent-first course category actions'),
            'identity' => new external_value(PARAM_RAW, 'Course proposal identity'),
            'idnumber' => new external_value(PARAM_RAW, 'Deterministic course idnumber'),
            'templatehash' => new external_value(PARAM_ALPHANUM, 'Reviewed proposal SHA-256'),
            'fullname' => new external_value(PARAM_RAW, 'Proposed full name'),
            'shortname' => new external_value(PARAM_RAW, 'Proposed short name'),
            'currentfullname' => new external_value(PARAM_RAW, 'Current full name, or empty before creation'),
            'currentshortname' => new external_value(PARAM_RAW, 'Current short name, or empty before creation'),
        ]);
    }
}
