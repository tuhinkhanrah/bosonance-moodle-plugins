<?php
namespace local_bosonanceboostunion;

defined('MOODLE_INTERNAL') || die();

/**
 * Safe, previewable resource operations backed by Boost Union's native APIs.
 */
class resources {
    private const RESOURCE_NAMES = ['menus', 'menuitems', 'flavours', 'snippets', 'recommendations'];
    private const FLAVOUR_FILES = [
        'flavours_look_logo' => 'look_logo',
        'flavours_look_logocompact' => 'look_logocompact',
        'flavours_look_favicon' => 'look_favicon',
        'flavours_look_backgroundimage' => 'look_backgroundimage',
    ];

    /**
     * Return a page of native resources and a description of their supported API.
     *
     * @param string $resource
     * @param int $offset
     * @param int $limit
     * @return array
     */
    public static function get(string $resource, int $offset = 0, int $limit = 100): array {
        access::require_admin();
        self::ensure_native();
        self::validate_resource($resource);
        if ($offset < 0 || $limit < 1 || $limit > 200) {
            self::invalid('offset must be non-negative and limit must be between 1 and 200.');
        }

        $all = self::inventory($resource);
        return [
            'resource' => $resource,
            'total' => count($all),
            'items' => array_values(array_slice($all, $offset, $limit)),
            'schema' => self::schema($resource),
        ];
    }

    /**
     * Preview or apply one resource operation. The caller must pass the hash returned by preview on apply.
     *
     * @param string $payload
     * @param bool $dryrun
     * @param string $expectedhash
     * @param bool $backupconfirmed
     * @return array
     */
    public static function manage(string $payload, bool $dryrun = true, string $expectedhash = '',
            bool $backupconfirmed = false): array {
        global $CFG, $DB, $USER;

        access::require_admin();
        self::ensure_native();
        $request = self::parse($payload);
        if (!$dryrun) {
            access::require_writes($backupconfirmed);
        }
        $lock = \core\lock\lock_config::get_lock_factory('local_bosonanceboostunion')->get_lock('settings', 10);
        if (!$lock) {
            throw new \moodle_exception('lockfailed', 'local_bosonanceboostunion');
        }
        try {
            $plan = self::plan($request);
            $state = self::state($request);
            $hash = hash('sha256', catalog::encode([
                'wwwroot' => $CFG->wwwroot,
                'actor' => (int)$USER->id,
                'request' => $request,
                'plan' => $plan,
                'themeversion' => (int)get_config('theme_boost_union', 'version'),
                'managerversion' => (int)get_config('local_bosonanceboostunion', 'version'),
                'state' => $state,
            ]));
            $result = ['dryrun' => $dryrun, 'planhash' => $hash, 'changesjson' => catalog::encode($plan)];
            if ($dryrun) {
                return $result;
            }
            if (!preg_match('/^[a-f0-9]{64}$/D', $expectedhash) || !hash_equals($hash, $expectedhash)) {
                throw new \moodle_exception('staleplan', 'local_bosonanceboostunion');
            }

            $transaction = $DB->start_delegated_transaction();
            try {
                $savedid = self::apply($request, $plan);
                \local_bosonanceboostunion\event\settings_changed::create([
                    'context' => \context_system::instance(),
                    'other' => ['settings' => [$request['resource'] . ':' . $request['action'] . ':' .
                        ($request['resource'] === 'recommendations' ? $request['fields']['id'] : $savedid)]],
                ])->trigger();
                $transaction->allow_commit();
            } catch (\Throwable $exception) {
                $transaction->rollback($exception);
            }

            try {
                self::after_commit($request, $savedid, $plan);
            } catch (\Throwable $exception) {
                $resourceid = $request['resource'] === 'recommendations'
                    ? $request['fields']['id'] : $savedid;
                throw new \moodle_exception('callbackfailed', 'local_bosonanceboostunion', '',
                    'Resource saved (id ' . $resourceid . '); a cache callback failed.',
                    $exception->getMessage());
            }
            $plan['saved'] = self::saved_record($request, $savedid);
            $plan['id'] = $request['resource'] === 'recommendations' ? $request['fields']['id'] : $savedid;
            $result['changesjson'] = catalog::encode($plan);
            return $result;
        } finally {
            $lock->release();
        }
    }

    private static function ensure_native(): void {
        global $CFG;
        if ((int)get_config('theme_boost_union', 'version') < 2026100504) {
            throw new \moodle_exception('thememissing', 'local_bosonanceboostunion');
        }
        require_once($CFG->libdir . '/adminlib.php');
        require_once($CFG->libdir . '/filelib.php');
        require_once($CFG->dirroot . '/cohort/lib.php');
        require_once($CFG->dirroot . '/theme/boost_union/lib.php');
        require_once($CFG->dirroot . '/theme/boost_union/locallib.php');
        require_once($CFG->dirroot . '/theme/boost_union/flavours/flavourslib.php');
    }

    private static function validate_resource(string $resource): void {
        if (!in_array($resource, self::RESOURCE_NAMES, true)) {
            self::invalid('Unknown resource family.');
        }
    }

