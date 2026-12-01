<?php
namespace local_bosonancecoursemanager;

defined('MOODLE_INTERNAL') || die();

class catalog_entity {
    private const COURSEFIELDS = [
        'fullname', 'shortname', 'categoryid', 'idnumber', 'summary', 'summaryformat', 'format',
        'showgrades', 'newsitems', 'startdate', 'enddate', 'numsections', 'maxbytes', 'showreports',
        'visible', 'hiddensections', 'groupmode', 'groupmodeforce', 'defaultgroupingid',
        'enablecompletion', 'completionnotify', 'lang', 'forcetheme', 'courseformatoptions', 'customfields',
    ];

    private const CATEGORYFIELDS = [
        'name', 'idnumber', 'parent', 'description', 'descriptionformat', 'theme', 'visible',
    ];

    public static function inspect(string $entitytype, int $entityid): array {
        external\access::require_admin();
        if ($entityid <= 0 || ($entitytype === 'course' && $entityid <= SITEID)
                || !in_array($entitytype, ['course', 'category'], true)) {
            throw new \moodle_exception('catalogcrudinvalid', 'local_bosonancecoursemanager');
        }
        $snapshot = self::snapshot($entitytype, $entityid);
        $context = $entitytype === 'course'
            ? \context_course::instance($entityid, MUST_EXIST)
            : \context_coursecat::instance($entityid, MUST_EXIST);
        \core_external\external_api::validate_context($context);
        if ($entitytype === 'course') {
            require_capability('moodle/course:update', $context);
        } else {
            require_capability('moodle/category:manage', $context);
        }
        return [
            'entitytype' => $entitytype,
            'entityid' => $entityid,
            'snapshotjson' => self::encode($snapshot),
        ];
    }

