<?php
namespace local_bosonanceboostunion\external;

defined('MOODLE_INTERNAL') || die();

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;
use local_bosonanceboostunion\access;
use local_bosonanceboostunion\catalog;

class get_catalog extends external_api {
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'offset' => new external_value(PARAM_INT, 'Zero-based setting offset', VALUE_DEFAULT, 0),
            'limit' => new external_value(PARAM_INT, 'Page size, 1 to 200', VALUE_DEFAULT, 100),
        ]);
    }

    public static function execute(int $offset = 0, int $limit = 100): array {
        $params = self::validate_parameters(self::execute_parameters(), compact('offset', 'limit'));
        access::require_admin();
        if ($params['offset'] < 0 || $params['limit'] < 1 || $params['limit'] > 200) {
            throw new \invalid_parameter_exception('Invalid catalog pagination.');
        }
        $catalog = catalog::discover();
        return ['json' => catalog::encode([
            'themeversion' => (int)get_config('theme_boost_union', 'version'),
            'enablewrites' => (bool)get_config('local_bosonanceboostunion', 'enablewrites'),
            'total' => count($catalog['settings']),
            'pages' => $catalog['pages'],
            'settings' => array_map([catalog::class, 'describe'],
                array_values(array_slice($catalog['settings'], $params['offset'], $params['limit'], true))),
        ])];
    }

    public static function execute_returns(): external_single_structure {
        return new external_single_structure(['json' => new external_value(PARAM_RAW, 'JSON catalog page')]);
    }
}