    private static function parse(string $payload): array {
        if (strlen($payload) > 1048576) {
            self::invalid('Payload exceeds 1 MiB.');
        }
        try {
            $data = json_decode($payload, false, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            self::invalid('Malformed JSON.');
        }
        if (!is_object($data)) {
            self::invalid('Expected a JSON object.');
        }
        $request = (array)$data;
        $hasconfirm = array_key_exists('confirm', $request);
        $hasclearfiles = array_key_exists('clearfiles', $request);
        if (array_diff(array_keys($request), ['resource', 'action', 'id', 'fields', 'confirm', 'clearfiles'])
                || !isset($request['resource'], $request['action'], $request['id'])
                || !is_string($request['resource']) || !is_string($request['action'])
                || !is_int($request['id']) || $request['id'] < 0
                || (array_key_exists('fields', $request) && !is_object($request['fields']))
                || (isset($request['confirm']) && !is_bool($request['confirm']))) {
            self::invalid('Expected resource, action, non-negative integer id, optional object fields and boolean confirm.');
        }
        $request['fields'] = isset($request['fields']) ? self::object_to_array($request['fields']) : [];
        $request['confirm'] = $request['confirm'] ?? false;
        $request['clearfiles'] = $request['clearfiles'] ?? [];
        if (!is_array($request['clearfiles']) || !array_is_list($request['clearfiles'])) {
            self::invalid('clearfiles must be a list of native flavour file field names.');
        }
        foreach ($request['clearfiles'] as $filefield) {
            if (!is_string($filefield) || !isset(self::FLAVOUR_FILES[$filefield])) {
                self::invalid('clearfiles contains an unknown native flavour file field.');
            }
            if (array_key_exists($filefield, $request['fields'])) {
                self::invalid('A flavour file cannot be uploaded and cleared in the same operation.');
            }
        }
        self::validate_resource($request['resource']);
        if ($request['resource'] === 'recommendations') {
            if (!in_array($request['action'], ['mute', 'unmute', 'autofix'], true)
                    || $request['id'] !== 0 || !isset($request['fields']['id'])
                    || !is_string($request['fields']['id']) || count($request['fields']) !== 1
                    || $hasclearfiles) {
                self::invalid('Recommendation actions require fields.id and id=0; actions are mute, unmute or autofix.');
            }
            if (($request['action'] === 'autofix') !== $request['confirm']) {
                self::invalid('Autofix requires confirm=true; confirm is not accepted for other actions.');
            }
            return $request;
        }
        if ($hasconfirm) {
            self::invalid('confirm is reserved for recommendation autofix.');
        }
        if (count($request['clearfiles']) !== count(array_unique($request['clearfiles']))) {
            self::invalid('clearfiles cannot contain duplicate fields.');
        }
        if ($hasclearfiles && ($request['resource'] !== 'flavours' || $request['action'] !== 'update')) {
            self::invalid('clearfiles is supported only when updating a flavour.');
        }
        $actions = ['create', 'update', 'delete', 'move_up', 'move_down', 'set_visible'];
        $allowed = [
            'menus' => $actions,
            'menuitems' => $actions,
            'flavours' => ['create', 'update', 'delete', 'move_up', 'move_down'],
            'snippets' => ['create', 'update', 'delete', 'move_up', 'move_down', 'set_visible'],
        ];
        if (!in_array($request['action'], $allowed[$request['resource']], true)) {
            self::invalid('Unsupported resource action.');
        }
        if ($request['action'] === 'create') {
            if ($request['id'] !== 0 || in_array($request['resource'], ['menus', 'menuitems', 'flavours'], true)
                    && !$request['fields']) {
                self::invalid('create requires id=0 and fields.');
            }
        } else if ($request['id'] < 1) {
            self::invalid('This action requires an existing id.');
        }
        if (in_array($request['action'], ['delete', 'move_up', 'move_down'], true) && $request['fields']) {
            self::invalid('This action does not accept fields.');
        }
        return $request;
    }

    private static function schema(string $resource): array {
        $operations = [
            'menus' => ['create', 'update', 'delete', 'move_up', 'move_down', 'set_visible'],
            'menuitems' => ['create', 'update', 'delete', 'move_up', 'move_down', 'set_visible'],
            'flavours' => ['create', 'update', 'delete', 'move_up', 'move_down'],
            'snippets' => ['create', 'update', 'delete', 'move_up', 'move_down', 'set_visible'],
            'recommendations' => ['mute', 'unmute', 'autofix'],
        ];
        return [
            'operations' => $operations[$resource],
            'fields' => [
                'menus' => self::menu_fields(),
                'menuitems' => self::menuitem_fields(),
                'flavours' => self::flavour_fields(),
                    'snippets' => ['file' => 'owned draft item id (one SCSS and optional matching image)', 'enabled' => '0|1',
                        'visible' => '0|1 for set_visible', 'sortorder' => 'positive integer'],
                'recommendations' => ['id' => 'native recommendation id'],
            ][$resource],
        ];
    }

    private static function inventory(string $resource): array {
        global $DB;
        switch ($resource) {
            case 'menus':
                $items = \theme_boost_union\smartmenu::get_menus();
                return array_map([self::class, 'decode_menu'], array_values($items ?: []));
            case 'menuitems':
                $records = $DB->get_records('theme_boost_union_menuitems', [], 'menu ASC, sortorder ASC');
                return array_map([self::class, 'decode_item'], array_values($records));
            case 'flavours':
                $records = $DB->get_records('theme_boost_union_flavours', [], 'sort ASC');
                return array_map([self::class, 'flavour_view'], array_values($records));
            case 'snippets':
                if (!\theme_boost_union\snippets::table_exists()) {
                    return [];
                }
                $records = $DB->get_records('theme_boost_union_snippets', [], 'sortorder ASC');
                $items = [];
                foreach ($records as $record) {
                    $item = (array)$record;
                    $meta = self::snippet_meta($record->name, $record->source);
                    $item['metadata'] = $meta ? (array)$meta : null;
                    $item['filehash'] = self::snippet_hash($record->name, $record->source);
                    $items[] = $item;
                }
                return $items;
            case 'recommendations':
                $items = [];
                foreach (\theme_boost_union\recommendation\manager::get_recommendations() as $recommendation) {
                    $id = $recommendation->get_id();
                    $items[] = self::recommendation_view($recommendation, $id);
                }
                return $items;
        }
        return [];
    }

    private static function plan(array $request): array {
        global $DB;
        $resource = $request['resource'];
        $action = $request['action'];
        $id = $request['id'];
        $fields = $request['fields'];
        if ($resource === 'recommendations') {
            $recommendation = self::get_recommendation($fields['id']);
            if ($action === 'autofix' && (!$recommendation->supports_autofix()
                    || !\theme_boost_union\recommendation\manager::recommendation_needs_attention($recommendation))) {
                self::invalid('This recommendation has no currently applicable native autofix.');
            }
            $before = self::recommendation_view($recommendation, $fields['id']);
            $after = $before;
            if ($action === 'mute') {
                $after['muted'] = true;
                $after['effectivestatus'] = 'muted';
            } else if ($action === 'unmute') {
                $after['muted'] = false;
                $after['effectivestatus'] = $recommendation->get_status();
            } else {
                $after['autofix'] = 'explicitly confirmed single operation';
            }
            return ['resource' => $resource, 'action' => $action, 'before' => $before, 'after' => $after];
        }

        $before = null;
        $after = null;
        if ($id > 0) {
            $before = self::record($resource, $id);
        }
        switch ($resource) {
            case 'menus':
                $after = self::prepare_menu($action, $id, $fields, $before);
                break;
            case 'menuitems':
                $after = self::prepare_item($action, $id, $fields, $before);
                break;
            case 'flavours':
                $after = self::prepare_flavour($action, $id, $fields, $before);
                foreach ($request['clearfiles'] as $filefield) {
                    $dbfield = self::FLAVOUR_FILES[$filefield];
                    $after[$dbfield] = null;
                    $after['files'][$filefield] = [];
                }
                break;
            case 'snippets':
                $after = self::prepare_snippet($action, $id, $fields, $before);
                break;
        }
        return ['resource' => $resource, 'action' => $action, 'before' => $before, 'after' => $after];
    }

    private static function record(string $resource, int $id) {
        global $DB;
        $tables = [
            'menus' => 'theme_boost_union_menus',
            'menuitems' => 'theme_boost_union_menuitems',
            'flavours' => 'theme_boost_union_flavours',
            'snippets' => 'theme_boost_union_snippets',
        ];
        $record = $DB->get_record($tables[$resource], ['id' => $id]);
        if (!$record) {
            self::invalid('Resource id does not exist in this family.');
        }
        if ($resource === 'menus') {
            return self::decode_menu($record);
        } else if ($resource === 'menuitems') {
            return self::decode_item($record);
        } else if ($resource === 'flavours') {
            return self::flavour_view($record);
        } else if ($resource === 'snippets') {
            $view = (array)$record;
            $view['metadata'] = self::snippet_meta($record->name, $record->source);
            $view['filehash'] = self::snippet_hash($record->name, $record->source);
            return $view;
        }
        return null;
    }

    private static function prepare_menu(string $action, int $id, array $fields, $before): ?array {
        global $DB;
        if ($action === 'delete' || $action === 'move_up' || $action === 'move_down') {
            return null;
        }
        if ($action === 'set_visible') {
            self::only_fields($fields, ['visible']);
            if (!array_key_exists('visible', $fields)) {
                self::invalid('set_visible requires fields.visible.');
            }
            $fields = ['visible' => self::boolean_value($fields['visible'], 'visible')];
        } else {
            self::only_fields($fields, array_keys(self::menu_fields()));
        }
        $current = $before ? self::menu_form_values($before) : self::menu_defaults();
        $after = self::merge_fields($current, $fields);
        self::validate_menu($after);
        $after['id'] = $id;
        if (!$before) {
            $after['sortorder'] = (int)$DB->get_field_sql('SELECT MAX(sortorder) FROM {theme_boost_union_menus}') + 1;
            $after['visible'] = $after['visible'] ?? 1;
        }
        return $after;
    }

    private static function prepare_item(string $action, int $id, array $fields, $before): ?array {
        global $DB;
        if ($action === 'delete' || $action === 'move_up' || $action === 'move_down') {
            return null;
        }
        if ($action === 'set_visible') {
            self::only_fields($fields, ['visible']);
            if (!array_key_exists('visible', $fields)) {
                self::invalid('set_visible requires fields.visible.');
            }
            $fields = ['visible' => self::boolean_value($fields['visible'], 'visible')];
        } else {
            self::only_fields($fields, array_keys(self::menuitem_fields()));
        }
        $current = $before ? self::item_form_values($before) : self::menuitem_defaults();
        $after = self::merge_fields($current, $fields);
        self::validate_item($after);
        $after['id'] = $id;
        $count = $DB->count_records('theme_boost_union_menuitems', ['menu' => $after['menu']]);
        $maxorder = ($before && (int)$before['menu'] === (int)$after['menu']) ? $count : $count + 1;
        if (!$before || (int)$before['menu'] !== (int)$after['menu']) {
            $after['sortorder'] = array_key_exists('sortorder', $fields) ? $after['sortorder'] : $maxorder;
        }
        if ($after['sortorder'] < 1 || $after['sortorder'] > $maxorder) {
            self::invalid('sortorder must be within the target menu item order.');
        }
        return $after;
    }

    private static function prepare_flavour(string $action, int $id, array $fields, $before): ?array {
        global $DB;
        if ($action === 'delete' || $action === 'move_up' || $action === 'move_down') {
            return null;
        }
        self::only_fields($fields, array_keys(self::flavour_fields()));
        $current = $before ? (array)$before : self::flavour_defaults();
        $after = self::merge_fields($current, $fields);
        self::validate_flavour($after, $fields);
        foreach (array_keys(self::FLAVOUR_FILES) as $filefield) {
            if (array_key_exists($filefield, $fields)) {
                $after['draftfiles'][$filefield] = self::draft_fingerprint(
                    self::owned_draft_files($fields[$filefield])
                );
            }
        }
        $after['id'] = $id;
        if (!$before) {
            $after['sort'] = (int)$DB->get_field_sql('SELECT MAX(sort) FROM {theme_boost_union_flavours}') + 1;
        }
        return $after;
    }

    private static function prepare_snippet(string $action, int $id, array $fields, $before): ?array {
        global $DB;
        if ($action === 'delete' || $action === 'move_up' || $action === 'move_down') {
            if ($action === 'delete' && $before['source'] === \theme_boost_union\snippets::SOURCE_BUILTIN) {
                self::invalid('Built-in snippets cannot be deleted or edited.');
            }
            return null;
        }
        if ($action === 'set_visible') {
            self::only_fields($fields, ['visible']);
            if (!array_key_exists('visible', $fields)) {
                self::invalid('set_visible requires fields.visible.');
            }
            $fields = ['enabled' => $fields['visible']];
        } else {
            self::only_fields($fields, ['file', 'enabled', 'sortorder']);
        }
        if ($before && $before['source'] === \theme_boost_union\snippets::SOURCE_BUILTIN && isset($fields['file'])) {
            self::invalid('Built-in snippet source files are read-only.');
        }
        if (!$before && !isset($fields['file'])) {
            self::invalid('Creating an uploaded snippet requires fields.file with one owned draft SCSS file.');
        }
        $after = $before ? (array)$before : [
            'id' => 0, 'name' => '', 'source' => \theme_boost_union\snippets::SOURCE_UPLOADED,
            'enabled' => 0, 'sortorder' => 0,
        ];
        if (isset($fields['enabled'])) {
            $after['enabled'] = self::boolean_value($fields['enabled'], 'enabled');
        }
        if (isset($fields['sortorder'])) {
            $after['sortorder'] = self::positive_int($fields['sortorder'], 'sortorder');
        }
        if (isset($fields['file'])) {
            $drafts = self::owned_draft_files($fields['file']);
            $scssdrafts = array_values(array_filter($drafts,
                static fn($draft) => str_ends_with(strtolower($draft['filename']), '.scss')));
            $previewdrafts = array_values(array_filter($drafts,
                static fn($draft) => !str_ends_with(strtolower($draft['filename']), '.scss')));
            if (count($scssdrafts) !== 1 || count($previewdrafts) > 1) {
                self::invalid('Snippet draft must contain exactly one .scss file and at most one matching preview image.');
            }
            $draft = $scssdrafts[0];
            $content = $draft['content'];
            if (!\theme_boost_union\snippets::get_snippet_meta_from_file_content($content)) {
                self::invalid('Snippet SCSS must contain valid Boost Union snippet metadata.');
            }
            $after['name'] = basename($draft['filename']);
            $after['draftfiles'] = self::draft_fingerprint($drafts);
            if ($previewdrafts) {
                $preview = $previewdrafts[0];
                $extension = strtolower(pathinfo($preview['filename'], PATHINFO_EXTENSION));
                if (!str_starts_with($preview['mimetype'], 'image/')
                        || !in_array($extension, \theme_boost_union\snippets::ALLOWED_PREVIEW_FILE_EXTENSIONS, true)
                        || pathinfo($preview['filename'], PATHINFO_FILENAME)
                            !== pathinfo($draft['filename'], PATHINFO_FILENAME)) {
                    self::invalid('Snippet preview must be an allowed image with the same basename as the SCSS file.');
                }
                $after['previewhash'] = hash('sha256', $preview['content']);
                $after['previewname'] = basename($preview['filename']);
            } else {
                $after['previewhash'] = null;
                $after['previewname'] = null;
            }
            if ($DB->record_exists_select('theme_boost_union_snippets',
                    'name = :name AND source = :source AND id <> :id',
                    ['name' => $after['name'], 'source' => \theme_boost_union\snippets::SOURCE_UPLOADED, 'id' => $id])) {
                self::invalid('An uploaded snippet with this filename already exists.');
            }
            $after['file'] = (int)$fields['file'];
            $after['filehash'] = hash('sha256', $content);
        }
        if (!$before) {
            $after['sortorder'] = $after['sortorder'] ?: ($DB->count_records('theme_boost_union_snippets') + 1);
        }
        $count = $DB->count_records('theme_boost_union_snippets');
        $maxorder = $before ? $count : $count + 1;
        if (array_key_exists('sortorder', $fields) && $after['sortorder'] > $maxorder) {
            self::invalid('sortorder must be within the current snippet order.');
        }
        return $after;
    }

    private static function apply(array $request, array &$plan): int {
        global $DB;
        $resource = $request['resource'];
        $action = $request['action'];
        $id = $request['id'];
        $fields = $request['fields'];
        if ($resource === 'recommendations') {
            $recommendation = self::get_recommendation($fields['id']);
            if ($action === 'mute' || $action === 'unmute') {
                if (!\theme_boost_union\recommendation\manager::set_recommendation_muted(
                        $fields['id'], $action === 'mute')) {
                    throw new \moodle_exception('writefailed', 'local_bosonanceboostunion', '', $fields['id']);
                }
            } else {
                if (!$recommendation->supports_autofix()
                        || !\theme_boost_union\recommendation\manager::recommendation_needs_attention($recommendation)) {
                    self::invalid('This recommendation has no currently applicable native autofix.');
                }
                $recommendation->autofix();
                $class = get_class($recommendation);
                $class::reset_cache();
            }
            return 0;
        }
        switch ($resource) {
            case 'menus':
                return self::apply_menu($action, $id, $plan['after']);
            case 'menuitems':
                return self::apply_item($action, $id, $plan['after']);
            case 'flavours':
                return self::apply_flavour($action, $id, $plan['after'], $fields, $request['clearfiles']);
            case 'snippets':
                return self::apply_snippet($action, $id, $plan['after'], $fields);
        }
        return 0;
    }

    private static function apply_menu(string $action, int $id, ?array $after): int {
        global $DB;
        if ($action === 'delete') {
            $native = \theme_boost_union\smartmenu::instance($id);
            if (!$native->delete_menu()) {
                self::write_failed('menus', $id);
            }
            return $id;
        }
        if ($action === 'move_up' || $action === 'move_down') {
            $native = \theme_boost_union\smartmenu::instance($id);
            $moved = $action === 'move_up' ? $native->move_upward() : $native->move_downward();
            if (!$moved) {
                self::write_failed('menus', $id);
            }
            return $id;
        }
        if ($action === 'set_visible') {
            $native = \theme_boost_union\smartmenu::instance($id);
            if (!$native->update_visible((bool)$after['visible'])) {
                self::write_failed('menus', $id);
            }
            return $id;
        }
        $data = self::menu_native_data($after);
        return \theme_boost_union\smartmenu::manage_instance((object)$data);
    }

    private static function apply_item(string $action, int $id, ?array $after): int {
        global $DB;
        if ($action === 'delete') {
            $native = \theme_boost_union\smartmenu_item::instance($id);
            if (!$native->delete_menuitem()) {
                self::write_failed('menuitems', $id);
            }
            return $id;
        }
        if ($action === 'move_up' || $action === 'move_down') {
            $native = \theme_boost_union\smartmenu_item::instance($id);
            $moved = $action === 'move_up' ? $native->move_upward() : $native->move_downward();
            if (!$moved) {
                self::write_failed('menuitems', $id);
            }
            return $id;
        }
        if ($action === 'set_visible') {
            $native = \theme_boost_union\smartmenu_item::instance($id);
            if (!$native->update_field('visible', (int)$after['visible'])) {
                self::write_failed('menuitems', $id);
            }
            return $id;
        }
        $formdata = self::item_native_data($after);
        $oldmenu = $id ? (int)$DB->get_field('theme_boost_union_menuitems', 'menu', ['id' => $id]) : 0;
        $existing = $DB->get_records('theme_boost_union_menuitems', ['menu' => $formdata->menu],
            'sortorder ASC, id ASC', 'id');
        $beforeids = array_map('intval', array_keys($existing));
        if (!\theme_boost_union\smartmenu_item::manage_instance($formdata)) {
            self::write_failed('menuitems', $id);
        }
        if ($id) {
            if ($oldmenu !== (int)$formdata->menu) {
                self::reorder_items_for_menu($oldmenu);
                // Native reordering assumes the item stayed in its original menu.
                array_splice($beforeids, (int)$formdata->sortorder - 1, 0, [$id]);
                foreach ($beforeids as $position => $siblingid) {
                    $DB->set_field('theme_boost_union_menuitems', 'sortorder', $position + 1, ['id' => $siblingid]);
                }
            }
            return $id;
        }
        $created = $DB->get_records('theme_boost_union_menuitems', ['menu' => $formdata->menu], 'id ASC', 'id');
        $newids = array_values(array_diff(array_map('intval', array_keys($created)), $beforeids));
        if (count($newids) !== 1) {
            self::write_failed('menuitems', 0);
        }
        return (int)$newids[0];
    }

    private static function apply_flavour(string $action, int $id, ?array $after, array $fields,
            array $clearfiles): int {
        global $DB, $CFG;
        if ($action === 'delete') {
            $DB->delete_records('theme_boost_union_flavours', ['id' => $id]);
            $remaining = $DB->get_records('theme_boost_union_flavours', [], 'sort ASC, id ASC', 'id');
            foreach (array_keys($remaining) as $index => $remainingid) {
                $DB->set_field('theme_boost_union_flavours', 'sort', $index + 1, ['id' => $remainingid]);
            }
            foreach (array_keys(self::FLAVOUR_FILES) as $area) {
                get_file_storage()->delete_area_files(\context_system::instance()->id, 'theme_boost_union', $area, $id);
            }
            return $id;
        }
        if ($action === 'move_up' || $action === 'move_down') {
            $record = $DB->get_record('theme_boost_union_flavours', ['id' => $id], '*', MUST_EXIST);
            $direction = $action === 'move_up' ? -1 : 1;
            $other = $DB->get_record('theme_boost_union_flavours', ['sort' => $record->sort + $direction]);
            if (!$other) {
                self::write_failed('flavours', $id);
            }
            $DB->set_field('theme_boost_union_flavours', 'sort', $other->sort, ['id' => $id]);
            $DB->set_field('theme_boost_union_flavours', 'sort', $record->sort, ['id' => $other->id]);
            return $id;
        }
        $record = self::flavour_db_record($after);
        if (!$id) {
            $record->id = $DB->insert_record('theme_boost_union_flavours', $record);
            $id = (int)$record->id;
        } else {
            $record->id = $id;
            $DB->update_record('theme_boost_union_flavours', $record);
        }
        foreach ($clearfiles as $filefield) {
            $dbfield = self::FLAVOUR_FILES[$filefield];
            get_file_storage()->delete_area_files(\context_system::instance()->id, 'theme_boost_union',
                $filefield, $id);
            $DB->set_field('theme_boost_union_flavours', $dbfield, null, ['id' => $id]);
        }
        foreach (self::FLAVOUR_FILES as $field => $dbfield) {
            if (!array_key_exists($field, $fields)) {
                continue;
            }
            if (self::draft_fingerprint(self::owned_draft_files($fields[$field]))
                    !== ($after['draftfiles'][$field] ?? null)) {
                throw new \moodle_exception('staleplan', 'local_bosonanceboostunion');
            }
            file_save_draft_area_files((int)$fields[$field], \context_system::instance()->id,
                'theme_boost_union', $field, $id, ['subdirs' => 0, 'maxfiles' => 1]);
            $filename = theme_boost_union_flavours_get_filename(substr($field, strlen('flavours_')), $id);
            $DB->set_field('theme_boost_union_flavours', $dbfield, $filename, ['id' => $id]);
        }
        return $id;
    }

    private static function apply_snippet(string $action, int $id, ?array $after, array $fields): int {
        global $DB;
        $fs = get_file_storage();
        $context = \context_system::instance();
        if ($action === 'delete') {
            $record = $DB->get_record('theme_boost_union_snippets', ['id' => $id], '*', MUST_EXIST);
            if ($record->source !== \theme_boost_union\snippets::SOURCE_UPLOADED) {
                self::invalid('Built-in snippets cannot be deleted.');
            }
            $file = $fs->get_file($context->id, 'theme_boost_union', 'uploadedsnippets', 0, '/', $record->name);
            if ($file) {
                $file->delete();
            }
            self::delete_snippet_previews($record->name);
            $DB->delete_records('theme_boost_union_snippets', ['id' => $id]);
            return $id;
        }
        if ($action === 'move_up' || $action === 'move_down') {
            $record = $DB->get_record('theme_boost_union_snippets', ['id' => $id], '*', MUST_EXIST);
            $direction = $action === 'move_up' ? -1 : 1;
            $other = $DB->get_record('theme_boost_union_snippets', ['sortorder' => $record->sortorder + $direction]);
            if (!$other) {
                self::write_failed('snippets', $id);
            }
            $DB->set_field('theme_boost_union_snippets', 'sortorder', $other->sortorder, ['id' => $id]);
            $DB->set_field('theme_boost_union_snippets', 'sortorder', $record->sortorder, ['id' => $other->id]);
            return $id;
        }
        if ($id) {
            $record = $DB->get_record('theme_boost_union_snippets', ['id' => $id], '*', MUST_EXIST);
        } else {
            $record = (object)['source' => \theme_boost_union\snippets::SOURCE_UPLOADED,
                'enabled' => $after['enabled'] ?? 0, 'sortorder' => $after['sortorder']];
        }
        if (isset($fields['file'])) {
            $drafts = self::owned_draft_files($fields['file']);
            if (self::draft_fingerprint($drafts) !== $after['draftfiles']) {
                throw new \moodle_exception('staleplan', 'local_bosonanceboostunion');
            }
            $scssdraft = null;
            $previewdraft = null;
            foreach ($drafts as $draftfile) {
                if (str_ends_with(strtolower($draftfile['filename']), '.scss')) {
                    $scssdraft = $draftfile;
                } else {
                    $previewdraft = $draftfile;
                }
            }
            $draft = $scssdraft;
            $name = basename($draft['filename']);
            $oldname = $id ? $record->name : null;
            if ($oldname && $oldname !== $name && $DB->record_exists('theme_boost_union_snippets',
                    ['name' => $name, 'source' => \theme_boost_union\snippets::SOURCE_UPLOADED])) {
                self::invalid('An uploaded snippet with this filename already exists.');
            }
            $filerecord = [
                'contextid' => $context->id, 'component' => 'theme_boost_union', 'filearea' => 'uploadedsnippets',
                'itemid' => 0, 'filepath' => '/', 'filename' => $name,
            ];
            $existing = $fs->get_file($context->id, 'theme_boost_union', 'uploadedsnippets', 0, '/', $name);
            if ($existing) {
                $existing->delete();
            }
            self::delete_snippet_previews($name);
            if ($oldname && $oldname !== $name) {
                $oldfile = $fs->get_file($context->id, 'theme_boost_union', 'uploadedsnippets', 0, '/', $oldname);
                if ($oldfile) {
                    $oldfile->delete();
                }
                self::delete_snippet_previews($oldname);
            }
            $fs->create_file_from_string($filerecord, $draft['content']);
            if ($previewdraft) {
                $previewrecord = $filerecord;
                $previewrecord['filename'] = basename($previewdraft['filename']);
                $fs->create_file_from_string($previewrecord, $previewdraft['content']);
            }
            $record->name = $name;
        }
        foreach (['enabled', 'sortorder'] as $field) {
            if (array_key_exists($field, $after)) {
                $record->{$field} = $after[$field];
            }
        }
        if ($id) {
            $DB->update_record('theme_boost_union_snippets', $record);
            $savedid = $id;
        } else {
            $savedid = (int)$DB->insert_record('theme_boost_union_snippets', $record);
        }
        if (!$id || array_key_exists('sortorder', $fields)) {
            $ordered = array_map('intval', array_keys($DB->get_records(
                'theme_boost_union_snippets', [], 'sortorder ASC, id ASC', 'id'
            )));
            $ordered = array_values(array_diff($ordered, [$savedid]));
            array_splice($ordered, max(0, $after['sortorder'] - 1), 0, [$savedid]);
            foreach ($ordered as $index => $orderedid) {
                $DB->set_field('theme_boost_union_snippets', 'sortorder', $index + 1, ['id' => $orderedid]);
            }
        }
        return $savedid;
    }

    private static function after_commit(array $request, int $id, array $plan): void {
        $resource = $request['resource'];
        if ($resource === 'flavours') {
            if ($request['action'] === 'delete') {
                fulldelete($GLOBALS['CFG']->tempdir . '/theme/boost_union/');
                theme_reset_all_caches();
                \core_cache\helper::purge_by_event('theme_boost_union_flavours_deleted');
            } else if (in_array($request['action'], ['move_up', 'move_down'], true)) {
                \core_cache\helper::purge_by_event('theme_boost_union_flavours_resorted');
            } else {
                theme_reset_all_caches();
                \core_cache\helper::purge_by_event($request['id']
                    ? 'theme_boost_union_flavours_edited' : 'theme_boost_union_flavours_created');
            }

        } else if ($resource === 'snippets') {
            theme_reset_all_caches();
        } else if ($resource === 'menuitems' && $request['action'] === 'update'
                && (int)$plan['before']['menu'] !== (int)$plan['after']['menu']) {
            $cache = \cache::make('theme_boost_union', 'smartmenus');
            $cache->delete_menu((int)$plan['before']['menu']);
            \theme_boost_union\smartmenu::invalidate_shared_cache($cache);
        } else if ($resource === 'recommendations' && $request['action'] === 'autofix') {
            $recommendation = self::get_recommendation($request['fields']['id']);
            $class = get_class($recommendation);
            $class::reset_cache();
        }
    }

    /**
     * Read back the committed record so clients can distinguish projections from persisted state.
     *
     * @param array $request
     * @param int $id
     * @return array|null
     */
    private static function saved_record(array $request, int $id): ?array {
        if ($request['resource'] === 'recommendations') {
            $recommendation = self::get_recommendation($request['fields']['id']);
            return self::recommendation_view($recommendation, $request['fields']['id']);
        }
        if ($request['action'] === 'delete') {
            return null;
        }
        return self::record($request['resource'], $id);
    }

    private static function state(array $request): array {
        global $DB;
        $resource = $request['resource'];
        $records = self::inventory($resource);
        $drafts = [];
        foreach ($request['fields'] as $key => $value) {
            if (in_array($key, ['file', 'flavours_look_logo', 'flavours_look_logocompact',
                    'flavours_look_favicon', 'flavours_look_backgroundimage'], true)) {
                $drafts[$key] = self::owned_draft_files($value, true);
            }
        }
        $muted = [];
        if ($resource === 'recommendations') {
            foreach ($records as $record) {
                $muted[$record['id']] = $record['muted'];
            }
            $recommendation = self::get_recommendation($request['fields']['id']);
            $muted[$request['fields']['id']] = \theme_boost_union\recommendation\manager::is_recommendation_muted(
                $request['fields']['id']);
            $records = ['recommendations' => $records, 'muted' => $muted,
                'status' => $recommendation->get_status()];
            if ($request['action'] === 'autofix') {
                $records['configurationhash'] = self::autofix_configuration_hash();
            }
        } else if ($resource === 'flavours') {
            $records = ['records' => $records, 'files' => self::flavour_files()];
        } else if ($resource === 'snippets') {
            $records = ['records' => $records, 'files' => self::snippet_files()];
        }
        return ['records' => $records, 'drafts' => $drafts];
    }

    private static function autofix_configuration_hash(): string {
        global $CFG, $DB;
        $config = [];
        $core = $DB->get_recordset('config', [], 'name ASC', 'name, value');
        foreach ($core as $record) {
            $config['core'][$record->name] = $record->value;
        }
        $core->close();
        $plugins = $DB->get_recordset('config_plugins', [], 'plugin ASC, name ASC', 'plugin, name, value');
        foreach ($plugins as $record) {
            $config['plugins'][$record->plugin][$record->name] = $record->value;
        }
        $plugins->close();
        foreach (($CFG->config_php_settings ?? []) as $name => $value) {
            if (is_scalar($value)) {
                $config['forcedcore'][$name] = (string)$value;
            }
        }
        foreach (($CFG->forced_plugin_settings ?? []) as $plugin => $settings) {
            foreach ($settings as $name => $value) {
                if (is_scalar($value)) {
                    $config['forcedplugins'][$plugin][$name] = (string)$value;
                }
            }
        }
        foreach (['logo', 'logocompact', 'favicon'] as $area) {
            $files = get_file_storage()->get_area_files(\context_system::instance()->id, 'core_admin', $area, 0,
                'filepath,filename', false);
            foreach ($files as $file) {
                $config['files'][$area][] = [$file->get_filepath(), $file->get_filename(),
                    hash('sha256', $file->get_content())];
            }
        }
        return hash('sha256', serialize($config));
    }

    private static function menu_fields(): array {
        return ['title' => 'string', 'description' => 'editor {text,format}', 'location' => 'array of native locations',
            'mode' => 'native mode choice', 'type' => 'native type choice', 'showdesc' => 'native choice',
            'moremenubehavior' => 'native choice', 'cssclass' => 'string', 'roles' => 'system role ids',
            'rolecontext' => 'native choice', 'byadmin' => 'native choice', 'cohorts' => 'cohort ids',
            'operator' => 'native choice', 'languages' => 'language codes', 'start_date' => 'timestamp',
            'end_date' => 'timestamp', 'visible' => '0|1'];
    }

    private static function menuitem_fields(): array {
        return ['menu' => 'existing menu id', 'type' => 'native item type', 'title' => 'string', 'url' => 'string',
            'email' => 'string', 'email_cc' => 'string', 'email_bcc' => 'string', 'email_subject' => 'string',
            'email_body' => 'string', 'mode' => 'native mode choice', 'category' => 'category ids',
            'category_subcats' => '0|1', 'enrolmentrole' => 'native choice list',
            'completionstatus' => 'native choice list', 'daterange' => 'native choice list',
            'starredcourses' => 'native choice', 'customfields' => 'map of active course custom field shortname to string',
            'listsort' => 'native choice', 'displayhiddencourses' => '0|1',
            'hiddencoursesort' => 'native choice', 'displayfield' => 'native choice',
            'displayfieldcustomfield' => 'active course custom field id', 'displayfieldsecond' => 'native choice',
            'displayfieldsecondcustomfield' => 'active course custom field id', 'textcount' => 'non-negative integer',
            'textcountsecond' => 'non-negative integer', 'menuicon' => 'string', 'display' => 'native choice',
            'tooltip' => 'string', 'target' => 'native choice', 'sortorder' => 'positive integer',
            'cssclass' => 'string', 'imagealt' => 'string',
            'textcolor' => 'string', 'backgroundcolor' => 'string', 'desktop' => '0|1', 'tablet' => '0|1',
            'mobile' => '0|1', 'roles' => 'system role ids', 'rolecontext' => 'native choice', 'cohorts' => 'cohort ids',
            'operator' => 'native choice', 'languages' => 'language codes', 'start_date' => 'timestamp',
            'end_date' => 'timestamp', 'visible' => '0|1', 'byadmin' => 'native choice'];
    }

    private static function flavour_fields(): array {
        $fields = ['title', 'description', 'look_backgroundimagepos', 'look_rawscss', 'look_rawscsspre',
            'content_footnote', 'content_footerpopoverstart', 'content_footerpopoverend', 'applytocohorts',
            'applytocohorts_ids', 'applytocategories', 'applytocategories_ids', 'applytocategories_subcats',
            'look_brandcolor', 'look_brandedgraytones', 'look_linkcolor', 'look_buttonbrandcolor',
            'look_bootstrapcolorsuccess', 'look_bootstrapcolorinfo', 'look_bootstrapcolorwarning',
            'look_bootstrapcolordanger', 'look_aicoladministration', 'look_aicolassessment',
            'look_aicolcollaboration', 'look_aicolcommunication', 'look_aicolcontent',
            'look_aicolinteractivecontent', 'look_aicolinterface', 'look_navbarcolor', 'look_navbartint'];
        $fields = array_fill_keys($fields, 'native flavour field; omitted fields are preserved');
        foreach (['description', 'content_footnote', 'content_footerpopoverstart', 'content_footerpopoverend'] as $name) {
            $fields[$name . '_format'] = 'native text format';
        }
        foreach (array_keys(self::FLAVOUR_FILES) as $name) {
            $fields[$name] = 'owned draft item id (1 file maximum)';
        }
        return $fields;
    }

    private static function menu_defaults(): array {
        return ['title' => '', 'description' => ['text' => '', 'format' => FORMAT_HTML],
            'location' => [], 'mode' => \theme_boost_union\smartmenu::MODE_SUBMENU,
            'type' => \theme_boost_union\smartmenu::TYPE_LIST, 'showdesc' => \theme_boost_union\smartmenu::DESC_NEVER,
            'moremenubehavior' => \theme_boost_union\smartmenu::MOREMENU_DONOTCHANGE, 'cssclass' => '',
            'roles' => [], 'rolecontext' => \theme_boost_union\smartmenu::ANYCONTEXT,
            'byadmin' => \theme_boost_union\smartmenu::BYADMIN_ALL, 'cohorts' => [],
            'operator' => \theme_boost_union\smartmenu::ANY, 'languages' => [],
            'start_date' => 0, 'end_date' => 0, 'visible' => 1];
    }

    private static function menuitem_defaults(): array {
        $defaults = ['menu' => 0, 'type' => \theme_boost_union\smartmenu_item::TYPESTATIC, 'title' => '',
            'url' => '', 'email' => '', 'email_cc' => '', 'email_bcc' => '', 'email_subject' => '',
            'email_body' => '', 'mode' => \theme_boost_union\smartmenu_item::MODE_INLINE, 'category' => [],
            'category_subcats' => 0, 'enrolmentrole' => [], 'completionstatus' => [], 'daterange' => [],
            'starredcourses' => 0, 'customfields' => [], 'listsort' => 0, 'displayhiddencourses' => 0,
            'hiddencoursesort' => 0, 'displayfield' => 0, 'displayfieldcustomfield' => 0,
            'displayfieldsecond' => 0, 'displayfieldsecondcustomfield' => 0, 'textcount' => 0,
            'textcountsecond' => 0, 'menuicon' => '', 'display' => \theme_boost_union\smartmenu_item::DISPLAY_SHOWTITLEICON,
            'tooltip' => '', 'target' => \theme_boost_union\smartmenu_item::TARGET_SAME,
            'sortorder' => 1, 'cssclass' => '', 'imagealt' => '',
            'textcolor' => '', 'backgroundcolor' => '', 'desktop' => 1, 'tablet' => 1, 'mobile' => 1,
            'roles' => [], 'rolecontext' => 1, 'cohorts' => [], 'operator' => 2, 'languages' => [],
            'start_date' => 0, 'end_date' => 0, 'visible' => 1, 'byadmin' => 0];
        return $defaults;
    }

    private static function flavour_defaults(): array {
        $result = ['title' => '', 'description' => '', 'description_format' => FORMAT_HTML, 'sort' => 0,
            'applytocohorts' => 0, 'applytocohorts_ids' => '[]', 'applytocategories' => 0,
            'applytocategories_ids' => '[]', 'applytocategories_subcats' => 0, 'look_rawscss' => '',
            'look_rawscsspre' => '', 'content_footnote' => '', 'content_footnote_format' => FORMAT_HTML,
            'content_footerpopoverstart' => '', 'content_footerpopoverstart_format' => FORMAT_HTML,
            'content_footerpopoverend' => '', 'content_footerpopoverend_format' => FORMAT_HTML,
            'look_backgroundimagepos' => THEME_BOOST_UNION_SETTING_SELECT_NOCHANGE,
            'look_brandedgraytones' => THEME_BOOST_UNION_SETTING_SELECT_NOCHANGE,
            'look_navbarcolor' => THEME_BOOST_UNION_SETTING_SELECT_NOCHANGE];
        foreach (array_keys(self::flavour_fields()) as $key) {
            if (!array_key_exists($key, $result)) {
                $result[$key] = in_array($key, ['applytocohorts_ids', 'applytocategories_ids'], true) ? [] : '';
            }
        }
        return $result;
    }

    private static function menu_form_values(array $record): array {
        foreach (['location', 'roles', 'cohorts', 'languages'] as $field) {
            $record[$field] = self::json_list($record[$field] ?? '[]', $field);
        }
        if (!is_array($record['description'] ?? null)) {
            $record['description'] = ['text' => $record['description'] ?? '',
                'format' => (int)($record['description_format'] ?? FORMAT_HTML)];
        }
        unset($record['description_format']);
        return $record;
    }

    private static function item_form_values(array $record): array {
        foreach (['category', 'enrolmentrole', 'completionstatus', 'daterange', 'roles', 'cohorts', 'languages'] as $field) {
            $record[$field] = self::json_list($record[$field] ?? '[]', $field);
        }
        if (!is_array($record['customfields'] ?? null)) {
            if (!is_array($record['customfields'] ?? null)) {
                $customfields = json_decode($record['customfields'] ?? '{}', true);
                if (!is_array($customfields)) {
                    self::invalid('Stored custom course field data is malformed.');
                }
                $record['customfields'] = $customfields;
            }
        }
        foreach ($record['customfields'] as $shortname => $value) {
            $record['customfields'][$shortname] = $value;
        }
        return $record;
    }

    private static function decode_menu($record): array {
        return self::menu_form_values((array)$record);
    }

    private static function decode_item($record): array {
        return self::item_form_values((array)$record);
    }

    private static function flavour_view($record): array {
        $view = (array)$record;
        foreach (['applytocohorts_ids', 'applytocategories_ids'] as $field) {
            $view[$field] = self::json_list($view[$field] ?? '[]', $field);
        }
        $view['files'] = self::flavour_file_hashes((int)$record->id);
        return $view;
    }

    private static function merge_fields(array $current, array $fields): array {
        foreach ($fields as $key => $value) {
            $current[$key] = $value;
        }
        return $current;
    }

    private static function validate_menu(array &$data): void {
        self::require_string($data['title'], 'title', 255, true);
        self::native_text($data['title'], 'title', PARAM_TEXT);
        if (!is_array($data['description']) || array_diff(array_keys($data['description']), ['text', 'format'])
                || !array_key_exists('text', $data['description']) || !array_key_exists('format', $data['description'])
                || ($data['description']['text'] !== null && !is_string($data['description']['text']))) {
            self::invalid('description must be an editor object with text and format.');
        }
        if ($data['description']['text'] !== null) {
            self::native_text($data['description']['text'], 'description', PARAM_CLEANHTML);
        }
        $data['description']['format'] = self::format($data['description']['format']);
        self::validate_choice_list($data['location'], \theme_boost_union\smartmenu::get_locations(), 'location', true);
        self::validate_choice($data['mode'], \theme_boost_union\smartmenu::get_mode_options(), 'mode');
        self::validate_choice($data['type'], \theme_boost_union\smartmenu::get_types(), 'type');
        self::validate_choice($data['showdesc'], \theme_boost_union\smartmenu::get_showdescription_options(), 'showdesc');
        self::validate_choice($data['moremenubehavior'], \theme_boost_union\smartmenu::get_moremenu_options(), 'moremenubehavior');
        self::validate_choice($data['rolecontext'], \theme_boost_union\smartmenu::get_rolecontext_options(), 'rolecontext');
        self::validate_choice($data['byadmin'], \theme_boost_union\smartmenu::get_byadmin_options(), 'byadmin');
        self::validate_choice($data['operator'], \theme_boost_union\smartmenu::get_operator_options(), 'operator');
        self::validate_string_list($data['roles'], 'roles');
        self::validate_string_list($data['cohorts'], 'cohorts');
        self::validate_string_list($data['languages'], 'languages');
        self::validate_roles($data['roles']);
        self::validate_cohorts($data['cohorts']);
        self::validate_languages($data['languages']);
        self::optional_string($data['cssclass'], 'cssclass', 50);
        if ($data['cssclass'] !== null) {
            self::native_text($data['cssclass'], 'cssclass', PARAM_TEXT);
        }
        foreach (['start_date', 'end_date'] as $key) {
            $data[$key] = self::nonnegative_int($data[$key], $key);
        }
        if ($data['start_date'] && $data['end_date'] && $data['start_date'] > $data['end_date']) {
            self::invalid('start_date must not be after end_date.');
        }
        $data['visible'] = self::boolean_value($data['visible'], 'visible');
    }

    private static function validate_item(array &$data): void {
        global $DB;
        if (!$DB->record_exists('theme_boost_union_menus', ['id' => self::positive_int($data['menu'], 'menu')])) {
            self::invalid('menu must reference an existing menu.');
        }
        self::validate_choice($data['type'], \theme_boost_union\smartmenu_item::get_types(), 'type');
        self::validate_choice($data['mode'], \theme_boost_union\smartmenu_item::get_mode_options(), 'mode');
        self::validate_choice_list($data['completionstatus'],
            \theme_boost_union\smartmenu_item::get_completionstatus_options(), 'completionstatus');
        self::validate_choice_list($data['daterange'],
            \theme_boost_union\smartmenu_item::get_daterange_options(), 'daterange');
        self::validate_choice_list($data['enrolmentrole'], self::enrolment_role_options(), 'enrolmentrole');
        self::validate_choice($data['starredcourses'], \theme_boost_union\smartmenu_item::get_starredcourses_options(),
            'starredcourses');
        self::validate_choice($data['listsort'], \theme_boost_union\smartmenu_item::get_listsort_options(), 'listsort');
        self::validate_choice($data['hiddencoursesort'],
            \theme_boost_union\smartmenu_item::get_hiddencoursesorting_options(), 'hiddencoursesort');
        self::validate_choice($data['displayfield'], \theme_boost_union\smartmenu_item::get_displayfield_options(),
            'displayfield');
        self::validate_choice($data['displayfieldsecond'],
            \theme_boost_union\smartmenu_item::get_displayfieldsecond_options(), 'displayfieldsecond');
        if ($data['displayfieldcustomfield'] !== null) {
            self::validate_choice($data['displayfieldcustomfield'],
                \theme_boost_union\smartmenu_item::get_customfield_options(), 'displayfieldcustomfield');
        }
        if ($data['displayfieldsecondcustomfield'] !== null) {
            self::validate_choice($data['displayfieldsecondcustomfield'],
                \theme_boost_union\smartmenu_item::get_customfield_options(), 'displayfieldsecondcustomfield');
        }
        self::validate_choice($data['display'], \theme_boost_union\smartmenu_item::get_display_options(), 'display');
        self::validate_choice($data['target'], \theme_boost_union\smartmenu_item::get_target_options(), 'target');
        self::validate_choice($data['rolecontext'], \theme_boost_union\smartmenu::get_rolecontext_options(), 'rolecontext');
        self::validate_choice($data['byadmin'], \theme_boost_union\smartmenu::get_byadmin_options(), 'byadmin');
        self::validate_choice($data['operator'], \theme_boost_union\smartmenu::get_operator_options(), 'operator');
        foreach (['category', 'roles', 'cohorts', 'languages'] as $key) {
            self::validate_string_list($data[$key], $key);
        }
        self::validate_categories($data['category']);
        self::validate_roles($data['roles']);
        self::validate_cohorts($data['cohorts']);
        self::validate_languages($data['languages']);
        self::validate_customfields($data['customfields']);
        foreach (['category_subcats', 'displayhiddencourses', 'desktop', 'tablet', 'mobile', 'visible'] as $key) {
            $data[$key] = self::boolean_value($data[$key], $key);
        }
        foreach (['sortorder'] as $key) {
            $data[$key] = self::positive_int($data[$key], $key);
        }
        foreach (['displayfieldcustomfield', 'displayfieldsecondcustomfield', 'textcount', 'textcountsecond',
                'start_date', 'end_date'] as $key) {
            if ($data[$key] !== null) {
                $data[$key] = self::nonnegative_int($data[$key], $key);
            }
        }
        if ($data['start_date'] && $data['end_date'] && $data['start_date'] > $data['end_date']) {
            self::invalid('start_date must not be after end_date.');
        }
        foreach (['title' => 255, 'url' => 65535, 'email' => 65535, 'email_cc' => 65535,
                'email_bcc' => 65535, 'email_subject' => 65535, 'email_body' => 65535,
                'menuicon' => 50, 'tooltip' => 255, 'cssclass' => 50, 'imagealt' => 255,
                'textcolor' => 10, 'backgroundcolor' => 10] as $key => $length) {
            self::optional_string($data[$key], $key, $length);
        }
        foreach (['title', 'url', 'email', 'email_cc', 'email_bcc', 'email_subject', 'email_body',
                'menuicon', 'tooltip', 'cssclass', 'imagealt'] as $key) {
            if ($data[$key] !== null) {
                self::native_text($data[$key], $key, PARAM_TEXT);
            }
        }
        if ($data['menuicon'] !== null && $data['menuicon'] !== '' && $data['menuicon'] !== '0') {
            $icons = theme_boost_union_build_fa_icon_map();
            if (!array_key_exists($data['menuicon'], $icons)) {
                self::invalid('menuicon is not in the native icon selector.');
            }
        }
        if ($data['type'] !== \theme_boost_union\smartmenu_item::TYPEDIVIDER
                && $data['title'] === '') {
            self::invalid('Native menu item validation requires a title unless the type is a divider.');
        }
        if (in_array($data['type'], [\theme_boost_union\smartmenu_item::TYPESTATIC,
                \theme_boost_union\smartmenu_item::TYPESTATICWITHPLACEHOLDERS], true)) {
            if ($data['url'] === '' || preg_match('/^\s*(javascript|vbscript|data)\s*:/i', $data['url'])) {
                self::invalid('Native static menu item validation requires a safe nonempty URL.');
            }
        }
        if (in_array($data['type'], [\theme_boost_union\smartmenu_item::TYPEMAILTO,
                \theme_boost_union\smartmenu_item::TYPEMAILTOWITHPLACEHOLDERS], true)) {
            $addresses = \theme_boost_union\smartmenu_item::parse_mailto_address_list($data['email']);
            if (!$addresses || !\theme_boost_union\smartmenu_item::validate_mailto_address_list($addresses)) {
                self::invalid('Native mail menu item validation requires valid email addresses.');
            }
            foreach (['email_cc', 'email_bcc'] as $field) {
                $addresses = \theme_boost_union\smartmenu_item::parse_mailto_address_list($data[$field]);
                if ($addresses && !\theme_boost_union\smartmenu_item::validate_mailto_address_list($addresses)) {
                    self::invalid($field . ' contains an invalid email address.');
                }
            }
        } else if (array_filter([$data['email'], $data['email_cc'], $data['email_bcc'],
                $data['email_subject'], $data['email_body']], static fn($value) => $value !== null && $value !== '')) {
            self::invalid('Mail-only fields must be explicitly empty unless the item uses a mail type.');
        }
        if ($data['textcolor'] !== null && $data['textcolor'] !== '') {
            self::validate_native_colour($data['textcolor'], 'textcolor');
        }
        if ($data['backgroundcolor'] !== null && $data['backgroundcolor'] !== '') {
            self::validate_native_colour($data['backgroundcolor'], 'backgroundcolor');
        }
    }

    private static function validate_flavour(array &$data, array $submitted): void {
        global $DB;
        if ($data['title'] === '' || strlen($data['title']) > 255) {
            self::invalid('title must contain 1 to 255 bytes.');
        }
        foreach ($submitted as $key => $value) {
            if (isset(self::FLAVOUR_FILES[$key])) {
                $files = self::owned_draft_files($value);
                if (count($files) !== 1 || !file_mimetype_in_typegroup($files[0]['mimetype'], 'web_image')) {
                    self::invalid($key . ' requires exactly one uploaded image.');
                }
                continue;
            }
            if (in_array($key, ['applytocohorts_ids', 'applytocategories_ids'], true)) {
                self::validate_string_list($value, $key);
                if ($key === 'applytocohorts_ids') {
                    self::validate_cohorts($value);
                } else {
                    self::validate_categories($value);
                }
                $data[$key] = $value;
                continue;
            }
            if ($key === 'applytocohorts' || $key === 'applytocategories' || $key === 'applytocategories_subcats') {
                $data[$key] = self::boolean_value($value, $key);
                continue;
            }
            if (str_ends_with($key, '_format')) {
                $data[$key] = self::format($value);
                continue;
            }
            if (!is_string($value)) {
                self::invalid($key . ' must be a string.');
            }
            if (in_array($key, ['description', 'content_footnote', 'content_footerpopoverstart',
                    'content_footerpopoverend'], true)) {
                self::native_text($value, $key, PARAM_CLEANHTML);
            } else if ($key === 'title') {
                self::native_text($value, $key, PARAM_TEXT);
            }
            if (in_array($key, ['look_backgroundimagepos', 'look_brandedgraytones', 'look_navbarcolor'], true)) {
                self::validate_flavour_choice($key, $value);
            }
            if (in_array($key, ['look_brandcolor', 'look_linkcolor', 'look_buttonbrandcolor',
                    'look_bootstrapcolorsuccess', 'look_bootstrapcolorinfo', 'look_bootstrapcolorwarning',
                    'look_bootstrapcolordanger', 'look_aicoladministration', 'look_aicolassessment',
                    'look_aicolcollaboration', 'look_aicolcommunication', 'look_aicolcontent',
                    'look_aicolinteractivecontent', 'look_aicolinterface', 'look_navbartint'], true)) {
                self::validate_native_colour($value, $key);
            }
            if ($key === 'title' && ($value === '' || strlen($value) > 255)) {
                self::invalid('title must contain 1 to 255 bytes.');
            }
            if (str_starts_with($key, 'look_') && !in_array($key, ['look_rawscss', 'look_rawscsspre'], true)
                    && strlen($value) > 32) {
                self::invalid($key . ' exceeds the native flavour field length.');
            }
        }
        self::validate_flavour_scss($submitted);
        if (!empty($data['applytocohorts']) && empty($data['applytocohorts_ids'])) {
            self::invalid('At least one cohort is required when applytocohorts is enabled.');
        }
        if (!empty($data['applytocategories']) && empty($data['applytocategories_ids'])) {
            self::invalid('At least one category is required when applytocategories is enabled.');
        }
    }

    private static function validate_flavour_choice(string $field, string $value): void {
        $options = [
            'look_backgroundimagepos' => [
                THEME_BOOST_UNION_SETTING_SELECT_NOCHANGE,
                THEME_BOOST_UNION_SETTING_IMAGEPOSITION_CENTER_CENTER,
                THEME_BOOST_UNION_SETTING_IMAGEPOSITION_CENTER_TOP,
                THEME_BOOST_UNION_SETTING_IMAGEPOSITION_CENTER_BOTTOM,
                THEME_BOOST_UNION_SETTING_IMAGEPOSITION_LEFT_TOP,
                THEME_BOOST_UNION_SETTING_IMAGEPOSITION_LEFT_CENTER,
                THEME_BOOST_UNION_SETTING_IMAGEPOSITION_LEFT_BOTTOM,
                THEME_BOOST_UNION_SETTING_IMAGEPOSITION_RIGHT_TOP,
                THEME_BOOST_UNION_SETTING_IMAGEPOSITION_RIGHT_CENTER,
                THEME_BOOST_UNION_SETTING_IMAGEPOSITION_RIGHT_BOTTOM,
            ],
            'look_brandedgraytones' => [
                THEME_BOOST_UNION_SETTING_SELECT_NOCHANGE,
                THEME_BOOST_UNION_SETTING_SELECT_YES,
                THEME_BOOST_UNION_SETTING_SELECT_NO,
            ],
            'look_navbarcolor' => [
                THEME_BOOST_UNION_SETTING_SELECT_NOCHANGE,
                THEME_BOOST_UNION_SETTING_NAVBARCOLOR_LIGHT,
                THEME_BOOST_UNION_SETTING_NAVBARCOLOR_DARK,
                THEME_BOOST_UNION_SETTING_NAVBARCOLOR_COLOREDLIGHT,
                THEME_BOOST_UNION_SETTING_NAVBARCOLOR_COLOREDDARK,
            ],
        ];
        if (!in_array($value, $options[$field], true)) {
            self::invalid($field . ' is not a supported native choice.');
        }
    }

    private static function validate_native_colour(string $value, string $field): void {
        global $CFG;
        require_once($CFG->libdir . '/formslib.php');
        require_once($CFG->dirroot . '/theme/boost_union/classes/formelement/colorpicker_rule.php');
        $rule = new \theme_boost_union\formelement\colorpicker_rule();
        $validated = $rule->validate($value);
        if ($validated === false || $validated !== $value) {
            self::invalid($field . ' must use a value accepted by the native colour-picker rule without normalization.');
        }
    }

    private static function validate_flavour_scss(array $submitted): void {
        global $PAGE;
        foreach (['look_rawscss', 'look_rawscsspre'] as $field) {
            if (!array_key_exists($field, $submitted) || $submitted[$field] === '') {
                continue;
            }
            $compiler = new \core_scss();
            if (isset($PAGE->theme) && $PAGE->theme && ($properties = $PAGE->theme->get_scss_property())) {
                $compiler->setImportPaths($properties[0]);
            }
            try {
                $compiler->compile($submitted[$field]);
            } catch (\ScssPhp\ScssPhp\Exception\ParserException $exception) {
                self::invalid($field . ' fails native SCSS parsing: ' . $exception->getMessage());
            } catch (\ScssPhp\ScssPhp\Exception\CompilerException $exception) {
                // Native form validation permits unresolved variables and functions.
            }
        }
    }

    private static function validate_choice($value, array $options, string $name): void {
        if ((!is_string($value) && !is_int($value)) || !array_key_exists($value, $options)) {
            self::invalid($name . ' is not a supported native choice.');
        }
    }

    private static function validate_choice_list($value, array $options, string $name, bool $nonempty = false): void {
        if (!is_array($value) || !array_is_list($value) || ($nonempty && !$value)) {
            self::invalid($name . ' must be a list' . ($nonempty ? ' with at least one choice.' : '.'));
        }
        foreach ($value as $choice) {
            self::validate_choice($choice, $options, $name);
        }
    }

    private static function validate_string_list($value, string $name): void {
        if (!is_array($value) || !array_is_list($value)) {
            self::invalid($name . ' must be a list.');
        }
        foreach ($value as $item) {
            if (!is_string($item) && !is_int($item)) {
                self::invalid($name . ' entries must be strings or integer identifiers.');
            }
        }
    }

    private static function validate_roles(array $roles): void {
        $available = role_get_names(\context_system::instance());
        foreach ($roles as $id) {
            if (!isset($available[$id]) || $available[$id]->archetype === 'frontpage') {
                self::invalid('Role id is not available for native menu restrictions.');
            }
        }
    }

    private static function validate_cohorts(array $cohorts): void {
        global $DB;
        foreach ($cohorts as $id) {
            if (!ctype_digit((string)$id) || !$DB->record_exists('cohort', ['id' => (int)$id])) {
                self::invalid('Cohort id does not exist.');
            }
        }
    }

    private static function validate_categories(array $categories): void {
        global $DB;
        foreach ($categories as $id) {
            if (!ctype_digit((string)$id) || !$DB->record_exists('course_categories', ['id' => (int)$id])) {
                self::invalid('Course category id does not exist.');
            }
        }
    }

    private static function validate_languages(array $languages): void {
        $choices = get_string_manager()->get_list_of_translations();
        foreach ($languages as $language) {
            if (!isset($choices[$language])) {
                self::invalid('Language code is not an installed translation.');
            }
        }
    }

    private static function validate_customfields($fields): void {
        if (!is_array($fields) || array_is_list($fields) && $fields) {
            self::invalid('customfields must be an object keyed by active course custom field shortname.');
        }
        $active = [];
        foreach (\core_course\customfield\course_handler::create()->get_fields() as $field) {
            $active[$field->get('shortname')] = true;
        }
        foreach ($fields as $shortname => $value) {
            if (!isset($active[$shortname]) || !is_string($value)) {
                self::invalid('Unknown course custom field or non-string value.');
            }
        }
    }

    private static function enrolment_role_options(): array {
        $allowedids = get_roles_for_contextlevels(CONTEXT_COURSE);
        [$insql, $params] = $GLOBALS['DB']->get_in_or_equal(array_values($allowedids), SQL_PARAMS_NAMED);
        $roles = $GLOBALS['DB']->get_records_sql("SELECT * FROM {role} WHERE id $insql", $params);
        $options = [];
        foreach ($roles as $role) {
            $options[$role->id] = $role->shortname;
        }
        return $options;
    }

    private static function menu_native_data(array $data): object {
        $data['description'] = ['text' => $data['description']['text'], 'format' => $data['description']['format']];
        return (object)$data;
    }

    private static function item_native_data(array $data): object {
        $custom = $data['customfields'] ?? [];
        foreach ($custom as $shortname => $value) {
            $data['customfield_' . $shortname] = $value;
        }
        unset($data['customfields']);
        return (object)$data;
    }

    private static function reorder_items_for_menu(int $menuid): void {
        global $DB;
        $records = $DB->get_records('theme_boost_union_menuitems', ['menu' => $menuid], 'sortorder ASC, id ASC', 'id');
        foreach (array_keys($records) as $index => $itemid) {
            $DB->set_field('theme_boost_union_menuitems', 'sortorder', $index + 1, ['id' => $itemid]);
        }
    }

    private static function flavour_db_record(array $data): object {
        $record = (object)$data;
        foreach (['applytocohorts_ids', 'applytocategories_ids'] as $field) {
            if (isset($record->{$field}) && is_array($record->{$field})) {
                $record->{$field} = json_encode(array_values($record->{$field}), JSON_THROW_ON_ERROR);
            }
        }
        foreach (self::FLAVOUR_FILES as $draftfield => $dbfield) {
            unset($record->{$draftfield});
        }
        unset($record->files);
        unset($record->draftfiles);
        return $record;
    }

    private static function flavour_file_hashes(int $id): array {
        $result = [];
        foreach (self::FLAVOUR_FILES as $area => $unused) {
            $files = get_file_storage()->get_area_files(\context_system::instance()->id,
                'theme_boost_union', $area, $id, 'filepath,filename', false);
            $result[$area] = array_map(static fn($file) => [
                'path' => $file->get_filepath() . $file->get_filename(),
                'hash' => hash('sha256', $file->get_content()),
                'size' => $file->get_filesize(),
            ], array_values($files));
        }
        return $result;
    }

    private static function flavour_files(): array {
        global $DB;
        $result = [];
        foreach ($DB->get_records('theme_boost_union_flavours', [], '', 'id') as $record) {
            $result[$record->id] = self::flavour_file_hashes((int)$record->id);
        }
        return $result;
    }

    private static function snippet_meta(string $name, string $source): ?\stdClass {
        if ($source !== \theme_boost_union\snippets::SOURCE_BUILTIN || defined('GLOB_BRACE')) {
            return \theme_boost_union\snippets::get_snippet_meta($name, $source);
        }
        if ((int)get_config('theme_boost_union', 'version') !== 2026100504) {
            throw new \coding_exception('Portable built-in snippet discovery must be reviewed for this Boost Union version.');
        }
        return self::portable_builtin_snippet_meta($name);
    }

    /**
     * Reproduce Boost Union v5.3-r3 built-in metadata and preview discovery without GLOB_BRACE.
     * The native preview search is private and uses self::, so it cannot be overridden by a subclass.
     */
    private static function portable_builtin_snippet_meta(string $name): ?\stdClass {
        global $CFG;
        $file = \theme_boost_union\snippets::get_builtin_snippet_file($name);
        if ($file === null) {
            return null;
        }
        $headers = \theme_boost_union\snippets::get_snippet_meta_from_file($file);
        if (!$headers) {
            return null;
        }
        $image = null;
        $pos = strrpos($name, '.scss');
        if ($pos !== false) {
            $matches = [];
            foreach (\theme_boost_union\snippets::ALLOWED_PREVIEW_FILE_EXTENSIONS as $extension) {
                $pattern = $CFG->dirroot . \theme_boost_union\snippets::BUILTIN_SNIPPETS_BASE_PATH
                    . substr_replace($name, '.' . $extension, $pos, strlen('.scss'));
                $files = glob($pattern);
                if ($files === false) {
                    throw new \coding_exception('Could not enumerate built-in snippet preview images.');
                }
                $matches = array_merge($matches, $files);
            }
            if ($matches && is_readable($matches[0])) {
                $image = new \moodle_url(substr($matches[0], strlen($CFG->dirroot)));
            }
        }
        return (object)[
            'title' => $headers['Snippet Title'], 'description' => $headers['Description'],
            'scope' => $headers['Scope'], 'goal' => $headers['Goal'], 'creator' => $headers['Creator'],
            'usagenote' => $headers['Usage note'], 'testedon' => $headers['Tested on'],
            'trackerissue' => $headers['Tracker issue'], 'source' => \theme_boost_union\snippets::SOURCE_BUILTIN,
            'image' => $image,
        ];
    }

    private static function snippet_hash(string $name, string $source): ?string {
        if ($source === \theme_boost_union\snippets::SOURCE_BUILTIN) {
            $path = \theme_boost_union\snippets::get_builtin_snippet_file($name);
            return $path ? hash_file('sha256', $path) : null;
        }
        $file = get_file_storage()->get_file(\context_system::instance()->id, 'theme_boost_union',
            'uploadedsnippets', 0, '/', $name);
        return $file ? hash('sha256', $file->get_content()) : null;
    }

    private static function snippet_files(): array {
        $result = [];
        $files = get_file_storage()->get_area_files(\context_system::instance()->id,
            'theme_boost_union', 'uploadedsnippets', 0, 'filepath,filename', false);
        foreach ($files as $file) {
            $result[] = [$file->get_filename(), hash('sha256', $file->get_content()), $file->get_filesize()];
        }
        return $result;
    }

    private static function delete_snippet_previews(string $scssname): void {
        $stem = pathinfo($scssname, PATHINFO_FILENAME);
        $files = get_file_storage()->get_area_files(\context_system::instance()->id,
            'theme_boost_union', 'uploadedsnippets', 0, 'filepath,filename', false);
        foreach ($files as $file) {
            $extension = strtolower(pathinfo($file->get_filename(), PATHINFO_EXTENSION));
            if (pathinfo($file->get_filename(), PATHINFO_FILENAME) === $stem
                    && in_array($extension, \theme_boost_union\snippets::ALLOWED_PREVIEW_FILE_EXTENSIONS, true)) {
                $file->delete();
            }
        }
    }

    private static function owned_draft_files($draftid, bool $hashonly = false): array {
        global $USER;
        if (!is_int($draftid) || $draftid < 1) {
            self::invalid('File references must be owned draft item ids.');
        }
        $files = get_file_storage()->get_area_files(\context_user::instance($USER->id)->id,
            'user', 'draft', $draftid, 'filepath,filename', false);
        if (!$files) {
            self::invalid('Draft item id is empty or not owned by the current user.');
        }
        $result = [];
        foreach ($files as $file) {
            $content = $file->get_content();
            $result[] = [
                'filename' => $file->get_filename(),
                'filepath' => $file->get_filepath(),
                'hash' => hash('sha256', $content),
                'size' => $file->get_filesize(),
                'mimetype' => $file->get_mimetype(),
                'content' => $hashonly ? null : $content,
            ];
        }
        return $result;
    }

    private static function draft_fingerprint(array $files): array {
        return array_map(static fn($file) => [
            'filename' => $file['filename'],
            'filepath' => $file['filepath'],
            'hash' => $file['hash'],
            'size' => $file['size'],
            'mimetype' => $file['mimetype'],
        ], $files);
    }

    private static function get_recommendation(string $id) {
        if ($id === '' || strlen($id) > 255) {
            self::invalid('Recommendation id is invalid.');
        }
        $recommendation = \theme_boost_union\recommendation\manager::get_recommendation_by_id($id);
        if (!$recommendation) {
            self::invalid('Unknown native recommendation id.');
        }
        return $recommendation;
    }

    private static function recommendation_view($recommendation, string $id): array {
        $status = $recommendation->get_status();
        $muted = \theme_boost_union\recommendation\manager::is_recommendation_muted($id);
        $url = $recommendation->get_action_url();
        return [
            'id' => $id, 'title' => $recommendation->get_title(), 'summary' => $recommendation->get_summary(),
            'description' => $recommendation->get_description(), 'status' => $status,
            'effectivestatus' => $muted ? 'muted' : $status, 'category' => $recommendation->get_category(),
            'muted' => (bool)$muted, 'autofixable' => $recommendation->supports_autofix(),
            'actionurl' => $url ? $url->out(false) : null,
        ];
    }

    private static function json_list($value, string $name): array {
        if (is_array($value)) {
            if (!array_is_list($value)) {
                self::invalid('Stored ' . $name . ' data must be a list.');
            }
            return $value;
        }
        $decoded = json_decode((string)$value, true);
        if (!is_array($decoded) || !array_is_list($decoded)) {
            self::invalid('Stored ' . $name . ' data is malformed.');
        }
        return $decoded;
    }

    private static function object_to_array($value) {
        if (is_object($value)) {
            $value = (array)$value;
            foreach ($value as &$item) {
                $item = self::object_to_array($item);
            }
        } else if (is_array($value)) {
            foreach ($value as &$item) {
                $item = self::object_to_array($item);
            }
        }
        return $value;
    }

    private static function only_fields(array $fields, array $allowed): void {
        if (array_diff(array_keys($fields), $allowed)) {
            self::invalid('Unknown or out-of-scope resource field.');
        }
    }

    private static function require_string($value, string $name, int $max, bool $required = false): void {
        if (!is_string($value) || ($required && $value === '') || strlen($value) > $max) {
            self::invalid($name . ' must be a string no longer than ' . $max . ' bytes.');
        }
    }

    private static function optional_string($value, string $name, int $max): void {
        if ($value !== null && (!is_string($value) || strlen($value) > $max)) {
            self::invalid($name . ' must be null or a string no longer than ' . $max . ' bytes.');
        }
    }

    private static function native_text(string $value, string $name, string $param): void {
        if (clean_param($value, $param) !== $value) {
            self::invalid($name . ' requires the exact unfiltered value accepted by native Moodle forms.');
        }
    }

    private static function boolean_value($value, string $name): int {
        if (!in_array($value, [0, 1, '0', '1', false, true], true)) {
            self::invalid($name . ' must be boolean or 0/1.');
        }
        return (int)(bool)$value;
    }

    private static function positive_int($value, string $name): int {
        if ((!is_int($value) && !(is_string($value) && ctype_digit($value))) || (int)$value < 1) {
            self::invalid($name . ' must be a positive integer.');
        }
        return (int)$value;
    }

    private static function nonnegative_int($value, string $name): int {
        if ((!is_int($value) && !(is_string($value) && ctype_digit($value))) || (int)$value < 0) {
            self::invalid($name . ' must be a non-negative integer.');
        }
        return (int)$value;
    }

    private static function format($value): int {
        $value = self::nonnegative_int($value, 'format');
        if (!in_array($value, [(int)FORMAT_MOODLE, (int)FORMAT_HTML, (int)FORMAT_PLAIN, (int)FORMAT_MARKDOWN], true)) {
            self::invalid('Unsupported Moodle text format.');
        }
        return $value;
    }

    private static function write_failed(string $resource, int $id): void {
        throw new \moodle_exception('writefailed', 'local_bosonanceboostunion', '',
            $resource . ' id ' . $id);
    }

    private static function invalid(string $detail): void {
        throw new \invalid_parameter_exception($detail);
    }
}