    public static function run(string $entitytype, string $operation, int $entityid, string $expectedname,
            string $expectedidnumber, string $fieldsjson, bool $dryrun, string $expectedhash,
            bool $confirm, bool $allowpopulated, bool $allowunmanaged): array {
        global $CFG, $DB, $USER;

        external\access::require_admin();
        site_policy::require_write_host($dryrun);
        if (!in_array($entitytype, ['course', 'category'], true)
                || !in_array($operation, ['create', 'update', 'delete'], true)
                || ($operation === 'create' && ($entityid !== 0 || $expectedname !== '' || $expectedidnumber !== ''))
                || ($operation !== 'create' && ($entityid <= 0 || trim($expectedname) !== $expectedname
                    || $expectedname === '' || trim($expectedidnumber) !== $expectedidnumber))
                || ($entitytype === 'course' && $operation !== 'create' && $entityid <= SITEID)
                || strlen($fieldsjson) > 131072
                || (!$dryrun && !preg_match('/^[0-9a-f]{64}$/D', $expectedhash))
                || ($operation === 'delete' && $fieldsjson !== '{}')
                || ($operation !== 'delete' && ($allowpopulated || $allowunmanaged))
                || ($entitytype !== 'course' && $allowunmanaged)) {
            throw new \moodle_exception('catalogcrudinvalid', 'local_bosonancecoursemanager');
        }
        if (!$dryrun && !get_config('local_bosonancecoursemanager', 'enablecoursecategorycrud')) {
            throw new \moodle_exception('catalogcruddisabled', 'local_bosonancecoursemanager');
        }
        $fields = self::decode_fields($fieldsjson);
        if (($operation === 'delete' && $fields)
                || ($operation !== 'delete' && !$fields)) {
            throw new \moodle_exception('catalogcrudinvalid', 'local_bosonancecoursemanager');
        }

        $factory = \core\lock\lock_config::get_lock_factory('local_bosonancecoursemanager');
        $cataloglock = $factory->get_lock('course-shell-catalog', 10);
        if (!$cataloglock) {
            throw new \moodle_exception('pilotlock', 'local_bosonancecoursemanager');
        }
        $courselock = null;
        try {
            if ($entitytype === 'course' && $operation !== 'create') {
                $courselock = $factory->get_lock('course:' . $entityid, 10);
                if (!$courselock) {
                    throw new \moodle_exception('pilotlock', 'local_bosonancecoursemanager');
                }
            }
            $current = $operation === 'create' ? null : self::snapshot($entitytype, $entityid);
            if ($current !== null) {
                self::validate_identity($entitytype, $current, $expectedname, $expectedidnumber);
                self::require_entity_capabilities($entitytype, $operation, $entityid, $fields, $current);
            }
            $fields = self::validate_fields($entitytype, $operation, $entityid, $fields, $current);
            if ($operation === 'create') {
                self::require_create_capability($entitytype, $fields);
            }
            $impact = $operation === 'delete'
                ? self::deletion_impact($entitytype, $entityid, $allowunmanaged)
                : ['requiresacknowledgement' => false, 'modulecount' => 0, 'enrolmentcount' => 0, 'attemptcount' => 0];
            $planhash = hash('sha256', self::encode([
                'site' => $CFG->wwwroot,
                'user' => (int)$USER->id,
                'entitytype' => $entitytype,
                'operation' => $operation,
                'entityid' => $entityid,
                'expectedname' => $expectedname,
                'expectedidnumber' => $expectedidnumber,
                'current' => $current,
                'fields' => $fields,
                'impact' => $impact,
                'modulemappings' => $operation === 'delete' && $entitytype === 'course'
                    ? array_values($DB->get_records('local_bcm_modules', ['courseid' => $entityid], 'id')) : [],
                'allowpopulated' => $allowpopulated,
                'allowunmanaged' => $allowunmanaged,
            ]));
            $result = [
                'dryrun' => $dryrun,
                'planhash' => $planhash,
                'entitytype' => $entitytype,
                'operation' => $operation,
                'entityid' => $entityid,
                'action' => $operation,
                'fieldsjson' => self::encode($fields),
                'snapshotjson' => $current === null ? '{}' : self::encode($current),
                'requiresacknowledgement' => $impact['requiresacknowledgement'],
                'modulecount' => $impact['modulecount'],
                'enrolmentcount' => $impact['enrolmentcount'],
                'attemptcount' => $impact['attemptcount'],
            ];
            if ($dryrun) {
                return $result;
            }
            if (!hash_equals($planhash, $expectedhash)) {
                throw new \moodle_exception('pilotstale', 'local_bosonancecoursemanager');
            }
            if (!$confirm) {
                throw new \moodle_exception('catalogcrudapproval', 'local_bosonancecoursemanager');
            }
            if ($impact['requiresacknowledgement'] && !$allowpopulated) {
                throw new \moodle_exception('manageddeletepopulated', 'local_bosonancecoursemanager');
            }
            if ($operation === 'create') {
                $result['entityid'] = self::create_entity($entitytype, $fields);
            } else if ($operation === 'update') {
                self::update_entity($entitytype, $entityid, $fields);
            } else {
                self::delete_entity($entitytype, $entityid);
            }
            $result['dryrun'] = false;
            $result['action'] = $operation;
            $result['snapshotjson'] = $operation === 'delete'
                ? '{}' : self::encode(self::snapshot($entitytype, $result['entityid']));
            return $result;
        } finally {
            if ($courselock) {
                $courselock->release();
            }
            $cataloglock->release();
        }
    }

    private static function snapshot(string $entitytype, int $entityid): array {
        global $DB;

        if ($entitytype === 'course') {
            $record = $DB->get_record('course', ['id' => $entityid], '*', MUST_EXIST);
            $customfields = [];
            $handler = \core_course\customfield\course_handler::create();
            foreach ($handler->get_instance_data($entityid, true) as $data) {
                $customfields[$data->get_field()->get('shortname')] = $data->get_value();
            }
            return ['record' => $record, 'customfields' => $customfields];
        }
        return ['record' => $DB->get_record('course_categories', ['id' => $entityid], '*', MUST_EXIST)];
    }

    private static function validate_identity(
            string $entitytype, array $snapshot, string $expectedname, string $expectedidnumber): void {
        $record = $snapshot['record'];
        $namefield = $entitytype === 'course' ? 'fullname' : 'name';
        if ((string)$record->$namefield !== $expectedname || (string)$record->idnumber !== $expectedidnumber) {
            throw new \moodle_exception('catalogcrudconflict', 'local_bosonancecoursemanager');
        }
    }

