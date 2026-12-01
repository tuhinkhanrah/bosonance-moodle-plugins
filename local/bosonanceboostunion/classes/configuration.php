<?php
namespace local_bosonanceboostunion;

defined('MOODLE_INTERNAL') || die();

class configuration {
    public static function run(string $payload, bool $dryrun = true, string $expectedhash = '',
            bool $backupconfirmed = false): array {
        global $CFG, $DB, $USER;
        access::require_admin();
        $changes = self::parse($payload);
        if (!$dryrun) {
            access::require_writes($backupconfirmed);
        }
        $lock = \core\lock\lock_config::get_lock_factory('local_bosonanceboostunion')->get_lock('settings', 10);
        if (!$lock) {
            throw new \moodle_exception('lockfailed', 'local_bosonanceboostunion');
        }
        try {
            $catalog = catalog::discover();
            $plan = [];
            $drafts = [];
            $writes = [];
            foreach ($changes as $name => $change) {
                $entry = $catalog['settings'][$name] ?? null;
                if (!$entry || !catalog::describe($entry)['apiwritable']) {
                    throw new \moodle_exception('invalidsetting', 'local_bosonanceboostunion', '', $name);
                }
                $setting = $entry['setting'];
                $action = array_key_exists('action', $change) ? $change['action'] : 'set';
                $isfile = $setting instanceof \admin_setting_configstoredfile;
                if ($action === 'clear' && !$isfile) {
                    throw new \moodle_exception('invalidsetting', 'local_bosonanceboostunion', '', $name);
                }
                if ($action !== 'set') {
                    $change['value'] = $isfile ? '' : self::default_value($setting);
                    if ($action === 'reset'
                            && $setting instanceof \theme_boost_union\admin_setting_configselect_with_courseoverride) {
                        $change['courseoverride'] = catalog::default_courseoverride($setting);
                    }
                }
                if (!$isfile || $action === 'set') {
                    self::validate_value($setting, $change['value']);
                }
                $writes[$name] = $change;
                $plan[$name] = ['before' => $setting->get_setting(), 'after' => $change['value']];
                if ($action !== 'set') {
                    $plan[$name]['action'] = $action;
                }
                if (array_key_exists('courseoverride', $change)) {
                    if (!$setting instanceof \theme_boost_union\admin_setting_configselect_with_courseoverride
                            || isset($CFG->forced_plugin_settings['theme_boost_union'][$setting->name . '_courseoverride'])) {
                        throw new \moodle_exception('invalidsetting', 'local_bosonanceboostunion', '', $name);
                    }
                    $plan[$name]['courseoverride'] = $change['courseoverride'];
                }
                if ($isfile && $action === 'set') {
                    $drafts[$name] = self::draft_files($change['value']);
                }
            }
            $state = [
                'config' => $DB->get_records('config_plugins', ['plugin' => 'theme_boost_union'], 'name', 'name,value'),
                'files' => self::theme_files(),
            ];
            $hash = hash('sha256', catalog::encode([$CFG->wwwroot, (int)$USER->id, $changes, $plan, $state, $drafts]));
            $result = ['dryrun' => $dryrun, 'planhash' => $hash, 'changesjson' => catalog::encode($plan)];
            if ($dryrun) {
                return $result;
            }
            if (!preg_match('/^[a-f0-9]{64}$/D', $expectedhash) || !hash_equals($hash, $expectedhash)) {
                throw new \moodle_exception('staleplan', 'local_bosonanceboostunion');
            }
            $transaction = $DB->start_delegated_transaction();
            try {
                // Native order is significant for dependent date and time settings.
                foreach ($catalog['settings'] as $name => $entry) {
                    if (!isset($changes[$name])) {
                        continue;
                    }
                    $setting = $entry['setting'];
                    $change = $writes[$name];
                    if ($setting instanceof \admin_setting_configstoredfile && ($change['action'] ?? 'set') !== 'set') {
                        $change['value'] = file_get_unused_draft_itemid();
                        get_file_storage()->create_directory(\context_user::instance($USER->id)->id,
                            'user', 'draft', $change['value'], '/');
                    }
                    $error = $setting->write_setting($change['value']);
                    if ($error !== '') {
                        throw new \moodle_exception('writefailed', 'local_bosonanceboostunion', '', $name . ': ' . $error);
                    }
                    if (array_key_exists('courseoverride', $change)) {
                        if (!$setting->write_setting_flags([
                            $setting->get_full_name() . '_courseoverride' => $change['courseoverride'],
                        ])) {
                            throw new \moodle_exception('writefailed', 'local_bosonanceboostunion', '', $name);
                        }
                    }
                }
                \local_bosonanceboostunion\event\settings_changed::create([
                    'context' => \context_system::instance(),
                    'other' => ['settings' => array_keys($changes)],
                ])->trigger();
                $transaction->allow_commit();
            } catch (\Throwable $exception) {
                \cache::make('core', 'config')->delete('theme_boost_union');
                $transaction->rollback($exception);
            }
            self::post_write_settings($catalog['settings'], $plan);
            $result['changesjson'] = catalog::encode($plan);
            return $result;
        } finally {
            $lock->release();
        }
    }

    private static function post_write_settings(array $settings, array &$plan): void {
        $errors = [];
        foreach ($settings as $name => $entry) {
            if (!isset($plan[$name])) {
                continue;
            }
            try {
                $entry['setting']->post_write_settings($plan[$name]['before']);
            } catch (\Throwable $exception) {
                $errors[$name] = $exception->getMessage();
            }
            $plan[$name]['saved'] = $entry['setting']->get_setting();
        }
        if ($errors) {
            throw new \moodle_exception('callbackfailed', 'local_bosonanceboostunion', '',
                implode(', ', array_keys($errors)), catalog::encode($errors));
        }
    }

