<?php
namespace local_bosonancecoursemanager\external;

defined('MOODLE_INTERNAL') || die();

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;
use local_bosonancecoursemanager\module_adoption as manager;

class module_adoption extends external_api {
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'courseid' => new external_value(PARAM_INT, 'Exact managed course ID'),
            'courseidentity' => new external_value(PARAM_RAW, 'Reviewed course identity'),
            'templatehash' => new external_value(PARAM_ALPHANUM, 'Reviewed template SHA-256'),
            'identity' => new external_value(PARAM_RAW, 'Desired managed identity'),
            'cmid' => new external_value(PARAM_INT, 'Exact existing course module ID'),
            'modname' => new external_value(PARAM_ALPHANUMEXT, 'Expected Moodle module type'),
            'parentidentity' => new external_value(PARAM_RAW, 'Existing mapped parent identity'),
            'snapshotsha256' => new external_value(PARAM_ALPHANUM, 'Reviewed managed-course snapshot'),
            'dryrun' => new external_value(PARAM_BOOL, 'Preview by default', VALUE_DEFAULT, true),
            'expectedhash' => new external_value(PARAM_ALPHANUM, 'Reviewed plan hash', VALUE_DEFAULT, ''),
            'approve' => new external_value(PARAM_BOOL, 'Explicit mapping approval', VALUE_DEFAULT, false),
        ]);
    }

    public static function execute(int $courseid, string $courseidentity, string $templatehash, string $identity,
            int $cmid, string $modname, string $parentidentity, string $snapshotsha256, bool $dryrun = true,
            string $expectedhash = '', bool $approve = false): array {
        $p = self::validate_parameters(self::execute_parameters(), compact('courseid', 'courseidentity', 'templatehash',
            'identity', 'cmid', 'modname', 'parentidentity', 'snapshotsha256', 'dryrun', 'expectedhash', 'approve'));
        return manager::run($p['courseid'], $p['courseidentity'], $p['templatehash'], $p['identity'], $p['cmid'],
            $p['modname'], $p['parentidentity'], $p['snapshotsha256'], $p['dryrun'], $p['expectedhash'], $p['approve']);
    }

    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'dryrun' => new external_value(PARAM_BOOL, 'Preview state'),
            'planhash' => new external_value(PARAM_ALPHANUM, 'Plan hash'),
            'action' => new external_value(PARAM_ALPHA, 'adopt or keep'),
            'courseid' => new external_value(PARAM_INT, 'Course ID'),
            'identity' => new external_value(PARAM_RAW, 'Managed identity'),
            'cmid' => new external_value(PARAM_INT, 'Module ID'),
            'modname' => new external_value(PARAM_ALPHANUMEXT, 'Module type'),
            'parentidentity' => new external_value(PARAM_RAW, 'Parent identity'),
            'nativeidnumber' => new external_value(PARAM_RAW, 'Unchanged native module ID number'),
            'sectionid' => new external_value(PARAM_INT, 'Exact parent section'),
            'templatehash' => new external_value(PARAM_ALPHANUM, 'Template SHA-256'),
        ]);
    }
}