    private static function validate_fields(
            string $entitytype, string $operation, int $entityid, array $fields, ?array $current): array {
        global $CFG;

        if ($operation === 'delete') {
            return [];
        }
        $allowed = $entitytype === 'course' ? self::COURSEFIELDS : self::CATEGORYFIELDS;
        if (array_diff(array_keys($fields), $allowed)) {
            throw new \moodle_exception('catalogcrudinvalid', 'local_bosonancecoursemanager');
        }
        if ($entitytype === 'course') {
            require_once($CFG->dirroot . '/course/externallib.php');
            if ($operation === 'update') {
                $fields['id'] = $entityid;
                $params = \core_course_external::update_courses_parameters();
            } else {
                $params = \core_course_external::create_courses_parameters();
            }
            $validated = \core_course_external::validate_parameters($params, ['courses' => [$fields]]);
            $fields = $validated['courses'][0];
            unset($fields['id']);
            if (isset($fields['customfields'])) {
                self::validate_course_customfields(
                    $fields['customfields'],
                    $operation === 'create' ? (int)$fields['categoryid'] : $entityid,
                    $operation === 'create');
            }
            return $fields;
        }

        if ($operation === 'create' && !isset($fields['name'])) {
            throw new \moodle_exception('catalogcrudinvalid', 'local_bosonancecoursemanager');
        }
        foreach (['name', 'idnumber', 'description'] as $field) {
            if (array_key_exists($field, $fields) && !is_string($fields[$field])) {
                throw new \moodle_exception('catalogcrudinvalid', 'local_bosonancecoursemanager');
            }
        }
        if (array_key_exists('name', $fields) && (trim($fields['name']) === '' || mb_strlen($fields['name']) > 255
                || clean_param($fields['name'], PARAM_TEXT) !== $fields['name'])) {
            throw new \moodle_exception('catalogcrudinvalid', 'local_bosonancecoursemanager');
        }
        if (array_key_exists('idnumber', $fields) && mb_strlen($fields['idnumber']) > 100) {
            throw new \moodle_exception('catalogcrudinvalid', 'local_bosonancecoursemanager');
        }
        if (array_key_exists('parent', $fields) && (!is_int($fields['parent']) || $fields['parent'] < 0)) {
            throw new \moodle_exception('catalogcrudinvalid', 'local_bosonancecoursemanager');
        }
        if (array_key_exists('visible', $fields) && !in_array($fields['visible'], [0, 1], true)) {
            throw new \moodle_exception('catalogcrudinvalid', 'local_bosonancecoursemanager');
        }
        if (array_key_exists('theme', $fields) && (empty($CFG->allowcategorythemes)
                || !is_string($fields['theme']) || clean_param($fields['theme'], PARAM_THEME) !== $fields['theme'])) {
            throw new \moodle_exception('catalogcrudinvalid', 'local_bosonancecoursemanager');
        }
        if (array_key_exists('descriptionformat', $fields)) {
            $fields['descriptionformat'] = \core_external\util::validate_format($fields['descriptionformat']);
        }
        if ($operation === 'create' && !isset($fields['parent'])) {
            $fields['parent'] = 0;
        }
        $parentid = $fields['parent'] ?? ($current['record']->parent ?? 0);
        if ($parentid > 0) {
            \core_course_category::get($parentid, MUST_EXIST);
        }
        return $fields;
    }

    private static function validate_course_customfields(array $customfields, int $contextid, bool $creating): void {
        $handler = \core_course\customfield\course_handler::create();
        if ($creating) {
            $parent = \context_coursecat::instance($contextid, MUST_EXIST);
            $handler->set_parent_context($parent);
        }
        $fields = [];
        foreach ($handler->get_fields() as $field) {
            $fields[$field->get('shortname')] = $field;
        }
        foreach ($customfields as $customfield) {
            if (!isset($fields[$customfield['shortname']])
                    || !$handler->can_edit($fields[$customfield['shortname']], $creating ? 0 : $contextid)) {
                throw new \moodle_exception('catalogcrudinvalid', 'local_bosonancecoursemanager');
            }
        }
    }

