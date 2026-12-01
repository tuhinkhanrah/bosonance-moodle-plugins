<?php
namespace local_bosonanceboostunion\external;

defined('MOODLE_INTERNAL') || die();

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;
use local_bosonanceboostunion\access;
use local_bosonanceboostunion\catalog;
use local_bosonanceboostunion\configuration;
use local_bosonanceboostunion\stored_files;

class export_settings extends external_api {
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'namesjson' => new external_value(PARAM_RAW, 'JSON list of setting names; empty list exports all',
                VALUE_DEFAULT, '[]'),
        ]);
    }

    public static function execute(string $namesjson = '[]'): array {
        global $CFG;
        self::validate_parameters(self::execute_parameters(), compact('namesjson'));
        access::require_admin();
        if (strlen($namesjson) > 131072) {
            throw new \invalid_parameter_exception('Setting selection exceeds 128 KiB.');
        }
        try {
            $names = json_decode($namesjson, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new \invalid_parameter_exception('Expected a JSON list of setting names.');
        }
        if (!is_array($names) || !array_is_list($names) || count($names) > 1000) {
            throw new \invalid_parameter_exception('Expected at most 1000 setting names.');
        }
        $seen = [];
        foreach ($names as $name) {
            if (!is_string($name) || !preg_match('/^theme_boost_union\/[a-zA-Z0-9_]+$/D', $name) || isset($seen[$name])) {
                throw new \invalid_parameter_exception('Invalid, duplicate or out-of-scope setting name.');
            }
            $seen[$name] = true;
        }
        $lock = \core\lock\lock_config::get_lock_factory('local_bosonanceboostunion')->get_lock('settings', 10);
        if (!$lock) {
            throw new \moodle_exception('lockfailed', 'local_bosonanceboostunion');
        }
        try {
            $catalog = catalog::discover();
            if (array_diff($names, array_keys($catalog['settings']))) {
                throw new \invalid_parameter_exception('Unknown Boost Union setting name.');
            }
            $items = [];
            $excluded = [];
            $bytes = 0;
            foreach ($catalog['settings'] as $name => $entry) {
                if ($names && !isset($seen[$name])) {
                    continue;
                }
                $description = catalog::describe($entry);
                if (!$description['apiwritable']) {
                    $excluded[] = ['name' => $name, 'reason' => $description['readonly'] ? 'readonly' : 'native-editor'];
                    continue;
                }
                $setting = $entry['setting'];
                $item = ['name' => $name, 'input' => $description['input'],
                    'value' => $description['value'] ?? configuration::default_value($setting)];
                if (array_key_exists('courseoverride', $description)) {
                    if (isset($CFG->forced_plugin_settings['theme_boost_union'][$setting->name . '_courseoverride'])) {
                        $excluded[] = ['name' => $name, 'reason' => 'courseoverride-readonly'];
                    } else {
                        $item['courseoverride'] = $description['courseoverride'];
                    }
                }
                if ($setting instanceof \admin_setting_configstoredfile) {
                    $item['files'] = stored_files::export($setting, $bytes);
                }
                $items[] = $item;
            }
            return ['json' => catalog::encode([
                'schema_version' => 1, 'document_type' => 'bosonance-boost-union-settings-backup',
                'themeversion' => (int)get_config('theme_boost_union', 'version'), 'source_url' => $CFG->wwwroot,
                'settings' => $items, 'excluded' => $excluded,
            ])];
        } finally {
            $lock->release();
        }
    }

    public static function execute_returns(): external_single_structure {
        return new external_single_structure(['json' => new external_value(PARAM_RAW, 'Portable settings and file contents')]);
    }
}
