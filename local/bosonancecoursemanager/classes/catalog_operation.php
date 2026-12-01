<?php
namespace local_bosonancecoursemanager;

defined('MOODLE_INTERNAL') || die();

/**
 * One reviewed catalog node or enrolment edge. Never adopts an existing object.
 */
class catalog_operation {
    public static function run(string $payload, bool $dryrun = true, string $expectedhash = ''): array {
        global $CFG, $DB, $USER;

        external\access::require_admin();
        site_policy::require_write_host($dryrun);
        $data = self::validate_payload($payload);
        if (!$dryrun && !preg_match('/^[a-f0-9]{64}$/D', $expectedhash)) {
            self::fail('catalogoperationinvalid');
        }
        if (!$dryrun && !get_config('local_bosonancecoursemanager', 'enablecatalogoperations')) {
            self::fail('catalogoperationdisabled');
        }
        require_once($CFG->dirroot . '/course/lib.php');
        require_once($CFG->libdir . '/enrollib.php');
        $factory = \core\lock\lock_config::get_lock_factory('local_bosonancecoursemanager');
        $lock = $factory->get_lock('course-shell-catalog', 10);
        if (!$lock) {
            self::fail('pilotlock');
        }
        $locks = [];
        try {
            $plan = self::plan($data);
            $courseids = $data['kind'] === 'link'
                ? [$plan['source']['record']->id, $plan['target']['record']->id]
                : ($data['kind'] === 'course' && $plan['current'] ? [$plan['current']['record']->id] : []);
            sort($courseids, SORT_NUMERIC);
            foreach (array_unique($courseids) as $courseid) {
                $courselock = $factory->get_lock('course:' . $courseid, 10);
                if (!$courselock) {
                    self::fail('pilotlock');
                }
                $locks[] = $courselock;
            }
            // Re-read under the same per-course locks used by other plugin writers.
            $plan = self::plan($data);
            $hash = hash('sha256', self::encode([$CFG->wwwroot, (int)$USER->id, $data, $plan]));
            $result = ['dryrun' => $dryrun, 'planhash' => $hash, 'action' => $plan['action'],
                'objectid' => $plan['objectid'], 'state' => self::encode($plan)];
            if ($dryrun) {
                return $result;
            }
            if (!hash_equals($hash, $expectedhash)) {
                self::fail('pilotstale');
            }
            $transaction = $DB->start_delegated_transaction();
            if ($plan['action'] !== 'keep') {
                $result['objectid'] = self::write($data, $plan);
            }
            $verified = self::plan($data);
            if ($verified['action'] !== 'keep' || $verified['objectid'] !== $result['objectid']) {
                self::fail('catalogoperationconflict');
            }
            $result['state'] = self::encode($verified);
            $transaction->allow_commit();
            return $result;
        } finally {
            foreach (array_reverse($locks) as $courselock) {
                $courselock->release();
            }
            $lock->release();
        }
    }

