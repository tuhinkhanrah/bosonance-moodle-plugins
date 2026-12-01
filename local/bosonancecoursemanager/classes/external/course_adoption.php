<?php
namespace local_bosonancecoursemanager\external;

defined('MOODLE_INTERNAL') || die();

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;
use local_bosonancecoursemanager\course_adoption as manager;

class course_adoption extends external_api {
    private static function category_structure(): external_single_structure {
        return new external_single_structure([
            'categoryid' => new external_value(PARAM_INT, 'Explicit category ID'),
            'name' => new external_value(PARAM_RAW, 'Reviewed category name'),
        ]);
    }

    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'courseid' => new external_value(PARAM_INT, 'Explicit existing course ID'),
            'identity' => new external_value(PARAM_RAW, 'Reviewed proposal identity'),
            'nativeidnumber' => new external_value(PARAM_RAW, 'Exact existing course idnumber, including blank'),
            'fullname' => new external_value(PARAM_RAW, 'Proposed course name for review'),
            'templatehash' => new external_value(PARAM_ALPHANUM, 'Reviewed proposal SHA-256'),
            'categorypath' => new external_multiple_structure(self::category_structure(), 'Explicit root-to-leaf mapping'),
            'dryrun' => new external_value(PARAM_BOOL, 'Preview by default', VALUE_DEFAULT, true),
            'expectedhash' => new external_value(PARAM_ALPHANUM, 'Reviewed plan hash', VALUE_DEFAULT, ''),
            'approve' => new external_value(PARAM_BOOL, 'Explicit adoption approval', VALUE_DEFAULT, false),
        ]);
    }

    public static function execute(int $courseid, string $identity, string $nativeidnumber, string $fullname,
            string $templatehash, array $categorypath, bool $dryrun = true, string $expectedhash = '',
            bool $approve = false): array {
        $p = self::validate_parameters(self::execute_parameters(), compact('courseid', 'identity', 'nativeidnumber',
            'fullname', 'templatehash', 'categorypath', 'dryrun', 'expectedhash', 'approve'));
        return manager::run($p['courseid'], $p['identity'], $p['nativeidnumber'], $p['fullname'], $p['templatehash'],
            $p['categorypath'], $p['dryrun'], $p['expectedhash'], $p['approve']);
    }

    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'dryrun' => new external_value(PARAM_BOOL, 'Preview state'),
            'planhash' => new external_value(PARAM_ALPHANUM, 'Plan hash'),
            'action' => new external_value(PARAM_ALPHA, 'adopt or keep'),
            'courseid' => new external_value(PARAM_INT, 'Course ID'),
            'identity' => new external_value(PARAM_RAW, 'Proposal identity'),
            'nativeidnumber' => new external_value(PARAM_RAW, 'Preserved native course idnumber'),
            'fullname' => new external_value(PARAM_RAW, 'Current course name'),
            'shortname' => new external_value(PARAM_RAW, 'Current course short name'),
            'proposedfullname' => new external_value(PARAM_RAW, 'Proposed course name'),
            'templatehash' => new external_value(PARAM_ALPHANUM, 'Proposal SHA-256'),
            'categorypath' => new external_multiple_structure(self::category_structure(), 'Reviewed category mapping'),
            'modulecount' => new external_value(PARAM_INT, 'Existing modules, none adopted'),
            'sectioncount' => new external_value(PARAM_INT, 'Existing sections, none adopted'),
        ]);
    }
}
