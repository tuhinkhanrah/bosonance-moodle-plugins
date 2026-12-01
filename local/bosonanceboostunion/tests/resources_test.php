<?php
namespace local_bosonanceboostunion;

defined('MOODLE_INTERNAL') || die();

use local_bosonanceboostunion\external\get_resources;
use local_bosonanceboostunion\external\manage_resource;

class resources_test extends \advanced_testcase {
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config('enablewrites', 1, 'local_bosonanceboostunion');
    }

    private function payload(string $resource, string $action, int $id = 0, array $fields = []): string {
        return catalog::encode(['resource' => $resource, 'action' => $action, 'id' => $id, 'fields' => (object)$fields]);
    }

    private function apply(string $payload): array {
        $preview = manage_resource::execute($payload);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $preview['planhash']);
        return manage_resource::execute($payload, false, $preview['planhash'], true);
    }

    public function test_resource_inventory_contract_and_paging(): void {
        $inventory = \core_external\external_api::clean_returnvalue(
            get_resources::execute_returns(), get_resources::execute('menus', 0, 10)
        );
        $decoded = json_decode($inventory['json'], true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('menus', $decoded['resource']);
        $this->assertLessThanOrEqual($decoded['total'], count($decoded['items']));
        $this->assertContains('set_visible', $decoded['schema']['operations']);
        $this->assertArrayHasKey('location', $decoded['schema']['fields']);
        $this->assertSame([], json_decode(get_resources::execute('menus', 100, 10)['json'], true)['items']);
    }

    public function test_native_menu_create_update_and_preserve_omitted_fields(): void {
        $locations = \theme_boost_union\smartmenu::get_locations();
        $location = array_key_first($locations);
        $created = $this->apply($this->payload('menus', 'create', 0, [
            'title' => 'Resource manager test',
            'description' => ['text' => 'Description', 'format' => FORMAT_HTML],
            'location' => [$location],
            'cssclass' => 'kept-class',
        ]));
        $data = json_decode($created['changesjson'], true, 512, JSON_THROW_ON_ERROR);
        $id = (int)$data['id'];
        $this->assertGreaterThan(0, $id);
        $this->assertSame('Resource manager test', $data['after']['title']);
        $this->assertSame('Resource manager test', $data['saved']['title']);

        $this->apply($this->payload('menus', 'update', $id, ['title' => 'Updated title']));
        $record = \theme_boost_union\smartmenu::get_menu($id);
        $this->assertSame('Updated title', $record->title);
        $this->assertSame('kept-class', $record->cssclass);
        $this->apply($this->payload('menus', 'set_visible', $id, ['visible' => 0]));
        $this->assertSame('0', (string)\theme_boost_union\smartmenu::get_menu($id)->visible);
        $this->apply($this->payload('menus', 'delete', $id));
        $this->assertFalse($GLOBALS['DB']->record_exists('theme_boost_union_menus', ['id' => $id]));
    }

    public function test_preview_is_read_only_and_bound_to_current_resource_state(): void {
        $locations = \theme_boost_union\smartmenu::get_locations();
        $created = $this->apply($this->payload('menus', 'create', 0, [
            'title' => 'Stale plan test',
            'description' => ['text' => '', 'format' => FORMAT_HTML],
            'location' => [array_key_first($locations)],
        ]));
        $id = (int)json_decode($created['changesjson'], true)['id'];
        $patch = $this->payload('menus', 'update', $id, ['title' => 'Preview title']);
        $preview = manage_resource::execute($patch);
        $this->assertTrue($preview['dryrun']);
        $this->assertSame('Stale plan test', \theme_boost_union\smartmenu::get_menu($id)->title);
        $GLOBALS['DB']->set_field('theme_boost_union_menus', 'cssclass', 'external-change', ['id' => $id]);
        try {
            manage_resource::execute($patch, false, $preview['planhash'], true);
            $this->fail('A resource change must invalidate a preview hash.');
        } catch (\moodle_exception $exception) {
            $this->assertSame('staleplan', $exception->errorcode);
        }
    }

    public function test_native_menuitem_crud_and_visibility_use_the_parent_menu(): void {
        $locations = \theme_boost_union\smartmenu::get_locations();
        $menu = $this->apply($this->payload('menus', 'create', 0, [
            'title' => 'Menu item parent',
            'description' => ['text' => '', 'format' => FORMAT_HTML],
            'location' => [array_key_first($locations)],
        ]));
        $menuid = (int)json_decode($menu['changesjson'], true)['id'];
        $created = $this->apply($this->payload('menuitems', 'create', 0, [
            'menu' => $menuid,
            'type' => \theme_boost_union\smartmenu_item::TYPESTATIC,
            'title' => 'Resource link',
            'url' => 'https://example.test/',
        ]));
        $createddata = json_decode($created['changesjson'], true);
        $itemid = (int)$createddata['id'];
        $this->assertSame('Resource link', $createddata['after']['title']);
        $this->assertSame('Resource link', $createddata['saved']['title']);
        $item = $GLOBALS['DB']->get_record('theme_boost_union_menuitems', ['id' => $itemid], '*', MUST_EXIST);
        $this->assertSame($menuid, (int)$item->menu);
        $this->assertSame('https://example.test/', $item->url);

        $this->apply($this->payload('menuitems', 'update', $itemid, ['title' => 'Updated link']));
        $this->assertSame('Updated link', $GLOBALS['DB']->get_field('theme_boost_union_menuitems', 'title',
            ['id' => $itemid]));
        $this->apply($this->payload('menuitems', 'set_visible', $itemid, ['visible' => false]));
        $this->assertSame('0', (string)$GLOBALS['DB']->get_field('theme_boost_union_menuitems', 'visible',
            ['id' => $itemid]));
        $this->apply($this->payload('menuitems', 'delete', $itemid));
        $this->assertFalse($GLOBALS['DB']->record_exists('theme_boost_union_menuitems', ['id' => $itemid]));
    }

    public function test_menu_item_ordering_and_reparenting_preserve_sibling_order(): void {
        global $DB;
        $menus = [];
        foreach (['First parent', 'Second parent'] as $title) {
            $created = $this->apply($this->payload('menus', 'create', 0, ['title' => $title, 'location' => [1]]));
            $menus[] = (int)json_decode($created['changesjson'], true)['id'];
        }
        $this->apply($this->payload('menus', 'move_up', $menus[1]));
        $this->assertSame(1, (int)$DB->get_field('theme_boost_union_menus', 'sortorder', ['id' => $menus[1]]));
        $this->apply($this->payload('menus', 'move_down', $menus[1]));
        $this->assertSame(2, (int)$DB->get_field('theme_boost_union_menus', 'sortorder', ['id' => $menus[1]]));
        $items = [];
        foreach ([$menus[0], $menus[0], $menus[1]] as $index => $menu) {
            $created = $this->apply($this->payload('menuitems', 'create', 0, [
                'menu' => $menu, 'title' => 'Link ' . $index, 'url' => 'https://example.test/',
            ]));
            $items[] = (int)json_decode($created['changesjson'], true)['id'];
        }
        $this->apply($this->payload('menuitems', 'move_up', $items[1]));
        $this->assertSame(1, (int)$DB->get_field('theme_boost_union_menuitems', 'sortorder', ['id' => $items[1]]));
        $this->apply($this->payload('menuitems', 'move_down', $items[1]));
        $this->assertSame(2, (int)$DB->get_field('theme_boost_union_menuitems', 'sortorder', ['id' => $items[1]]));
        $this->apply($this->payload('menuitems', 'update', $items[0], ['menu' => $menus[1], 'sortorder' => 1]));
        $this->assertSame([$items[1] => 1], array_map('intval',
            $DB->get_records_menu('theme_boost_union_menuitems', ['menu' => $menus[0]], 'sortorder', 'id,sortorder')));
        $this->assertSame([$items[0] => 1, $items[2] => 2], array_map('intval',
            $DB->get_records_menu('theme_boost_union_menuitems', ['menu' => $menus[1]], 'sortorder', 'id,sortorder')));
    }

    public function test_flavour_assignments_and_omitted_fields_are_preserved(): void {
        $category = $this->getDataGenerator()->create_category();
        $created = $this->apply($this->payload('flavours', 'create', 0, [
            'title' => 'Resource flavour',
            'description' => 'Native flavour description',
            'description_format' => FORMAT_HTML,
            'look_rawscss' => 'body { color: red; }',
            'applytocategories' => 1,
            'applytocategories_ids' => [$category->id],
        ]));
        $id = (int)json_decode($created['changesjson'], true)['id'];
        $this->apply($this->payload('flavours', 'update', $id, ['title' => 'Updated flavour']));
        $record = $GLOBALS['DB']->get_record('theme_boost_union_flavours', ['id' => $id], '*', MUST_EXIST);
        $this->assertSame('Updated flavour', $record->title);
        $this->assertSame('body { color: red; }', $record->look_rawscss);
        $this->assertSame([(string)$category->id], json_decode($record->applytocategories_ids, true));
        $this->apply($this->payload('flavours', 'delete', $id));
        $this->assertFalse($GLOBALS['DB']->record_exists('theme_boost_union_flavours', ['id' => $id]));
    }

    public function test_flavour_image_lifecycle_and_draft_hash(): void {
        global $USER, $DB;
        $area = 'flavours_look_logo';
        $draftid = file_get_unused_draft_itemid();
        $fs = get_file_storage();
        $draftrecord = ['contextid' => \context_user::instance($USER->id)->id, 'component' => 'user',
            'filearea' => 'draft', 'itemid' => $draftid, 'filepath' => '/', 'filename' => 'logo.png'];
        $image = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII=');
        $draft = $fs->create_file_from_string($draftrecord, $image);
        $patch = $this->payload('flavours', 'create', 0, [
            'title' => 'Image flavour', 'description_format' => FORMAT_HTML, $area => $draftid,
        ]);
        $preview = manage_resource::execute($patch);
        $draft->delete();
        $image .= 'changed';
        $fs->create_file_from_string($draftrecord, $image);
        try {
            manage_resource::execute($patch, false, $preview['planhash'], true);
            $this->fail('A changed flavour image draft must invalidate the preview.');
        } catch (\moodle_exception $exception) {
            $this->assertSame('staleplan', $exception->errorcode);
        }
        $created = json_decode($this->apply($patch)['changesjson'], true);
        $id = (int)$created['id'];
        $this->assertSame('logo.png', $DB->get_field('theme_boost_union_flavours', 'look_logo', ['id' => $id]));
        $inventory = json_decode(get_resources::execute('flavours')['json'], true);
        $item = array_values(array_filter($inventory['items'], static fn($row) => (int)$row['id'] === $id))[0];
        $this->assertSame(hash('sha256', $image), $item['files'][$area][0]['hash']);
        $this->assertSame($item['files'][$area], $created['saved']['files'][$area]);

        $clear = catalog::encode(['resource' => 'flavours', 'action' => 'update', 'id' => $id,
            'fields' => (object)['title' => 'Cleared image'], 'clearfiles' => [$area]]);
        $this->apply($clear);
        $this->assertNull($DB->get_field('theme_boost_union_flavours', 'look_logo', ['id' => $id]));
        $this->assertEmpty($fs->get_area_files(\context_system::instance()->id, 'theme_boost_union', $area, $id,
            'filename', false));

        $this->apply($this->payload('flavours', 'update', $id, [$area => $draftid]));
        $this->assertNotEmpty($fs->get_area_files(\context_system::instance()->id, 'theme_boost_union', $area, $id,
            'filename', false));
        $this->apply($this->payload('flavours', 'delete', $id));
        $this->assertFalse($DB->record_exists('theme_boost_union_flavours', ['id' => $id]));
        $this->assertEmpty($fs->get_area_files(\context_system::instance()->id, 'theme_boost_union', $area, $id,
            'filename', false));
    }

    public function test_flavour_delete_compacts_order_and_new_items_can_move(): void {
        global $DB;
        $ids = [];
        foreach (['First', 'Middle', 'Last'] as $title) {
            $created = $this->apply($this->payload('flavours', 'create', 0, ['title' => $title]));
            $ids[] = (int)json_decode($created['changesjson'], true)['id'];
        }
        $this->apply($this->payload('flavours', 'delete', $ids[1]));
        $records = array_values($DB->get_records('theme_boost_union_flavours', [], 'sort ASC, id ASC', 'id, sort'));
        $this->assertSame(range(1, count($records)), array_map(static fn($record) => (int)$record->sort, $records));
        $new = $this->apply($this->payload('flavours', 'create', 0, ['title' => 'New last']));
        $newid = (int)json_decode($new['changesjson'], true)['id'];
        $this->apply($this->payload('flavours', 'move_up', $newid));
        $this->assertSame((int)$DB->get_field('theme_boost_union_flavours', 'sort', ['id' => $ids[2]]) - 1,
            (int)$DB->get_field('theme_boost_union_flavours', 'sort', ['id' => $newid]));
    }

    public function test_autofix_preview_binds_core_and_plugin_configuration(): void {
        set_config('auth_instructions', 'First non-empty instruction');
        \theme_boost_union\recommendation\check\coreauthinstructions::reset_cache();
        $payload = catalog::encode(['resource' => 'recommendations', 'action' => 'autofix', 'id' => 0,
            'fields' => (object)['id' => 'coreauthinstructions'], 'confirm' => true]);
        $preview = manage_resource::execute($payload);
        set_config('auth_instructions', 'Second non-empty instruction');
        try {
            manage_resource::execute($payload, false, $preview['planhash'], true);
            $this->fail('A core configuration change must invalidate the autofix preview.');
        } catch (\moodle_exception $exception) {
            $this->assertSame('staleplan', $exception->errorcode);
        }
        $preview = manage_resource::execute($payload);
        set_config('resource_autofix_test', 'changed', 'local_bosonanceboostunion');
        try {
            manage_resource::execute($payload, false, $preview['planhash'], true);
            $this->fail('A plugin configuration change must invalidate the autofix preview.');
        } catch (\moodle_exception $exception) {
            $this->assertSame('staleplan', $exception->errorcode);
        }
        $this->assertSame('Second non-empty instruction', get_config('core', 'auth_instructions'));
        $applied = json_decode($this->apply($payload)['changesjson'], true);
        $this->assertSame('', get_config('core', 'auth_instructions'));
        $this->assertSame('coreauthinstructions', $applied['saved']['id']);
        $this->assertSame(\theme_boost_union\recommendation\recommendation::OK, $applied['saved']['status']);
        \theme_boost_union\recommendation\check\coreauthinstructions::reset_cache();
    }

    public function test_unknown_resource_fields_and_unconfirmed_autofix_are_rejected(): void {
        $locations = \theme_boost_union\smartmenu::get_locations();
        $created = $this->apply($this->payload('menus', 'create', 0, [
            'title' => 'Unknown field test',
            'description' => ['text' => '', 'format' => FORMAT_HTML],
            'location' => [array_key_first($locations)],
        ]));
        $id = (int)json_decode($created['changesjson'], true)['id'];
        try {
            manage_resource::execute($this->payload('menus', 'update', $id, ['unexpected' => 'value']));
            $this->fail('Out-of-scope fields must be rejected.');
        } catch (\moodle_exception $exception) {
            $this->assertSame('invalidparameter', $exception->errorcode);
        }

        try {
            manage_resource::execute(catalog::encode([
                'resource' => 'recommendations', 'action' => 'autofix', 'id' => 0,
                'fields' => ['id' => 'coreauthinstructions'],
            ]));
            $this->fail('Autofix must require explicit confirmation.');
        } catch (\moodle_exception $exception) {
            $this->assertSame('invalidparameter', $exception->errorcode);
        }
    }

    public function test_uploaded_snippet_uses_owned_draft_and_stale_content_hash(): void {
        global $USER;
        $draftid = file_get_unused_draft_itemid();
        $draftcontext = \context_user::instance($USER->id);
        $fs = get_file_storage();
        $filerecord = [
            'contextid' => $draftcontext->id, 'component' => 'user', 'filearea' => 'draft',
            'itemid' => $draftid, 'filepath' => '/', 'filename' => 'resource_test.scss',
        ];
        $content = "/*\nSnippet Title: Resource test\n*/\nbody { color: red; }\n";
        $draft = $fs->create_file_from_string($filerecord, $content);
        $patch = $this->payload('snippets', 'create', 0, ['file' => $draftid]);
        $preview = manage_resource::execute($patch);
        $draft->delete();
        $draft = $fs->create_file_from_string($filerecord, $content . "body { display: block; }\n");
        try {
            manage_resource::execute($patch, false, $preview['planhash'], true);
            $this->fail('Changed draft file content must invalidate a preview.');
        } catch (\moodle_exception $exception) {
            $this->assertSame('staleplan', $exception->errorcode);
        }

        $created = $this->apply($patch);
        $id = (int)json_decode($created['changesjson'], true)['id'];
        $snippet = $GLOBALS['DB']->get_record('theme_boost_union_snippets', ['id' => $id], '*', MUST_EXIST);
        $this->assertSame('resource_test.scss', $snippet->name);
        $draft->delete();
        $updatedcontent = "/*\nSnippet Title: Updated resource test\n*/\nbody { color: blue; }\n";
        $fs->create_file_from_string($filerecord, $updatedcontent);
        $updated = json_decode($this->apply($this->payload('snippets', 'update', $id, ['file' => $draftid]))['changesjson'],
            true);
        $this->assertSame(hash('sha256', $updatedcontent), $updated['saved']['filehash']);
        $this->assertSame('Updated resource test', $updated['saved']['metadata']['title']);
        $stored = $fs->get_file(\context_system::instance()->id, 'theme_boost_union', 'uploadedsnippets', 0,
            '/', 'resource_test.scss');
        $this->assertSame($updatedcontent, $stored->get_content());
        $this->apply($this->payload('snippets', 'set_visible', $id, ['visible' => false]));
        $this->assertSame('0', (string)$GLOBALS['DB']->get_field('theme_boost_union_snippets', 'enabled', ['id' => $id]));
        $this->apply($this->payload('snippets', 'delete', $id));
        $this->assertFalse($GLOBALS['DB']->record_exists('theme_boost_union_snippets', ['id' => $id]));
        $this->assertFalse($fs->get_file(\context_system::instance()->id, 'theme_boost_union', 'uploadedsnippets', 0,
            '/', 'resource_test.scss'));
    }

    public function test_portable_builtin_snippet_metadata_and_inventory(): void {
        global $DB;
        $name = 'tertiary_navigation_button.scss';
        $source = \theme_boost_union\snippets::SOURCE_BUILTIN;
        $portable = new \ReflectionMethod(resources::class, 'portable_builtin_snippet_meta');
        $meta = $portable->invoke(null, $name);
        $this->assertNotEmpty($meta->title);
        $this->assertStringContainsString('tertiary_navigation_button.png', $meta->image->out(false));
        $this->assertNull($portable->invoke(null, 'missing-resource-test.scss'));
        if (defined('GLOB_BRACE')) {
            $this->assertEquals(\theme_boost_union\snippets::get_snippet_meta($name, $source), $meta);
        }

        $record = $DB->get_record('theme_boost_union_snippets', ['name' => $name, 'source' => $source]);
        if (!$record) {
            $id = $DB->insert_record('theme_boost_union_snippets', (object)[
                'name' => $name, 'source' => $source, 'enabled' => 0,
                'sortorder' => $DB->count_records('theme_boost_union_snippets') + 1,
            ]);
            $record = $DB->get_record('theme_boost_union_snippets', ['id' => $id], '*', MUST_EXIST);
        }
        $inventory = json_decode(get_resources::execute('snippets')['json'], true);
        $items = array_values(array_filter($inventory['items'], static fn($item) => (int)$item['id'] === (int)$record->id));
        $this->assertCount(1, $items);
        $this->assertSame($meta->title, $items[0]['metadata']['title']);
        $applied = $this->apply($this->payload('snippets', 'set_visible', (int)$record->id,
            ['visible' => !(bool)$record->enabled]));
        $this->assertSame($meta->title, json_decode($applied['changesjson'], true)['saved']['metadata']['title']);
    }

    public function test_recommendation_mute_uses_native_manager(): void {
        $recommendations = \theme_boost_union\recommendation\manager::get_recommendations();
        $this->assertNotEmpty($recommendations);
        $id = reset($recommendations)->get_id();
        $mute = catalog::encode([
            'resource' => 'recommendations', 'action' => 'mute', 'id' => 0, 'fields' => ['id' => $id],
        ]);
        $unmute = catalog::encode([
            'resource' => 'recommendations', 'action' => 'unmute', 'id' => 0, 'fields' => ['id' => $id],
        ]);
        $this->apply($mute);
        $this->assertTrue(\theme_boost_union\recommendation\manager::is_recommendation_muted($id));
        $this->apply($unmute);
        $this->assertFalse(\theme_boost_union\recommendation\manager::is_recommendation_muted($id));
    }
}