    private static function require_entity_capabilities(
            string $entitytype, string $operation, int $entityid, array $fields, array $snapshot): void {
        if ($entitytype === 'course') {
            $context = \context_course::instance($entityid, MUST_EXIST);
            \core_external\external_api::validate_context($context);
            require_capability('moodle/course:update', $context);
            $capabilities = [
                'fullname' => 'moodle/course:changefullname',
                'shortname' => 'moodle/course:changeshortname',
                'idnumber' => 'moodle/course:changeidnumber',
                'summary' => 'moodle/course:changesummary',
                'summaryformat' => 'moodle/course:changesummary',
                'visible' => 'moodle/course:visibility',
                'lang' => 'moodle/course:setforcedlanguage',
                'categoryid' => 'moodle/course:changecategory',
            ];
            foreach ($capabilities as $field => $capability) {
                $recordfield = $field === 'categoryid' ? 'category' : $field;
                if (array_key_exists($field, $fields) && $fields[$field] != $snapshot['record']->$recordfield) {
                    require_capability($capability, $context);
                }
            }
            return;
        }

        $context = \context_coursecat::instance($entityid, MUST_EXIST);
        \core_external\external_api::validate_context($context);
        require_capability('moodle/category:manage', $context);
        if (isset($fields['parent']) && (int)$fields['parent'] !== (int)$snapshot['record']->parent) {
            $parentcontext = $fields['parent'] ? \context_coursecat::instance($fields['parent'], MUST_EXIST)
                : \context_system::instance();
            \core_external\external_api::validate_context($parentcontext);
            require_capability('moodle/category:manage', $parentcontext);
        }
    }

    private static function require_create_capability(string $entitytype, array $fields): void {
        if ($entitytype === 'course') {
            $context = \context_coursecat::instance((int)$fields['categoryid'], MUST_EXIST);
            \core_external\external_api::validate_context($context);
            require_capability('moodle/course:create', $context);
            return;
        }
        $parentid = (int)($fields['parent'] ?? 0);
        $context = $parentid ? \context_coursecat::instance($parentid, MUST_EXIST) : \context_system::instance();
        \core_external\external_api::validate_context($context);
        require_capability('moodle/category:manage', $context);
    }

    private static function deletion_impact(string $entitytype, int $entityid, bool $allowunmanaged): array {
        global $DB;

        if ($entitytype === 'category') {
            $coursecount = $DB->count_records('course', ['category' => $entityid]);
            $childcount = $DB->count_records('course_categories', ['parent' => $entityid]);
            $contextid = \context_coursecat::instance($entityid, MUST_EXIST)->id;
            $cohortcount = $DB->get_manager()->table_exists('cohort')
                ? $DB->count_records('cohort', ['contextid' => $contextid]) : 0;
            $questioncategorycount = $DB->count_records('question_categories', ['contextid' => $contextid]);
            $contentcount = $DB->get_manager()->table_exists('contentbank_content')
                ? $DB->count_records('contentbank_content', ['contextid' => $contextid]) : 0;
            $eventcount = $DB->count_records('event', ['categoryid' => $entityid])
                + $DB->count_records('event_subscriptions', ['categoryid' => $entityid]);
            if ($coursecount || $childcount || $cohortcount || $questioncategorycount || $contentcount || $eventcount) {
                throw new \moodle_exception('catalogcrudcategorynotempty', 'local_bosonancecoursemanager');
            }
            return ['requiresacknowledgement' => false, 'modulecount' => 0, 'enrolmentcount' => 0, 'attemptcount' => 0];
        }

        $course = $DB->get_record('course', ['id' => $entityid], '*', MUST_EXIST);
        $owner = $DB->get_record('local_bcm_courses', ['courseid' => $entityid]);
        $adoption = $DB->get_record('local_bcm_adoptions', ['courseid' => $entityid]);
        $managed = $owner && course_adoption::matches($course, $owner)
            && (!$adoption || $owner->ownership === 'adopted');
        if (!$managed && !$allowunmanaged) {
            throw new \moodle_exception('catalogcrudunmanaged', 'local_bosonancecoursemanager');
        }
        $modulecount = (int)$DB->count_records('course_modules', ['course' => $entityid]);
        $enrolmentcount = (int)$DB->count_records_sql(
            'SELECT COUNT(ue.id) FROM {user_enrolments} ue JOIN {enrol} e ON e.id = ue.enrolid WHERE e.courseid = ?',
            [$entityid]);
        $attemptcount = (int)$DB->count_records_sql(
            'SELECT COUNT(qa.id) FROM {quiz_attempts} qa JOIN {quiz} q ON q.id = qa.quiz WHERE q.course = ?',
            [$entityid]);
        if ($course->id == SITEID || !can_delete_course($entityid)) {
            throw new \moodle_exception('catalogcrudconflict', 'local_bosonancecoursemanager');
        }
        $context = \context_course::instance($entityid, MUST_EXIST);
        \core_external\external_api::validate_context($context);
        require_capability('moodle/course:delete', $context);
        return [
            'requiresacknowledgement' => $modulecount > 0 || $enrolmentcount > 0 || $attemptcount > 0,
            'modulecount' => $modulecount,
            'enrolmentcount' => $enrolmentcount,
            'attemptcount' => $attemptcount,
        ];
    }

