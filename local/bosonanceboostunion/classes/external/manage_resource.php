<?php
namespace local_bosonanceboostunion\external;

defined('MOODLE_INTERNAL') || die();

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;
use local_bosonanceboostunion\catalog;
use local_bosonanceboostunion\resources;

class manage_resource extends external_api {
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'payload' => new external_value(PARAM_RAW, 'Resource operation JSON object'),
            'dryrun' => new external_value(PARAM_BOOL, 'Preview without writing', VALUE_DEFAULT, true),
            'expectedhash' => new external_value(PARAM_ALPHANUMEXT, 'Plan hash from preview', VALUE_DEFAULT, ''),
            'backupconfirmed' => new external_value(PARAM_BOOL, 'Explicit backup confirmation', VALUE_DEFAULT, false),
        ]);
    }

    public static function execute(string $payload, bool $dryrun = true, string $expectedhash = '',
            bool $backupconfirmed = false): array {
        $params = self::validate_parameters(self::execute_parameters(), compact(
            'payload', 'dryrun', 'expectedhash', 'backupconfirmed'
        ));
        return resources::manage($params['payload'], $params['dryrun'], $params['expectedhash'],
            $params['backupconfirmed']);
    }

    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'dryrun' => new external_value(PARAM_BOOL, 'Whether this was a preview'),
            'planhash' => new external_value(PARAM_ALPHANUMEXT, 'SHA-256 plan hash'),
            'changesjson' => new external_value(PARAM_RAW, 'JSON resource change plan and apply result'),
        ]);
    }
}
