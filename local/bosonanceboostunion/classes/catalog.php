<?php
namespace local_bosonanceboostunion;

defined('MOODLE_INTERNAL') || die();

class catalog {
    public static function discover(): array {
        global $CFG;
        require_once($CFG->libdir . '/adminlib.php');
        if ((int)get_config('theme_boost_union', 'version') < 2026100504) {
            throw new \moodle_exception('thememissing', 'local_bosonanceboostunion');
        }
        require_once($CFG->dirroot . '/theme/boost_union/lib.php');
        require_once($CFG->dirroot . '/theme/boost_union/locallib.php');
        $result = ['settings' => [], 'pages' => []];
        // Boost Union registers several external managers only in its compact tree.
        foreach ([false, true] as $fulltree) {
            $category = admin_get_root(true, $fulltree)->locate('theme_boost_union');
            if (!$category) {
                throw new \moodle_exception('thememissing', 'local_bosonanceboostunion');
            }
            self::walk($category, $result);
        }
        $result['pages'] = array_values($result['pages']);
        return $result;
    }

    private static function walk($node, array &$result): void {
        if (!$node->check_access()) {
            return;
        }
        if ($node instanceof \admin_category) {
            foreach ($node->children as $child) {
                self::walk($child, $result);
            }
        } else if ($node instanceof \admin_settingpage) {
            $url = new \core\url('/admin/settings.php', ['section' => $node->name]);
            $result['pages'][$node->name] = ['name' => $node->name, 'label' => (string)$node->visiblename,
                'url' => $url->out(false), 'kind' => 'settings'];
            foreach ($node->settings as $setting) {
                if ($setting->plugin !== 'theme_boost_union' || $setting->nosave) {
                    continue;
                }
                $name = $setting->plugin . '/' . $setting->name;
                $result['settings'][$name] = ['setting' => $setting, 'page' => $node->name,
                    'url' => $url->out(false)];
            }
        } else if ($node instanceof \admin_externalpage) {
            $result['pages'][$node->name] = ['name' => $node->name, 'label' => (string)$node->visiblename,
                'url' => $node->url->out(false), 'kind' => 'native-manager'];
        }
    }

    public static function describe(array $entry): array {
        $setting = $entry['setting'];
        $choices = null;
        if (method_exists($setting, 'load_choices')) {
            $setting->load_choices();
            $choices = $setting->choices;
        }
        $result = [
            'name' => $setting->plugin . '/' . $setting->name,
            'label' => (string)$setting->visiblename,
            'description' => (string)$setting->description,
            'class' => get_class($setting),
            'page' => $entry['page'], 'url' => $entry['url'],
            'value' => $setting->get_setting(), 'default' => $setting->get_defaultsetting(),
            'choices' => $choices, 'readonly' => $setting->is_readonly(),
            'input' => self::input_type($setting),
            'apiwritable' => !$setting->is_readonly() && self::input_type($setting) !== 'native-editor',
        ];
        if ($setting instanceof \theme_boost_union\admin_setting_configselect_with_courseoverride) {
            $stored = get_config('theme_boost_union', $setting->name . '_courseoverride');
            $result['courseoverride'] = $stored === false
                ? self::default_courseoverride($setting)
                : (bool)$stored;
        }
        return $result;
    }

    public static function default_courseoverride(
            \theme_boost_union\admin_setting_configselect_with_courseoverride $setting): bool {
        $defaults = [];
        $setting->get_setting_flag_defaults($defaults);
        return in_array(get_string('courseoverride', 'theme_boost_union'), $defaults, true);
    }

    public static function input_type(\admin_setting $setting): string {
        if ($setting instanceof \admin_setting_configstoredfile) {
            return 'draft-item-id';
        }
        if ($setting instanceof \admin_setting_configmultiselect) {
            return 'choice-list';
        }
        if ($setting instanceof \admin_setting_configmulticheckbox) {
            return 'choice-map';
        }
        if ($setting instanceof \theme_boost_union\admin_setting_configdatetime) {
            return 'timestamp';
        }
        if ($setting instanceof \admin_setting_configselect || $setting instanceof \admin_setting_configcheckbox
                || $setting instanceof \admin_setting_configtext || $setting instanceof \admin_setting_configcolourpicker) {
            return 'scalar';
        }
        return 'native-editor';
    }

    public static function encode($value): string {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
