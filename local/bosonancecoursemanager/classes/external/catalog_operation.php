<?php
namespace local_bosonancecoursemanager\external;

defined('MOODLE_INTERNAL') || die();

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;

class catalog_operation extends external_api {
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'payload' => new external_value(PARAM_RAW, 'One category, course, or link JSON object'),
            'dryrun' => new external_value(PARAM_BOOL, 'Preview without writing', VALUE_DEFAULT, true),
            'expectedhash' => new external_value(PARAM_ALPHANUMEXT, 'Matching preview hash', VALUE_DEFAULT, ''),
        ]);
    }

    public static function execute(string $payload, bool $dryrun = true, string $expectedhash = ''): array {
        $params = self::validate_parameters(self::execute_parameters(), compact('payload', 'dryrun', 'expectedhash'));
        return \local_bosonancecoursemanager\catalog_operation::run(
            $params['payload'], $params['dryrun'], $params['expectedhash']);
    }

    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'dryrun' => new external_value(PARAM_BOOL, 'Whether no writes were requested'),
            'planhash' => new external_value(PARAM_ALPHANUMEXT, 'Exact state, site and user bound SHA256'),
            'action' => new external_value(PARAM_ALPHA, 'create, update, or keep'),
            'objectid' => new external_value(PARAM_INT, 'Native target ID; zero before creation'),
            'state' => new external_value(PARAM_RAW, 'Reviewed state, or verified resulting state, as JSON'),
        ]);
    }
}
