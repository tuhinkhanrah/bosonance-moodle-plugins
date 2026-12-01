<?php
namespace local_bosonancecoursemanager\external;

defined('MOODLE_INTERNAL') || die();

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;
use local_bosonancecoursemanager\catalog_entity as manager;

class catalog_entity_snapshot extends external_api {
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'entitytype' => new external_value(PARAM_ALPHA, 'course or category'),
            'entityid' => new external_value(PARAM_INT, 'Exact Moodle course/category ID'),
        ]);
    }

    public static function execute(string $entitytype, int $entityid): array {
        $params = self::validate_parameters(self::execute_parameters(), compact('entitytype', 'entityid'));
        return manager::inspect($params['entitytype'], $params['entityid']);
    }

    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'entitytype' => new external_value(PARAM_ALPHA, 'course or category'),
            'entityid' => new external_value(PARAM_INT, 'Exact Moodle course/category ID'),
            'snapshotjson' => new external_value(PARAM_RAW, 'Current core fields and custom course-field values'),
        ]);
    }
}
