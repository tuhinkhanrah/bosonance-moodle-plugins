<?php
namespace local_bosonanceboostunion\external;

defined('MOODLE_INTERNAL') || die();

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;

class configure extends external_api {
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'payload' => new external_value(PARAM_RAW, 'JSON settings patch'),
            'dryrun' => new external_value(PARAM_BOOL, 'Preview without writing', VALUE_DEFAULT, true),
            'expectedhash' => new external_value(PARAM_RAW, 'Fresh preview plan hash', VALUE_DEFAULT, ''),
            'backupconfirmed' => new external_value(PARAM_BOOL, 'Confirm current database and moodledata backup',
                VALUE_DEFAULT, false),
        ]);
    }

    public static function execute(string $payload, bool $dryrun = true, string $expectedhash = '',
            bool $backupconfirmed = false): array {
        $params = self::validate_parameters(self::execute_parameters(),
            compact('payload', 'dryrun', 'expectedhash', 'backupconfirmed'));
        return \local_bosonanceboostunion\configuration::run(
            $params['payload'], $params['dryrun'], $params['expectedhash'], $params['backupconfirmed']);
    }

    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'dryrun' => new external_value(PARAM_BOOL, 'Whether this was a preview'),
            'planhash' => new external_value(PARAM_ALPHANUM, 'SHA-256 preview binding'),
            'changesjson' => new external_value(PARAM_RAW, 'Before, requested and (after apply) saved values'),
        ]);
    }
}