    private static function create_entity(string $entitytype, array $fields): int {
        global $CFG;

        if ($entitytype === 'course') {
            require_once($CFG->dirroot . '/course/externallib.php');
            $created = \core_course_external::create_courses([$fields]);
            if (count($created) !== 1 || empty($created[0]['id'])) {
                throw new \moodle_exception('catalogcrudconflict', 'local_bosonancecoursemanager');
            }
            return (int)$created[0]['id'];
        }
        $category = \core_course_category::create((object)$fields);
        return (int)$category->id;
    }

    private static function update_entity(string $entitytype, int $entityid, array $fields): void {
        global $CFG, $DB;

        $transaction = $DB->start_delegated_transaction();
        if ($entitytype === 'course') {
            require_once($CFG->dirroot . '/course/externallib.php');
            $fields['id'] = $entityid;
            $result = \core_course_external::update_courses([$fields]);
            if (!empty($result['warnings'])) {
                throw new \moodle_exception('catalogcrudconflict', 'local_bosonancecoursemanager');
            }
        } else {
            $category = \core_course_category::get($entityid, MUST_EXIST);
            $category->update($fields);
        }
        $transaction->allow_commit();
    }

    private static function delete_entity(string $entitytype, int $entityid): void {
        global $CFG, $DB;

        if ($entitytype === 'category') {
            $category = \core_course_category::get($entityid, MUST_EXIST);
            $transaction = $DB->start_delegated_transaction();
            $category->delete_full(false);
            if ($DB->record_exists('course_categories', ['id' => $entityid])) {
                throw new \moodle_exception('catalogcrudconflict', 'local_bosonancecoursemanager');
            }
            $transaction->allow_commit();
            return;
        }
        require_once($CFG->dirroot . '/course/lib.php');
        $course = $DB->get_record('course', ['id' => $entityid], '*', MUST_EXIST);
        $transaction = $DB->start_delegated_transaction();
        $DB->delete_records('local_bcm_modules', ['courseid' => $entityid]);
        $DB->delete_records('local_bcm_subjects', ['courseid' => $entityid]);
        $DB->delete_records('local_bcm_adoptions', ['courseid' => $entityid]);
        $DB->delete_records('local_bcm_courses', ['courseid' => $entityid]);
        if (!delete_course($course, false, false) || $DB->record_exists('course', ['id' => $entityid])) {
            throw new \moodle_exception('catalogcrudconflict', 'local_bosonancecoursemanager');
        }
        fix_course_sortorder();
        $transaction->allow_commit();
    }

    private static function decode_fields(string $fieldsjson): array {
        if (trim($fieldsjson) === '' || !str_starts_with(ltrim($fieldsjson), '{')) {
            throw new \moodle_exception('catalogcrudinvalid', 'local_bosonancecoursemanager');
        }
        try {
            $fields = json_decode($fieldsjson, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new \moodle_exception('catalogcrudinvalid', 'local_bosonancecoursemanager');
        }
        if (!is_array($fields) || (array_is_list($fields) && $fields !== [])) {
            throw new \moodle_exception('catalogcrudinvalid', 'local_bosonancecoursemanager');
        }
        return $fields;
    }

    private static function encode($value): string {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
