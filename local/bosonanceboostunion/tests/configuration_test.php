<?php
namespace local_bosonanceboostunion;

defined('MOODLE_INTERNAL') || die();

use local_bosonanceboostunion\external\configure;
use local_bosonanceboostunion\external\get_catalog;

class configuration_test extends \advanced_testcase {
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('enablewrites', 1, 'local_bosonanceboostunion');
    }

    private function patch(array $changes): string {
        return catalog::encode(['settings' => $changes]);
    }

    private function apply(string $patch): array {
        $preview = configure::execute($patch);
        return configure::execute($patch, false, $preview['planhash'], true);
    }

    public function test_catalog_includes_all_registered_values_and_native_managers(): void {
        $catalog = catalog::discover();
        $this->assertGreaterThan(100, count($catalog['settings']));
        foreach (['theme_boost_union/scss', 'theme_boost_union/scsspre', 'theme_boost_union/enablebuiltinsnippets'] as $name) {
            $this->assertArrayHasKey($name, $catalog['settings']);
        }
        $urls = array_column($catalog['pages'], 'url');
        foreach (['flavours/overview.php', 'snippets/overview.php', 'smartmenus/menus.php',
                'recommendations/overview.php', 'settings_overview.php'] as $suffix) {
            $this->assertNotEmpty(array_filter($urls, static fn($url) => str_contains($url, $suffix)), $suffix);
        }
        foreach (['look', 'feel', 'content', 'functionality', 'accessibility'] as $section) {
            $this->assertContains('theme_boost_union_' . $section, array_column($catalog['pages'], 'name'));
        }
        $first = \core_external\external_api::clean_returnvalue(get_catalog::execute_returns(), get_catalog::execute(0, 7));
        $second = get_catalog::execute(7, 7);
        $this->assertCount(7, json_decode($first['json'], true)['settings']);
        $this->assertNotEquals($first, $second);
        $this->assertSame(count($catalog['settings']), json_decode($first['json'], true)['total']);
    }

    public function test_preview_does_not_write_and_apply_uses_native_writers_and_audits_names_only(): void {
        set_config('scss', 'body { color: red; }', 'theme_boost_union');
        $patch = $this->patch([['name' => 'theme_boost_union/scss', 'value' => 'body { color: blue; }']]);
        $sink = $this->redirectEvents();
        $preview = configure::execute($patch);
        $this->assertTrue($preview['dryrun']);
        $this->assertSame('body { color: red; }', get_config('theme_boost_union', 'scss'));
        $this->assertCount(0, $sink->get_events());
        $result = configure::execute($patch, false, $preview['planhash'], true);
        $result = \core_external\external_api::clean_returnvalue(configure::execute_returns(), $result);
        $this->assertFalse($result['dryrun']);
        $this->assertSame('body { color: blue; }', get_config('theme_boost_union', 'scss'));
        $events = array_values(array_filter($sink->get_events(), static fn($e) => $e instanceof \local_bosonanceboostunion\event\settings_changed));
        $this->assertCount(1, $events);
        $this->assertSame(['settings' => ['theme_boost_union/scss']], $events[0]->other);
        $this->assertStringNotContainsString('blue', $events[0]->get_description());
    }

    public function test_colourpicker_values_are_writable_and_normalised_by_moodle(): void {
        $catalog = catalog::discover();
        foreach ($catalog['settings'] as $name => $entry) {
            if (!$entry['setting'] instanceof \admin_setting_configcolourpicker) {
                continue;
            }
            $this->assertTrue(catalog::describe($entry)['apiwritable']);
            $result = $this->apply($this->patch([['name' => $name, 'value' => 'aabbcc']]));
            $this->assertSame('#aabbcc', json_decode($result['changesjson'], true)[$name]['saved']);
            $this->assertSame('#aabbcc', $entry['setting']->get_setting());
            $patch = $this->patch([['name' => $name, 'value' => 'not-a-colour']]);
            $preview = configure::execute($patch);
            try {
                configure::execute($patch, false, $preview['planhash'], true);
                $this->fail('Invalid native colour syntax must fail on apply.');
            } catch (\moodle_exception $exception) {
                $this->assertSame('writefailed', $exception->errorcode);
            }
            $this->assertSame('#aabbcc', $entry['setting']->get_setting());
            return;
        }
        $this->fail('Colour-picker settings were not discovered.');
    }

    public function test_stale_preview_and_modified_patch_are_rejected(): void {
        $patch = $this->patch([['name' => 'theme_boost_union/scss', 'value' => 'body {}']]);
        $preview = configure::execute($patch);
        set_config('scsspre', '$brand-primary: red;', 'theme_boost_union');
        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage(get_string('staleplan', 'local_bosonanceboostunion'));
        configure::execute($patch, false, $preview['planhash'], true);
    }

    public function test_preview_is_bound_to_payload(): void {
        $patch = $this->patch([['name' => 'theme_boost_union/scss', 'value' => 'body {}']]);
        $preview = configure::execute($patch);
        $changed = $this->patch([['name' => 'theme_boost_union/scss', 'value' => '.changed {}']]);
        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage(get_string('staleplan', 'local_bosonanceboostunion'));
        configure::execute($changed, false, $preview['planhash'], true);
    }

    public function test_non_admin_cannot_read_or_preview(): void {
        $this->setUser($this->getDataGenerator()->create_user());
        foreach ([static fn() => get_catalog::execute(), fn() => configure::execute(
            $this->patch([['name' => 'theme_boost_union/scss', 'value' => '']]))] as $operation) {
            try {
                $operation();
                $this->fail('A non-administrator must not manage theme configuration.');
            } catch (\moodle_exception $exception) {
                $this->assertSame('adminrequired', $exception->errorcode);
            }
        }
    }

    public function test_preview_is_bound_to_administrator_and_site(): void {
        global $CFG;
        $patch = $this->patch([['name' => 'theme_boost_union/scss', 'value' => 'body {}']]);
        $preview = configure::execute($patch);
        $admin = $this->getDataGenerator()->create_user();
        $admins = get_config('core', 'siteadmins');
        set_config('siteadmins', $admins . ',' . $admin->id);
        $wwwroot = $CFG->wwwroot;
        foreach (['actor', 'site'] as $case) {
            if ($case === 'actor') {
                $this->setUser($admin);
            } else {
                $this->setAdminUser();
                $CFG->wwwroot = 'http://127.0.0.1';
            }
            try {
                configure::execute($patch, false, $preview['planhash'], true);
                $this->fail('A preview must be bound to the administrator and site.');
            } catch (\moodle_exception $exception) {
                $this->assertSame('staleplan', $exception->errorcode);
            } finally {
                $CFG->wwwroot = $wwwroot;
            }
        }
    }

    public function test_remote_http_cannot_apply(): void {
        global $CFG;
        $patch = $this->patch([['name' => 'theme_boost_union/scss', 'value' => '']]);
        $preview = configure::execute($patch);
        $wwwroot = $CFG->wwwroot;
        try {
            $CFG->wwwroot = 'http://moodle.example.test';
            $this->expectException(\moodle_exception::class);
            $this->expectExceptionMessage(get_string('httpsrequired', 'local_bosonanceboostunion'));
            configure::execute($patch, false, $preview['planhash'], true);
        } finally {
            $CFG->wwwroot = $wwwroot;
        }
    }

    public function test_courseoverride_is_preserved_unless_explicitly_changed(): void {
        $catalog = catalog::discover();
        foreach ($catalog['settings'] as $name => $entry) {
            $setting = $entry['setting'];
            if (!$setting instanceof \theme_boost_union\admin_setting_configselect_with_courseoverride) {
                continue;
            }
            $setting->load_choices();
            $value = array_key_first($setting->choices);
            set_config($setting->name . '_courseoverride', 1, 'theme_boost_union');
            $this->apply($this->patch([['name' => $name, 'value' => $value]]));
            $this->assertEquals(1, get_config('theme_boost_union', $setting->name . '_courseoverride'));
            $this->apply($this->patch([['name' => $name, 'value' => $value, 'courseoverride' => false]]));
            $this->assertFalse((bool)get_config('theme_boost_union', $setting->name . '_courseoverride'));
            unset_config($setting->name . '_courseoverride', 'theme_boost_union');
            $defaults = [];
            $setting->get_setting_flag_defaults($defaults);
            $this->assertSame(in_array(get_string('courseoverride', 'theme_boost_union'), $defaults),
                catalog::describe($entry)['courseoverride']);
            return;
        }
        $this->fail('Boost Union course override settings were not discovered.');
    }

    public function test_native_write_validation_rolls_back_earlier_changes(): void {
        global $DB;
        set_config('scss', '.original {}', 'theme_boost_union');
        catalog::discover();
        $patch = $this->patch([
            ['name' => 'theme_boost_union/scss', 'value' => '.changed {}'],
            ['name' => 'theme_boost_union/infobanner1enabled', 'value' => THEME_BOOST_UNION_SETTING_SELECT_YES],
            ['name' => 'theme_boost_union/infobanner1mode', 'value' => THEME_BOOST_UNION_SETTING_INFOBANNERMODE_TIMEBASED],
            ['name' => 'theme_boost_union/infobanner1start', 'value' => 2000],
            ['name' => 'theme_boost_union/infobanner1end', 'value' => 1000],
        ]);
        $preview = configure::execute($patch);
        $logcount = $DB->count_records('config_log', ['plugin' => 'theme_boost_union']);
        $sink = $this->redirectEvents();
        try {
            configure::execute($patch, false, $preview['planhash'], true);
            $this->fail('Native date dependency validation must reject this batch.');
        } catch (\moodle_exception $exception) {
            $this->assertSame('writefailed', $exception->errorcode);
        }
        $this->assertSame('.original {}', get_config('theme_boost_union', 'scss'));
        $this->assertSame($logcount, $DB->count_records('config_log', ['plugin' => 'theme_boost_union']));
        $this->assertCount(0, array_filter($sink->get_events(),
            static fn($event) => $event instanceof \local_bosonanceboostunion\event\settings_changed));
    }

    public function test_native_order_allows_dependent_dates_in_reverse_payload_order(): void {
        catalog::discover();
        $this->apply($this->patch([
            ['name' => 'theme_boost_union/infobanner1end', 'value' => 3000],
            ['name' => 'theme_boost_union/infobanner1start', 'value' => 2000],
            ['name' => 'theme_boost_union/infobanner1enabled', 'value' => THEME_BOOST_UNION_SETTING_SELECT_YES],
            ['name' => 'theme_boost_union/infobanner1mode', 'value' => THEME_BOOST_UNION_SETTING_INFOBANNERMODE_TIMEBASED],
        ]));
        $this->assertEquals(2000, get_config('theme_boost_union', 'infobanner1start'));
        $this->assertEquals(3000, get_config('theme_boost_union', 'infobanner1end'));
    }

    public function test_invalid_multiple_choice_values_are_not_silently_filtered(): void {
        $catalog = catalog::discover();
        $seen = [];
        foreach ($catalog['settings'] as $name => $entry) {
            $setting = $entry['setting'];
            if ($setting instanceof \admin_setting_configmultiselect && !isset($seen['list'])) {
                $value = ['not-an-option'];
                $seen['list'] = true;
            } else if ($setting instanceof \admin_setting_configmulticheckbox && !isset($seen['map'])) {
                $value = ['not-an-option' => 1];
                $seen['map'] = true;
            } else {
                continue;
            }
            try {
                configure::execute($this->patch([['name' => $name, 'value' => $value]]));
                $this->fail('Invalid choices must not be silently filtered.');
            } catch (\moodle_exception $exception) {
                $this->assertSame('invalidvalue', $exception->errorcode);
            }
        }
        $this->assertCount(2, $seen);
    }

    public function test_disabled_writes_and_backup_confirmation_are_required(): void {
        $patch = $this->patch([['name' => 'theme_boost_union/scss', 'value' => '']]);
        $preview = configure::execute($patch);
        foreach ([['enabled' => 0, 'backup' => true, 'error' => 'writesdisabled'],
                ['enabled' => 1, 'backup' => false, 'error' => 'backuprequired']] as $case) {
            set_config('enablewrites', $case['enabled'], 'local_bosonanceboostunion');
            try {
                configure::execute($patch, false, $preview['planhash'], $case['backup']);
                $this->fail('Unsafe apply must be rejected.');
            } catch (\moodle_exception $exception) {
                $this->assertSame($case['error'], $exception->errorcode);
            }
        }
    }

    public function test_unknown_out_of_scope_duplicate_forced_and_bad_choice_values_fail(): void {
        global $CFG;
        $catalog = catalog::discover();
        $select = null;
        foreach ($catalog['settings'] as $name => $entry) {
            if ($entry['setting'] instanceof \admin_setting_configselect
                    && !$entry['setting'] instanceof \admin_setting_configmultiselect) {
                $select = $name;
                break;
            }
        }
        $this->assertNotNull($select);
        $CFG->forced_plugin_settings['theme_boost_union']['scsspre'] = 'forced';
        $cases = [
            [['name' => 'core/theme', 'value' => 'boost']],
            [['name' => 'theme_boost_union/not_a_setting', 'value' => 'x']],
            [['name' => 'theme_boost_union/scsspre', 'value' => 'x']],
            [['name' => $select, 'value' => 'not-a-valid-choice']],
            [['name' => 'theme_boost_union/scss', 'value' => 'a'],
             ['name' => 'theme_boost_union/scss', 'value' => 'b']],
            [['name' => 'theme_boost_union/scss', 'value' => ['unexpected']]],
        ];
        foreach ($cases as $changes) {
            try {
                configure::execute($this->patch($changes));
                $this->fail('Invalid change must be rejected.');
            } catch (\moodle_exception $exception) {
                $this->assertContains($exception->errorcode, ['invalidpatch', 'invalidsetting', 'invalidvalue']);
            }
        }
        unset($CFG->forced_plugin_settings['theme_boost_union']['scsspre']);
    }

    public function test_file_settings_reject_another_users_draft(): void {
        catalog::discover();
        $user = $this->getDataGenerator()->create_user();
        $draftid = file_get_unused_draft_itemid();
        get_file_storage()->create_file_from_string([
            'contextid' => \context_user::instance($user->id)->id, 'component' => 'user', 'filearea' => 'draft',
            'itemid' => $draftid, 'filepath' => '/', 'filename' => 'private.png',
        ], 'another users file');
        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage(get_string('invalidvalue', 'local_bosonanceboostunion', 'draft item ID'));
        configure::execute($this->patch([['name' => 'theme_boost_union/logo', 'value' => $draftid]]));
    }

    public function test_file_setting_saves_owned_draft_and_binds_preview_to_file_content(): void {
        global $USER;
        $catalog = catalog::discover();
        $name = null;
        foreach ($catalog['settings'] as $key => $entry) {
            if ($entry['setting'] instanceof \admin_setting_configstoredfile) {
                $name = $key;
                break;
            }
        }
        $this->assertNotNull($name);
        $draftid = file_get_unused_draft_itemid();
        $context = \context_user::instance($USER->id);
        $fs = get_file_storage();
        $file = $fs->create_file_from_string([
            'contextid' => $context->id, 'component' => 'user', 'filearea' => 'draft',
            'itemid' => $draftid, 'filepath' => '/', 'filename' => 'logo.png',
        ], base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a0uUAAAAASUVORK5CYII='));
        $patch = $this->patch([['name' => $name, 'value' => $draftid]]);
        $preview = configure::execute($patch);
        $result = configure::execute($patch, false, $preview['planhash'], true);
        $saved = json_decode($result['changesjson'], true)[$name]['saved'];
        $this->assertSame('/logo.png', $saved);
        $files = $fs->get_area_files(\context_system::instance()->id, 'theme_boost_union', 'logo', false, 'id', false);
        $this->assertNotEmpty($files);
        $preview = configure::execute($patch);
        $savedfile = reset($files);
        $record = ['contextid' => $savedfile->get_contextid(), 'component' => $savedfile->get_component(),
            'filearea' => $savedfile->get_filearea(), 'itemid' => $savedfile->get_itemid(),
            'filepath' => $savedfile->get_filepath(), 'filename' => $savedfile->get_filename()];
        $savedfile->delete();
        $fs->create_file_from_string($record, 'replacement content');
        try {
            configure::execute($patch, false, $preview['planhash'], true);
            $this->fail('A changed theme file must invalidate the preview.');
        } catch (\moodle_exception $exception) {
            $this->assertSame('staleplan', $exception->errorcode);
        }
        $preview = configure::execute($patch);
        $file->delete();
        try {
            configure::execute($patch, false, $preview['planhash'], true);
            $this->fail('A changed draft must not reuse a preview.');
        } catch (\moodle_exception $exception) {
            $this->assertContains($exception->errorcode, ['invalidvalue', 'staleplan']);
        }
    }

    public function test_reset_restores_native_default_and_courseoverride_flag(): void {
        set_config('scss', '.changed {}', 'theme_boost_union');
        $catalog = catalog::discover();
        $changes = [['name' => 'theme_boost_union/scss', 'action' => 'reset']];
        foreach ($catalog['settings'] as $name => $entry) {
            $setting = $entry['setting'];
            if ($setting instanceof \theme_boost_union\admin_setting_configselect_with_courseoverride) {
                $defaultflag = catalog::default_courseoverride($setting);
                set_config($setting->name . '_courseoverride', (int)!$defaultflag, 'theme_boost_union');
                $changes[] = ['name' => $name, 'action' => 'reset'];
                break;
            }
        }
        $result = $this->apply($this->patch($changes));
        $plan = json_decode($result['changesjson'], true);
        $this->assertSame('', get_config('theme_boost_union', 'scss'));
        $this->assertSame('reset', $plan['theme_boost_union/scss']['action']);
        $this->assertCount(2, $changes);
        $this->assertSame($defaultflag, $plan[$name]['courseoverride']);
        $this->assertSame($defaultflag, (bool)get_config('theme_boost_union', $setting->name . '_courseoverride'));
    }

    public function test_clear_and_reset_files_preview_without_creating_drafts_and_remove_files(): void {
        global $DB, $USER;
        catalog::discover();
        $contextid = \context_user::instance($USER->id)->id;
        foreach (['clear', 'reset'] as $action) {
            $draftid = file_get_unused_draft_itemid();
            get_file_storage()->create_file_from_string([
                'contextid' => $contextid, 'component' => 'user', 'filearea' => 'draft', 'itemid' => $draftid,
                'filepath' => '/', 'filename' => 'logo.png',
            ], base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a0uUAAAAASUVORK5CYII='));
            $this->apply($this->patch([['name' => 'theme_boost_union/logo', 'value' => $draftid]]));
            $patch = $this->patch([['name' => 'theme_boost_union/logo', 'action' => $action]]);
            $count = $DB->count_records('files', ['component' => 'user', 'filearea' => 'draft', 'contextid' => $contextid]);
            $preview = configure::execute($patch);
            $this->assertSame($count, $DB->count_records('files',
                ['component' => 'user', 'filearea' => 'draft', 'contextid' => $contextid]));
            $this->assertSame('/logo.png', get_config('theme_boost_union', 'logo'));
            $result = configure::execute($patch, false, $preview['planhash'], true);
            $this->assertSame('', json_decode($result['changesjson'], true)['theme_boost_union/logo']['saved']);
            $this->assertSame([], get_file_storage()->get_area_files(\context_system::instance()->id,
                'theme_boost_union', 'logo', 0, 'id', false));
        }
    }

    public function test_export_files_is_read_only_scoped_and_contains_verified_content(): void {
        global $DB, $USER;
        catalog::discover();
        $content = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a0uUAAAAASUVORK5CYII=');
        $draftid = file_get_unused_draft_itemid();
        get_file_storage()->create_file_from_string([
            'contextid' => \context_user::instance($USER->id)->id, 'component' => 'user', 'filearea' => 'draft',
            'itemid' => $draftid, 'filepath' => '/', 'filename' => 'logo.png',
        ], $content);
        $this->apply($this->patch([['name' => 'theme_boost_union/logo', 'value' => $draftid]]));
        $filecount = $DB->count_records('files');
        $raw = \local_bosonanceboostunion\external\export_settings::execute(
            catalog::encode(['theme_boost_union/logo', 'theme_boost_union/scss']));
        $raw = \core_external\external_api::clean_returnvalue(
            \local_bosonanceboostunion\external\export_settings::execute_returns(), $raw);
        $backup = json_decode($raw['json'], true);
        $this->assertSame($filecount, $DB->count_records('files'));
        $this->assertCount(2, $backup['settings']);
        $item = array_column($backup['settings'], null, 'name')['theme_boost_union/logo'];
        $this->assertCount(1, $item['files']);
        $this->assertSame($content, base64_decode($item['files'][0]['content_base64'], true));
        $this->assertSame(hash('sha256', $content), $item['files'][0]['sha256']);
        $this->assertSame(strlen($content), $item['files'][0]['bytes']);
        $this->setUser($this->getDataGenerator()->create_user());
        $this->expectException(\moodle_exception::class);
        \local_bosonanceboostunion\external\export_settings::execute();
    }

    public function test_all_exported_nonfile_defaults_are_valid_restore_inputs(): void {
        $backup = json_decode(\local_bosonanceboostunion\external\export_settings::execute()['json'], true);
        $changes = [];
        foreach ($backup['settings'] as $item) {
            $change = ['name' => $item['name']];
            if ($item['input'] === 'draft-item-id') {
                $change['action'] = 'clear';
            } else {
                $change['value'] = $item['value'];
                if (array_key_exists('courseoverride', $item)) {
                    $change['courseoverride'] = $item['courseoverride'];
                }
            }
            $changes[] = $change;
        }
        $this->assertGreaterThan(100, count($changes));
        $preview = configure::execute($this->patch($changes));
        $this->assertCount(count($changes), json_decode($preview['changesjson'], true));
    }

    public function test_reset_and_clear_reject_ambiguous_values_and_nonfile_clear(): void {
        foreach ([
            ['name' => 'theme_boost_union/scss', 'action' => 'reset', 'value' => 'x'],
            ['name' => 'theme_boost_union/scss', 'action' => 'clear'],
            ['name' => 'theme_boost_union/scss', 'action' => 'reset', 'courseoverride' => false],
        ] as $change) {
            try {
                configure::execute($this->patch([$change]));
                $this->fail('Invalid action must fail before changing settings.');
            } catch (\moodle_exception $exception) {
                $this->assertContains($exception->errorcode, ['invalidpatch', 'invalidsetting']);
            }
        }

    }

    public function test_callback_failure_is_explicit_and_does_not_skip_other_saved_settings(): void {
        global $CFG;
        require_once($CFG->libdir . '/adminlib.php');
        set_config('scss', '.committed {}', 'theme_boost_union');
        $failed = new class('theme_boost_union/scss', 'SCSS', '', '') extends \admin_setting_configtext {
            public function post_write_settings($original) {
                throw new \RuntimeException('Deliberate callback failure');
            }
        };
        $continued = new class('theme_boost_union/scsspre', 'SCSS pre', '', '') extends \admin_setting_configtext {
            public bool $called = false;
            public function post_write_settings($original) {
                $this->called = true;
                return true;
            }
        };
        $settings = ['theme_boost_union/scss' => ['setting' => $failed],
            'theme_boost_union/scsspre' => ['setting' => $continued]];
        $plan = ['theme_boost_union/scss' => ['before' => ''],
            'theme_boost_union/scsspre' => ['before' => '']];
        $method = new \ReflectionMethod(configuration::class, 'post_write_settings');
        try {
            $method->invokeArgs(null, [$settings, &$plan]);
            $this->fail('A failed post-commit callback must not report success.');
        } catch (\moodle_exception $exception) {
            $this->assertSame('callbackfailed', $exception->errorcode);
            $this->assertStringContainsString('Settings were saved', $exception->getMessage());
        }
        $this->assertTrue($continued->called);
        $this->assertSame('.committed {}', get_config('theme_boost_union', 'scss'));
        $this->assertSame('.committed {}', $plan['theme_boost_union/scss']['saved']);
    }
}