    private static function validate_payload(string $payload): array {
        if (strlen($payload) > 262144) {
            self::fail('catalogoperationinvalid');
        }
        try {
            $object = json_decode($payload, false, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            self::fail('catalogoperationinvalid');
        }
        if (!is_object($object)) {
            self::fail('catalogoperationinvalid');
        }
        $data = (array)$object;
        $kind = $data['kind'] ?? '';
        $fields = [
            'category' => ['kind', 'identity', 'idnumber', 'name', 'parentid', 'description'],
            'course' => ['kind', 'identity', 'idnumber', 'shortname', 'fullname', 'categoryid',
                'role', 'exam', 'language', 'deliveryprofile', 'sourceset', 'curriculumclass', 'subject', 'summary', 'general'],
            'link' => ['kind', 'sourceid', 'targetid'],
        ];
        if (!is_string($kind) || !isset($fields[$kind])
                || array_diff(array_keys($data), $fields[$kind]) || array_diff($fields[$kind], array_keys($data))) {
            self::fail('catalogoperationinvalid');
        }
        foreach ($data as $field => $value) {
            if ($field === 'curriculumclass' && ($value === null || in_array($value, [11, 12], true))) {
                continue;
            }
            $reference = in_array($field, ['parentid', 'categoryid', 'sourceid', 'targetid'], true);
            if ($reference && is_int($value) && ($value > 0 || ($field === 'parentid' && $value === 0))) {
                continue;
            }
            if (!is_string($value) || str_contains($value, "\0")) {
                self::fail('catalogoperationinvalid');
            }
        }
        if ($kind === 'link') {
            foreach (['sourceid', 'targetid'] as $field) {
                if (is_string($data[$field])) {
                    self::identity($data[$field], 'course');
                }
            }
            if ($data['sourceid'] === $data['targetid']) {
                self::fail('catalogoperationinvalid');
            }
        } else {
            self::identity($data['identity'], $kind);
            if ($data['identity'] !== $data['idnumber']) {
                self::fail('catalogoperationinvalid');
            }
            $names = $kind === 'category' ? ['name' => 255] : ['shortname' => 100, 'fullname' => 254];
            foreach ($names as $field => $limit) {
                if (trim($data[$field]) !== $data[$field] || $data[$field] === ''
                        || mb_strlen($data[$field]) > $limit || clean_param($data[$field], PARAM_TEXT) !== $data[$field]
                        || preg_match('/[\x00-\x1f\x7f]/', $data[$field])) {
                    self::fail('catalogoperationinvalid');
                }
            }
            if ($kind === 'category') {
                if (is_string($data['parentid']) && $data['parentid'] !== '') {
                    self::identity($data['parentid'], 'category');
                }
            } else {
                if (is_string($data['categoryid'])) {
                    self::identity($data['categoryid'], 'category');
                }
                catalog_provenance::validate(self::metadata($data));
            }
        }
        ksort($data);
        return $data;
    }

    private static function identity(string $identity, string $kind): void {
        if (strlen($identity) > 100
                || !preg_match('/^bosonance-' . $kind . '-[a-z0-9]+(?:-[a-z0-9]+)*$/D', $identity)) {
            self::fail('catalogoperationinvalid');
        }
    }

    private static function plan(array $data): array {
        global $DB;

        if ($data['kind'] === 'link') {
            return self::link_plan($data);
        }
        $kind = $data['kind'];
        $current = self::resolve($kind, $data['identity'], false);
        $parentidentity = $data[$kind === 'category' ? 'parentid' : 'categoryid'];
        $parent = in_array($parentidentity, ['', 0], true)
            ? null : self::reference('category', $parentidentity);
        $parentid = $parent ? (int)$parent['record']->id : 0;
        if ($kind === 'category') {
            $context = $parentid ? \context_coursecat::instance($parentid) : \context_system::instance();
            require_capability('moodle/category:manage', $context);
            $desired = ['name' => $data['name'], 'idnumber' => $data['idnumber'], 'parent' => $parentid,
                'description' => $data['description'], 'descriptionformat' => FORMAT_HTML];
            if ($current) {
                require_capability('moodle/category:manage', \context_coursecat::instance($current['record']->id));
                if ((int)$current['record']->parent !== $parentid) {
                    self::fail('catalogoperationconflict');
                }
            }
            foreach ($DB->get_records('course_categories', ['parent' => $parentid, 'name' => $data['name']]) as $match) {
                if (!$current || (int)$match->id !== (int)$current['record']->id) {
                    self::fail('catalogoperationconflict');
                }
            }
        } else {
            $context = \context_coursecat::instance($parentid);
            require_capability('moodle/course:create', $context);
            $desired = ['fullname' => $data['fullname'], 'shortname' => $data['shortname'],
                'idnumber' => $data['idnumber'], 'category' => $parentid,
                'summary' => $data['summary'], 'summaryformat' => FORMAT_HTML];
            if ($current) {
                self::guard_course($current);
                if ((int)$current['record']->category !== $parentid
                        || $current['owner']->metadata !== self::encode(self::metadata($data))) {
                    self::fail('catalogoperationconflict');
                }
            }
            foreach ($DB->get_records('course', ['shortname' => $data['shortname']]) as $match) {
                if (!$current || (int)$match->id !== (int)$current['record']->id) {
                    self::fail('catalogoperationconflict');
                }
            }
        }
        \core_external\external_api::validate_context($context);
        $action = $current ? 'keep' : 'create';
        if ($current) {
            foreach ($desired as $field => $value) {
                if ((string)$current['record']->$field !== (string)$value) {
                    $action = 'update';
                }
            }
            if ($kind === 'course' && ($current['general']->summary !== $data['general']
                    || (int)$current['general']->summaryformat !== (int)FORMAT_HTML)) {
                $action = 'update';
            }
        }
        return ['action' => $action, 'objectid' => $current ? (int)$current['record']->id : 0,
            'current' => $current, 'parent' => $parent, 'desired' => $desired];
    }

    private static function resolve(string $kind, string $identity, bool $required): ?array {
        global $DB;

        $owner = $DB->get_record('local_bcm_catalog', ['identity' => $identity, 'kind' => $kind]);
        $table = $kind === 'course' ? 'course' : 'course_categories';
        $matches = $DB->get_records($table, ['idnumber' => $identity], 'id');
        if (!$owner && !$matches && !$required) {
            return null;
        }
        if (!$owner || count($matches) !== 1 || (int)reset($matches)->id !== (int)$owner->objectid
                || ($kind === 'course' && (int)$owner->objectid <= SITEID)) {
            self::fail('catalogoperationconflict');
        }
        $record = reset($matches);
        $state = ['record' => $record, 'owner' => $owner];
        if ($kind === 'course') {
            $state['general'] = $DB->get_record('course_sections', ['course' => $record->id, 'section' => 0], '*', MUST_EXIST);
        }
        return $state;
    }

    private static function reference(string $kind, $reference): array {
        global $DB;

        if (is_int($reference)) {
            $owner = $DB->get_record('local_bcm_catalog', ['kind' => $kind, 'objectid' => $reference]);
            if (!$owner) {
                self::fail('catalogoperationconflict');
            }
            $state = self::resolve($kind, $owner->identity, true);
            if ((int)$state['record']->id !== $reference) {
                self::fail('catalogoperationconflict');
            }
            return $state;
        }
        return self::resolve($kind, $reference, true);
    }

    private static function guard_course(array $state): void {
        global $DB;

        $course = $state['record'];
        $context = \context_course::instance($course->id);
        \core_external\external_api::validate_context($context);
        require_capability('moodle/course:update', $context);
        require_capability('moodle/course:changefullname', $context);
        require_capability('moodle/course:changeshortname', $context);
        if ($course->visible || $course->format !== 'topics'
                || $DB->record_exists_sql('SELECT 1 FROM {user_enrolments} ue
                    JOIN {enrol} e ON e.id = ue.enrolid WHERE e.courseid = ?', [$course->id])
                || $DB->record_exists_sql('SELECT 1 FROM {quiz_attempts} qa
                    JOIN {quiz} q ON q.id = qa.quiz WHERE q.course = ?', [$course->id])) {
            self::fail('catalogoperationconflict');
        }
    }

    private static function metadata(array $data): array {
        return array_intersect_key($data, array_flip(catalog_provenance::FIELDS));
    }

    private static function link_plan(array $data): array {
        global $DB;

        $source = self::reference('course', $data['sourceid']);
        $target = self::reference('course', $data['targetid']);
        if ((int)$source['record']->id === (int)$target['record']->id) {
            self::fail('catalogoperationconflict');
        }
        self::guard_course($source);
        self::guard_course($target);
        $smeta = json_decode($source['owner']->metadata, true, 32, JSON_THROW_ON_ERROR);
        $tmeta = json_decode($target['owner']->metadata, true, 32, JSON_THROW_ON_ERROR);
        catalog_provenance::validate($smeta);
        catalog_provenance::validate($tmeta);
        if (($smeta['role'] ?? '') !== 'hub' || !in_array($tmeta['role'] ?? '', ['subject', 'assessment'], true)
                || empty($smeta['exam']) || empty($smeta['language']) || empty($smeta['deliveryprofile'])) {
            self::fail('catalogoperationconflict');
        }
        foreach (['exam', 'language', 'deliveryprofile'] as $field) {
            if (($smeta[$field] ?? null) !== ($tmeta[$field] ?? null)) {
                self::fail('catalogoperationconflict');
            }
        }
        $plugin = enrol_get_plugin('meta');
        if (!enrol_is_enabled('meta') || !$plugin || !$plugin->can_add_instance($target['record']->id)) {
            self::fail('catalogoperationconflict');
        }
        require_capability('enrol/meta:selectaslinked', \context_course::instance($source['record']->id));
        $canonical = ['kind' => 'link', 'sourceid' => $source['owner']->identity,
            'targetid' => $target['owner']->identity];
        $metadata = self::encode($canonical);
        $identity = self::link_identity($canonical);
        $owner = $DB->get_record('local_bcm_catalog', ['kind' => 'link', 'identity' => $identity]);
        $matches = $DB->get_records('enrol', ['enrol' => 'meta', 'courseid' => $target['record']->id,
            'customint1' => $source['record']->id], 'id');
        $current = $matches ? reset($matches) : null;
        if (($owner || $matches) && (!$owner || count($matches) !== 1
                || (int)$current->id !== (int)$owner->objectid
                || (int)$current->status !== ENROL_INSTANCE_ENABLED || (int)$current->customint2 !== 0
                || $owner->metadata !== $metadata)) {
            self::fail('catalogoperationconflict');
        }
        // Include all native edges, even unmanaged/disabled edges, when checking cycles and hashing.
        $edges = array_values($DB->get_records('enrol', ['enrol' => 'meta'], 'id'));
        $queue = [(int)$target['record']->id];
        $seen = [];
        while ($queue) {
            $node = array_pop($queue);
            if ($node === (int)$source['record']->id) {
                self::fail('catalogoperationconflict');
            }
            if (isset($seen[$node])) {
                continue;
            }
            $seen[$node] = true;
            foreach ($edges as $edge) {
                if ((int)$edge->customint1 === $node) {
                    $queue[] = (int)$edge->courseid;
                }
            }
        }
        return ['action' => $current ? 'keep' : 'create', 'objectid' => $current ? (int)$current->id : 0,
            'source' => $source, 'target' => $target, 'current' => $current, 'owner' => $owner ?: null,
            'edges' => $edges, 'identity' => $identity, 'metadata' => $metadata];
    }

    private static function link_identity(array $data): string {
        return 'link-' . hash('sha256', self::encode([$data['sourceid'], $data['targetid']]));
    }

    private static function write(array $data, array $plan): int {
        global $DB;

        $kind = $data['kind'];
        $id = $plan['objectid'];
        if ($kind === 'link') {
            // Moodle stores the instance on the recipient, pointing back to the enrolling hub.
            $id = enrol_get_plugin('meta')->add_instance($plan['target']['record'], [
                'customint1' => (int)$plan['source']['record']->id, 'customint2' => 0,
                'status' => ENROL_INSTANCE_ENABLED,
            ]);
            if (!$id) {
                self::fail('catalogoperationconflict');
            }
        } else if ($kind === 'category') {
            if ($id) {
                \core_course_category::get($id)->update((object)$plan['desired']);
            } else {
                $id = (int)\core_course_category::create((object)$plan['desired'])->id;
            }
        } else {
            if ($id) {
                update_course((object)(['id' => $id] + $plan['desired']));
            } else {
                $course = create_course((object)($plan['desired'] + ['visible' => 0, 'format' => 'topics']));
                $id = (int)$course->id;
            }
            $section = $DB->get_record('course_sections', ['course' => $id, 'section' => 0], '*', MUST_EXIST);
            course_update_section($id, $section, ['summary' => $data['general'], 'summaryformat' => FORMAT_HTML]);
        }
        if ($plan['action'] === 'create') {
            $DB->insert_record('local_bcm_catalog', (object)[
                'kind' => $kind, 'identity' => $kind === 'link' ? $plan['identity'] : $data['identity'],
                'objectid' => $id, 'metadata' => $kind === 'link' ? $plan['metadata'] : self::encode(self::metadata($data)),
            ]);
        }
        return (int)$id;
    }

    private static function encode($value): string {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private static function fail(string $code): void {
        throw new \moodle_exception($code, 'local_bosonancecoursemanager');
    }
}