    private static function parse(string $payload): array {
        if (strlen($payload) > 1048576) {
            self::invalid('Patch exceeds 1 MiB.');
        }
        try {
            $object = json_decode($payload, false, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            self::invalid('Malformed JSON.');
        }
        if (!is_object($object) || array_keys((array)$object) !== ['settings']
                || !is_array($object->settings) || !$object->settings || count($object->settings) > 1000) {
            self::invalid('Expected a settings list containing 1 to 1000 changes.');
        }
        $changes = [];
        foreach ($object->settings as $change) {
            if (!is_object($change)) {
                self::invalid('Each change must be an object.');
            }
            $change = (array)$change;
            $name = $change['name'] ?? '';
            $action = $change['action'] ?? 'set';
            if (!is_string($name) || !preg_match('/^theme_boost_union\/[a-zA-Z0-9_]+$/D', $name)
                    || isset($changes[$name]) || !in_array($action, ['set', 'reset', 'clear'], true)
                    || array_key_exists('value', $change) !== ($action === 'set')
                    || ($action !== 'set' && array_key_exists('courseoverride', $change))
                    || array_diff(array_keys($change), ['name', 'value', 'courseoverride', 'action'])
                    || (array_key_exists('courseoverride', $change) && !is_bool($change['courseoverride']))) {
                self::invalid('Invalid, duplicate or out-of-scope setting name or fields.');
            }
            if (isset($change['value']) && is_object($change['value'])) {
                $change['value'] = (array)$change['value'];
            }
            unset($change['name']);
            $changes[$name] = $change;
        }
        ksort($changes);
        return $changes;
    }

    public static function default_value(\admin_setting $setting) {
        $value = $setting->get_defaultsetting();
        if ($value !== null) {
            return $value;
        }
        // Moodle renders absent collection/text defaults as empty inputs.
        if ($setting instanceof \admin_setting_configmultiselect || $setting instanceof \admin_setting_configmulticheckbox) {
            return [];
        }
        if ($setting instanceof \theme_boost_union\admin_setting_configdatetime) {
            return 0;
        }
        if ($setting instanceof \admin_setting_configtext || $setting instanceof \admin_setting_configstoredfile) {
            return '';
        }
        throw new \moodle_exception('invalidvalue', 'local_bosonanceboostunion', '',
            $setting->plugin . '/' . $setting->name . ' (no native default)');
    }

    private static function validate_value(\admin_setting $setting, $value): void {
        $name = $setting->plugin . '/' . $setting->name;
        $valid = is_string($value) || is_int($value);
        if ($setting instanceof \admin_setting_configstoredfile) {
            $valid = is_int($value) && $value > 0;
            if ($valid) {
                self::draft_files($value);
            }
        } else if ($setting instanceof \admin_setting_configmultiselect) {
            $setting->load_choices();
            $valid = is_array($value) && array_is_list($value);
            foreach ($valid ? $value : [] as $choice) {
                if ((!is_string($choice) && !is_int($choice)) || !array_key_exists($choice, $setting->choices ?? [])) {
                    $valid = false;
                }
            }
        } else if ($setting instanceof \admin_setting_configmulticheckbox) {
            $setting->load_choices();
            $valid = is_array($value);
            foreach ($valid ? $value : [] as $choice => $checked) {
                if (!array_key_exists($choice, $setting->choices ?? []) || !in_array($checked, [0, 1, '0', '1'], true)) {
                    $valid = false;
                }
            }
        } else if ($setting instanceof \admin_setting_configselect) {
            $setting->load_choices();
            $valid = $valid && array_key_exists($value, $setting->choices ?? []);
        } else if ($setting instanceof \admin_setting_configcheckbox) {
            $valid = $valid && in_array((string)$value, [$setting->yes, $setting->no], true);
        } else if ($setting instanceof \theme_boost_union\admin_setting_configdatetime) {
            $valid = is_int($value) && $value >= 0;
        } else if ($setting instanceof \admin_setting_configcolourpicker) {
            $valid = is_string($value);
        } else if ($setting instanceof \admin_setting_configtext) {
            $valid = $valid && $setting->validate((string)$value) === true;
        } else {
            $valid = false;
        }
        if (!$valid) {
            throw new \moodle_exception('invalidvalue', 'local_bosonanceboostunion', '', $name);
        }
    }

    private static function draft_files(int $draftid): array {
        global $USER;
        $files = get_file_storage()->get_area_files(\context_user::instance($USER->id)->id,
            'user', 'draft', $draftid, 'filepath,filename', true);
        if (!$files) {
            throw new \moodle_exception('invalidvalue', 'local_bosonanceboostunion', '', 'draft item ID');
        }
        return array_map(static fn($file) => [$file->get_filepath(), $file->get_filename(),
            $file->get_contenthash(), $file->get_filesize()], array_values($files));
    }

    private static function theme_files(): array {
        global $DB;
        $files = $DB->get_records_select('files',
            'contextid = :contextid AND component = :component AND filename <> :directory',
            ['contextid' => \context_system::instance()->id, 'component' => 'theme_boost_union', 'directory' => '.'],
            'filearea,itemid,filepath,filename', 'id,filearea,itemid,filepath,filename,contenthash');
        return array_values($files);
    }

    private static function invalid(string $detail): void {
        throw new \moodle_exception('invalidpatch', 'local_bosonanceboostunion', '', $detail);
    }
}
