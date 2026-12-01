<?php
namespace local_bosonanceboostunion\external;

defined('MOODLE_INTERNAL') || die();

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;
use local_bosonanceboostunion\access;
use local_bosonanceboostunion\catalog;
use local_bosonanceboostunion\resources;

class get_resources extends external_api {
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'resource' => new external_value(PARAM_ALPHANUMEXT, 'Resource family'),
            'offset' => new external_value(PARAM_INT, 'Zero-based item offset', VALUE_DEFAULT, 0),
            'limit' => new external_value(PARAM_INT, 'Page size, 1 to 200', VALUE_DEFAULT, 100),
        ]);
    }

    public static function execute(string $resource, int $offset = 0, int $limit = 100): array {
        $params = self::validate_parameters(self::execute_parameters(), compact('resource', 'offset', 'limit'));
        access::require_admin();
        return ['json' => catalog::encode(resources::get($params['resource'], $params['offset'], $params['limit']))];
    }

    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'json' => new external_value(PARAM_RAW, 'JSON resource inventory page'),
        ]);
    }
}
