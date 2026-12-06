<?php
namespace local_bosonancecoursemanager;

defined('MOODLE_INTERNAL') || die();

class course_structure {
    public static function run(int $courseid, string $templatehash, string $desiredjson,
            bool $dryrun, string $expectedhash): array {
        global $CFG, $DB, $USER;

        require_once($CFG->dirroot . '/course/lib.php');
        require_once($CFG->dirroot . '/course/modlib.php');
        require_once($CFG->libdir . '/resourcelib.php');
        $desired = self::parse_desired($desiredjson);
        $allowusage = ($desired['layout'] ?? '') === 'assessment-years';
        $course = primary_chapter::guard_course($courseid, $dryrun, ['subject', 'assessment'], $allowusage);
        self::require_module_capabilities($course);
        if (!preg_match('/^[0-9a-f]{64}$/D', $templatehash)
                || (!$dryrun && !preg_match('/^[0-9a-f]{64}$/D', $expectedhash))) {
            throw new \moodle_exception('coursestructureinvalid', 'local_bosonancecoursemanager');
        }
        if (!$dryrun && !get_config('local_bosonancecoursemanager', 'enablecoursestructure')) {
            throw new \moodle_exception('coursestructuredisabled', 'local_bosonancecoursemanager');
        }

        $lock = \core\lock\lock_config::get_lock_factory('local_bosonancecoursemanager')
            ->get_lock('course:' . $courseid, 10);
        if (!$lock) {
            throw new \moodle_exception('pilotlock', 'local_bosonancecoursemanager');
        }
        $banklocks = [];
        try {
            $course = primary_chapter::guard_course($courseid, $dryrun, ['subject', 'assessment'], $allowusage);
            self::require_module_capabilities($course);
            $owner = catalog_provenance::owner($courseid);
            if ($desired['course_identity'] !== $owner->identity) {
                throw new \moodle_exception('coursestructureinvalid', 'local_bosonancecoursemanager');
            }
            $chaptergroups = ($desired['layout'] ?? '') === 'chapter-groups';
            $assessmentyears = ($desired['layout'] ?? '') === 'assessment-years';
            if ($assessmentyears) {
                $contexts = assessment_year_structure::bank_contexts($course, $desired);
                foreach ($contexts as $contextid) {
                    $banklock = \core\lock\lock_config::get_lock_factory('local_bosonanceqbank_import')
                        ->get_lock('context_' . $contextid, 10);
                    if (!$banklock) {
                        throw new \moodle_exception('pilotlock', 'local_bosonancecoursemanager');
                    }
                    $banklocks[] = $banklock;
                }
                if ($contexts !== assessment_year_structure::bank_contexts($course, $desired)) {
                    self::conflict();
                }
            }
            $state = $chaptergroups
                ? chapter_group_structure::inspect($course, $owner, $desired)
                : self::inspect($course, $owner, $desired);
            if ($assessmentyears) {
                $state = self::with_assessment_years($course, $owner, $desired, $state);
            }
            $hash = hash('sha256', json_encode(
                [$CFG->wwwroot, (int)$USER->id, $course, $owner, $desired, $state], JSON_THROW_ON_ERROR));
            if ($dryrun) {
                return self::result(true, $hash, $courseid, $state);
            }
            if (!hash_equals($hash, $expectedhash)) {
                throw new \moodle_exception('pilotstale', 'local_bosonancecoursemanager');
            }
            if ($state['blockers']) {
                self::conflict();
            }

            $operations = $state['changes'];
            $transaction = $DB->start_delegated_transaction();
            if ($chaptergroups) {
                chapter_group_structure::apply($course, $owner, $desired, $state);
            } else {
                self::create_missing($course, $owner, $desired, $state);
                if ($assessmentyears) {
                    assessment_year_structure::apply($course, $owner, $desired);
                }
            }
            $state = $chaptergroups
                ? chapter_group_structure::inspect($course, $owner, $desired)
                : self::inspect($course, $owner, $desired);
            if ($assessmentyears) {
                $state = self::with_assessment_years($course, $owner, $desired, $state);
            }
            if ($state['blockers']) {
                self::conflict();
            }
            if (!$chaptergroups) {
                self::reorder($course, $state);
            }
            $state = $chaptergroups
                ? chapter_group_structure::inspect($course, $owner, $desired)
                : self::inspect($course, $owner, $desired);
            if ($assessmentyears) {
                $state = self::with_assessment_years($course, $owner, $desired, $state);
            }
            if ($state['blockers'] || $state['changes']) {
                self::conflict();
            }
            $transaction->allow_commit();
            $state['changes'] = $operations;
            $state['action'] = $operations ? 'applied' : 'keep';
            return self::result(false, $hash, $courseid, $state);
        } finally {
            foreach (array_reverse($banklocks) as $banklock) {
                $banklock->release();
            }
            $lock->release();
        }
    }

    private static function with_assessment_years(
            \stdClass $course, \stdClass $owner, array $desired, array $state): array {
        $years = assessment_year_structure::inspect($course, $owner, $desired);
        $state['assessmentyears'] = $years;
        $state['changes'] = array_values(array_unique(array_merge($state['changes'], $years['changes'])));
        $state['blockers'] = array_values(array_unique(array_merge($state['blockers'], $years['blockers'])));
        $state['action'] = $state['blockers'] ? 'blocked' : ($state['changes'] ? 'apply' : 'keep');
        return $state;
    }

    private static function parse_desired(string $json): array {
        try {
            $desired = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new \moodle_exception('coursestructureinvalid', 'local_bosonancecoursemanager');
        }
        if (!is_array($desired) || array_is_list($desired)
                || array_diff(array_keys($desired), ['course_identity', 'layout', 'sections', 'assessment_sections'])
                || !isset($desired['course_identity'], $desired['sections'], $desired['assessment_sections'])
                || !is_string($desired['course_identity']) || trim($desired['course_identity']) !== $desired['course_identity']
                || (isset($desired['layout'])
                    && !in_array($desired['layout'], ['chapter-groups', 'assessment-years'], true))
                || (!preg_match('/^(neet-ug|jee-main|jee-advanced|wbjee):[a-z0-9-]+:class(11|12):'
                    . '[a-z]+(?:\\+[a-z]+)*$/D', $desired['course_identity'])
                    && !preg_match('/^bosonance-course-[a-z0-9]+(?:-[a-z0-9]+)*$/D', $desired['course_identity']))
                || !is_array($desired['sections']) || !array_is_list($desired['sections'])
                || !is_array($desired['assessment_sections']) || !array_is_list($desired['assessment_sections'])
                || (($desired['layout'] ?? '') !== 'chapter-groups' && count($desired['sections']) > 4)
                || count($desired['assessment_sections']) > 2) {
            throw new \moodle_exception('coursestructureinvalid', 'local_bosonancecoursemanager');
        }

        $seen = [];
        foreach ($desired['sections'] as $section) {
            if (($desired['layout'] ?? '') === 'chapter-groups') {
                if (!is_array($section) || array_is_list($section)
                        || array_diff(array_keys($section), ['id', 'title', 'idnumber', 'groups'])
                        || !isset($section['id'], $section['title'], $section['idnumber'], $section['groups'])
                        || !is_string($section['id']) || trim($section['id']) !== $section['id']
                        || !is_string($section['title']) || trim($section['title']) !== $section['title']
                        || $section['title'] === '' || mb_strlen($section['title']) > 200
                        || !preg_match('/^bcm:chapter:[0-9a-f]{32}$/D', $section['idnumber'])
                        || !is_array($section['groups']) || !array_is_list($section['groups'])
                        || isset($seen[$section['idnumber']])) {
                    throw new \moodle_exception('coursestructureinvalid', 'local_bosonancecoursemanager');
                }
                $seen[$section['idnumber']] = true;
                $groupids = [];
                foreach ($section['groups'] as $group) {
                    if (!is_array($group) || array_is_list($group)
                            || array_diff(array_keys($group), ['id', 'title', 'idnumber', 'activities'])
                            || !isset($group['id'], $group['title'], $group['idnumber'], $group['activities'])
                            || !is_string($group['id']) || !in_array($group['id'], ['notes', 'practice', 'exemplar'], true)
                            || !is_string($group['title'])
                            || $group['title'] !== match ($group['id']) {
                                'notes' => 'Chapter Notes/Tutorials',
                                'practice' => 'Chapter Practice/Mock Tests',
                                'exemplar' => 'NCERT Exemplar Test',
                            }
                            || !preg_match('/^bcm:group:[0-9a-f]{32}$/D', $group['idnumber'])
                            || !is_array($group['activities']) || !array_is_list($group['activities'])
                            || isset($groupids[$group['id']]) || isset($seen[$group['idnumber']])) {
                        throw new \moodle_exception('coursestructureinvalid', 'local_bosonancecoursemanager');
                    }
                    $groupids[$group['id']] = true;
                    $seen[$group['idnumber']] = true;
                    foreach ($group['activities'] as $activity) {
                        if (!is_array($activity) || array_is_list($activity)
                                || array_diff(array_keys($activity), ['idnumber', 'module', 'title'])
                                || !isset($activity['idnumber'], $activity['module'], $activity['title'])
                                || !is_string($activity['idnumber']) || !is_string($activity['module'])
                                || !is_string($activity['title']) || trim($activity['title']) !== $activity['title']
                                || $activity['title'] === '' || mb_strlen($activity['title']) > 255
                                || clean_param($activity['title'], PARAM_TEXT) !== $activity['title']
                                || preg_match('/[\x00-\x1f\x7f]/', $activity['title'])
                                || !self::valid_activity_identity($activity['idnumber'], $activity['module'])
                                || isset($seen[$activity['idnumber']])
                                || ($group['id'] === 'notes'
                                    && !in_array($activity['title'], ['HTML', 'PDF'], true))
                                || ($group['id'] === 'notes' && $activity['module'] !== 'resource')
                                || ($group['id'] !== 'notes' && $activity['module'] !== 'quiz')) {
                            throw new \moodle_exception('coursestructureinvalid', 'local_bosonancecoursemanager');
                        }
                        $seen[$activity['idnumber']] = true;
                    }
                }
                if (array_keys($groupids) !== (($desired['course_identity'] !== ''
                        && str_starts_with($desired['course_identity'], 'bosonance-course-neet-ug-'))
                    ? ['notes', 'practice', 'exemplar'] : ['notes', 'practice'])) {
                    throw new \moodle_exception('coursestructureinvalid', 'local_bosonancecoursemanager');
                }
                continue;
            }
            if (!is_array($section) || array_is_list($section)
                    || array_diff(array_keys($section), ['id', 'title', 'chapters'])
                    || !isset($section['id'], $section['title'], $section['chapters'])
                    || !is_string($section['id']) || !is_string($section['title'])
                    || !is_array($section['chapters']) || !array_is_list($section['chapters'])
                    || !preg_match('/^(biology|physics|chemistry|mathematics)$/D', $section['id'])
                    || $section['title'] !== ucfirst($section['id'])
                    || isset($seen[$section['id']])) {
                throw new \moodle_exception('coursestructureinvalid', 'local_bosonancecoursemanager');
            }
            $seen[$section['id']] = true;
            foreach ($section['chapters'] as $chapter) {
                if (!is_array($chapter) || array_is_list($chapter)
                        || array_diff(array_keys($chapter), ['idnumber', 'title', 'activities'])
                        || !isset($chapter['idnumber'], $chapter['title'], $chapter['activities'])
                        || !is_string($chapter['idnumber']) || !is_string($chapter['title'])
                        || !preg_match('/^bcm:chapter:[0-9a-f]{32}$/D', $chapter['idnumber'])
                        || trim($chapter['title']) !== $chapter['title'] || $chapter['title'] === ''
                        || mb_strlen($chapter['title']) > 200
                        || clean_param($chapter['title'], PARAM_TEXT) !== $chapter['title']
                        || preg_match('/[\x00-\x1f\x7f]/', $chapter['title'])
                        || !is_array($chapter['activities']) || !array_is_list($chapter['activities'])
                        || isset($seen[$chapter['idnumber']])) {
                    throw new \moodle_exception('coursestructureinvalid', 'local_bosonancecoursemanager');
                }
                $seen[$chapter['idnumber']] = true;
                foreach ($chapter['activities'] as $activity) {
                    if (!is_array($activity) || array_is_list($activity)
                            || array_diff(array_keys($activity), ['idnumber', 'module', 'title'])
                            || !isset($activity['idnumber'], $activity['module'], $activity['title'])
                            || !is_string($activity['idnumber']) || !is_string($activity['module'])
                            || !is_string($activity['title']) || trim($activity['title']) !== $activity['title']
                            || $activity['title'] === '' || mb_strlen($activity['title']) > 255
                            || clean_param($activity['title'], PARAM_TEXT) !== $activity['title']
                            || preg_match('/[\x00-\x1f\x7f]/', $activity['title'])
                            || ($activity['module'] === 'resource'
                                && !in_array($activity['title'], ['HTML', 'PDF'], true))
                            || ($activity['module'] === 'label'
                                && $activity['title'] !== 'Chapter Mock Tests')
                            || !self::valid_activity_identity($activity['idnumber'], $activity['module'])
                            || isset($seen[$activity['idnumber']])) {
                        throw new \moodle_exception('coursestructureinvalid', 'local_bosonancecoursemanager');
                    }
                    $seen[$activity['idnumber']] = true;
                }
            }
        }
        foreach ($desired['assessment_sections'] as $section) {
            if (!is_array($section) || array_is_list($section)
                    || array_diff(array_keys($section),
                        ($desired['layout'] ?? '') === 'assessment-years' ? ['id', 'title', 'years'] : ['id', 'title'])
                    || !isset($section['id'], $section['title'])
                    || !is_string($section['id']) || !is_string($section['title'])
                    || !in_array($section['id'], ['full-length-mock-tests', 'previous-year-papers'], true)
                    || $section['title'] !== ($section['id'] === 'full-length-mock-tests'
                        ? 'Full Length Mock Tests' : 'Previous Year Papers')) {
                throw new \moodle_exception('coursestructureinvalid', 'local_bosonancecoursemanager');
            }
        }
        if (($desired['layout'] ?? '') === 'assessment-years') {
            assessment_year_structure::validate($desired);
        }
        return $desired;
    }

    private static function valid_activity_identity(string $idnumber, string $module): bool {
        $expected = [
            'resource' => '/^bcm:tutorial:[0-9a-f]{32}$/D',
            'label' => '/^bcm:label:[0-9a-f]{32}$/D',
            'quiz' => '/^bcm:(?:quiz-pattern|exemplar-quiz):[0-9a-f]{32}$/D',
        ];
        return isset($expected[$module]) && preg_match($expected[$module], $idnumber);
    }

    private static function require_module_capabilities(\stdClass $course): void {
        $context = \context_course::instance($course->id);
        foreach (['resource', 'label', 'quiz', 'subsection'] as $module) {
            if (!course_allowed_module($course, $module)) {
                throw new \moodle_exception('moduledisable', 'error', '', $module);
            }
            require_capability('mod/' . $module . ':addinstance', $context);
        }
    }

    private static function inspect(\stdClass $course, \stdClass $owner, array $desired): array {
        global $DB;

        $identity = explode(':', $owner->identity);
        $exam = $identity[0] ?? '';
        $class = $identity[2] ?? '';
        $expectedsubjects = $exam === 'neet-ug' ? ['biology', 'physics', 'chemistry']
            : (in_array($exam, ['jee-main', 'jee-advanced', 'wbjee'], true)
                ? ['mathematics', 'physics', 'chemistry'] : []);
        $subjectids = array_column($desired['sections'], 'id');
        $expectedassessments = $class === 'class12'
            ? ['full-length-mock-tests', 'previous-year-papers'] : [];
        $validlayout = $expectedsubjects && in_array($class, ['class11', 'class12'], true);
        $catalog = catalog_provenance::course((int)$course->id);
        if ($catalog) {
            $metadata = $catalog['metadata'];
            $expectedsubjects = $metadata['role'] === 'subject' ? [$metadata['subject']] : [];
            $expectedassessments = $metadata['role'] === 'assessment'
                ? ['full-length-mock-tests', 'previous-year-papers'] : [];
            $validlayout = true;
        }
        $assessmentids = array_column($desired['assessment_sections'], 'id');
        $blockers = [];
        if (!$validlayout || $subjectids !== $expectedsubjects || $assessmentids !== $expectedassessments) {
            $blockers[] = 'unsupported-or-mismatched-course-layout';
        }
        $expectedmapkeys = array_merge($expectedsubjects, array_map(
            static fn(string $id): string => 'assessment:' . $id,
            $expectedassessments
        ));
        $mappings = $DB->get_records('local_bcm_subjects', ['courseid' => $course->id]);
        $mappingbykey = [];
        foreach ($mappings as $mapping) {
            $mappingbykey[$mapping->subjectkey] = $mapping;
            if (!in_array($mapping->subjectkey, $expectedmapkeys, true)) {
                $blockers[] = 'unexpected-managed-section-mapping:' . $mapping->subjectkey;
            }
        }

        $sections = [];
        $sectionbykey = [];
        foreach ($desired['sections'] as $item) {
            $sections[] = ['id' => $item['id'], 'title' => $item['title'], 'key' => $item['id']];
        }
        foreach ($desired['assessment_sections'] as $item) {
            $sections[] = ['id' => $item['id'], 'title' => $item['title'],
                'key' => 'assessment:' . $item['id']];
        }
        $sectionids = [];
        foreach ($sections as &$item) {
            $mapping = $mappingbykey[$item['key']] ?? false;
            $section = $mapping ? $DB->get_record('course_sections', ['id' => $mapping->sectionid]) : false;
            if ($mapping && (!$section || (int)$section->course !== (int)$course->id
                    || !(int)$section->section || $section->component !== null || $section->visible
                    || $section->name !== $item['title'])) {
                $blockers[] = 'managed-section-conflict:' . $item['id'];
            } else if (!$mapping) {
                $namesakes = $DB->get_records('course_sections', [
                    'course' => $course->id, 'name' => $item['title'],
                ]);
                if ($namesakes) {
                    $blockers[] = 'unmanaged-section-namesake:' . $item['id'];
                }
            }
            $item['sectionid'] = $section ? (int)$section->id : 0;
            $item['currentposition'] = $section ? (int)$section->section : 0;
            $item['action'] = $section ? 'keep' : 'create';
            $sectionbykey[$item['key']] = $section;
            if ($section) {
                $sectionids[] = (int)$section->id;
            }
        }
        unset($item);
        $ordinary = $DB->get_records('course_sections', ['course' => $course->id, 'component' => null], 'section ASC');
        foreach ($ordinary as $section) {
            if ((int)$section->section === 0) {
                continue;
            }
            if (!in_array((int)$section->id, $sectionids, true)) {
                $blockers[] = 'unmanaged-course-section:' . $section->id;
            }
        }

        $chapterplans = [];
        $activityplans = [];
        foreach ($desired['sections'] as $subject) {
            $subjectrow = $sectionbykey[$subject['id']];
            $subjectsectionid = $subjectrow ? (int)$subjectrow->id : 0;
            $desiredchapterids = [];
            $chaptercmids = [];
            foreach ($subject['chapters'] as $chapter) {
                $desiredchapterids[] = $chapter['idnumber'];
                $matches = module_identity::find((int)$course->id, $chapter['idnumber']);
                $cm = count($matches) === 1 ? reset($matches) : false;
                if (count($matches) > 1 || ($cm && ($DB->get_field('modules', 'name',
                        ['id' => $cm->module], MUST_EXIST) !== 'subsection' || (int)$cm->section !== $subjectsectionid
                        || $cm->visible || $cm->deletioninprogress))) {
                    $blockers[] = 'managed-chapter-conflict:' . $chapter['idnumber'];
                    $cm = false;
                }
                if (!$cm && $subjectsectionid) {
                    $namesake = $DB->record_exists_sql('SELECT 1 FROM {course_modules} cm
                            JOIN {modules} m ON m.id = cm.module
                            JOIN {subsection} s ON s.id = cm.instance
                            WHERE cm.course = ? AND cm.section = ? AND m.name = ? AND s.name = ?',
                        [$course->id, $subjectsectionid, 'subsection', $chapter['title']]);
                    if ($namesake) {
                        $blockers[] = 'unmanaged-chapter-namesake:' . $chapter['idnumber'];
                    }
                }
                $child = $cm ? $DB->get_record('course_sections', [
                    'course' => $course->id, 'component' => 'mod_subsection', 'itemid' => $cm->instance,
                ]) : false;
                $chaptername = $cm ? $DB->get_field('subsection', 'name', [
                    'id' => $cm->instance, 'course' => $course->id,
                ]) : false;
                if ($cm && (!$child || !$child->section || $child->visible
                        || $child->name !== $chapter['title'] || $chaptername !== $chapter['title'])) {
                    $blockers[] = 'managed-chapter-parent-conflict:' . $chapter['idnumber'];
                    $child = false;
                }
                if ($cm) {
                    $chaptercmids[] = (int)$cm->id;
                }
                $chapterplans[] = [
                    'subjectkey' => $subject['id'], 'idnumber' => $chapter['idnumber'],
                    'title' => $chapter['title'], 'cmid' => $cm ? (int)$cm->id : 0,
                    'subjectsectionid' => $subjectsectionid, 'childsectionid' => $child ? (int)$child->id : 0,
                    'action' => $cm ? 'keep' : 'create',
                ];
                if (!$child) {
                    if ($cm) {
                        $blockers[] = 'chapter-child-section-missing:' . $chapter['idnumber'];
                    }
                    if ($chapter['activities']) {
                        foreach ($chapter['activities'] as $activity) {
                            $activityplans[] = [
                                'chapteridnumber' => $chapter['idnumber'], 'idnumber' => $activity['idnumber'],
                                'module' => $activity['module'], 'title' => self::activity_name($chapter, $activity),
                                'cmid' => 0, 'sectionid' => 0, 'action' => 'create',
                            ];
                        }
                    }
                    continue;
                }

                $desiredactivityids = [];
                $activitycmids = [];
                foreach ($chapter['activities'] as $activity) {
                    $name = self::activity_name($chapter, $activity);
                    $desiredactivityids[] = $activity['idnumber'];
                    $moduleid = $DB->get_field('modules', 'id', ['name' => $activity['module']], MUST_EXIST);
                    $matches = module_identity::find((int)$course->id, $activity['idnumber']);
                    $cm = count($matches) === 1 ? reset($matches) : false;
                    $actualname = $cm && (int)$cm->module === (int)$moduleid
                        ? $DB->get_field($activity['module'], 'name', [
                            'id' => $cm->instance, 'course' => $course->id,
                        ]) : false;
                    if (count($matches) > 1 || ($cm && ((int)$cm->module !== (int)$moduleid
                            || (int)$cm->section !== (int)$child->id || $cm->visible || $cm->deletioninprogress
                            || $actualname !== $name))) {
                        $blockers[] = 'managed-activity-conflict:' . $activity['idnumber'];
                        $cm = false;
                    }
                    if ($cm) {
                        $activitycmids[] = (int)$cm->id;
                    }
                    $activityplans[] = [
                        'chapteridnumber' => $chapter['idnumber'], 'idnumber' => $activity['idnumber'],
                        'module' => $activity['module'], 'title' => $name,
                        'cmid' => $cm ? (int)$cm->id : 0, 'sectionid' => (int)$child->id,
                        'action' => $cm ? 'keep' : 'create',
                    ];
                }
                $actualactivities = self::sequence($course->id, (int)$child->id);
                foreach ($actualactivities as $actualcmid) {
                    $actual = $DB->get_record('course_modules', ['id' => $actualcmid, 'course' => $course->id]);
                    if (!$actual || !in_array(module_identity::identity((int)$course->id, $actual),
                            $desiredactivityids, true)) {
                        $blockers[] = 'unmanaged-activity-in-chapter:' . $chapter['idnumber'];
                    }
                }
            }
            if ($subjectsectionid) {
                foreach (self::sequence($course->id, $subjectsectionid) as $actualcmid) {
                    $actual = $DB->get_record('course_modules', ['id' => $actualcmid, 'course' => $course->id]);
                    if (!$actual || !in_array(module_identity::identity((int)$course->id, $actual),
                            $desiredchapterids, true)) {
                        $blockers[] = 'unmanaged-module-in-subject:' . $subject['id'];
                    }
                }
            }
        }

        $sectionorder = array_values(array_filter(array_map(
            static fn(array $item): int => (int)$item['sectionid'],
            $sections
        )));
        $currentsections = array_values(array_map(
            static fn(\stdClass $section): int => (int)$section->id,
            array_filter($ordinary, static fn(\stdClass $section): bool =>
                (int)$section->section > 0 && in_array((int)$section->id, $sectionids, true))
        ));
        $changes = [];
        foreach ($sections as $index => $section) {
            if (!$section['sectionid']) {
                $changes[] = 'create-section:' . $section['id'];
            } else if (($currentsections[$index] ?? 0) !== $section['sectionid']) {
                $changes[] = 'move-section:' . $section['id'];
            }
        }
        foreach ($chapterplans as $chapter) {
            if ($chapter['action'] === 'create') {
                $changes[] = 'create-chapter:' . $chapter['idnumber'];
            }
        }
        foreach ($activityplans as $activity) {
            if ($activity['action'] === 'create') {
                $changes[] = 'create-activity:' . $activity['idnumber'];
            }
        }

        $moduleorders = [];
        foreach ($desired['sections'] as $subject) {
            $subjectrow = $sectionbykey[$subject['id']];
            if ($subjectrow) {
                $moduleorders[] = [
                    'kind' => 'chapters', 'parentid' => (int)$subjectrow->id,
                    'desired' => array_column($subject['chapters'], 'idnumber'),
                    'current' => self::sequence_idnumbers($course->id, (int)$subjectrow->id),
                ];
            }
            foreach ($subject['chapters'] as $chapter) {
                $chapterplan = current(array_filter($chapterplans, static fn(array $item): bool =>
                    $item['idnumber'] === $chapter['idnumber']));
                if ($chapterplan && $chapterplan['childsectionid']) {
                    $moduleorders[] = [
                        'kind' => 'activities', 'parentid' => $chapterplan['childsectionid'],
                        'desired' => array_column($chapter['activities'], 'idnumber'),
                        'current' => self::sequence_idnumbers($course->id, $chapterplan['childsectionid']),
                    ];
                }
            }
        }
        foreach ($moduleorders as $order) {
            if ($order['current'] !== $order['desired']) {
                $changes[] = 'reorder-' . $order['kind'] . ':' . $order['parentid'];
            }
        }
        $blockers = array_values(array_unique($blockers));
        return [
            'sections' => $sections, 'sectionorder' => $sectionorder,
            'chapters' => $chapterplans, 'activities' => $activityplans,
            'moduleorders' => $moduleorders, 'changes' => array_values(array_unique($changes)),
            'blockers' => $blockers,
            'action' => $blockers ? 'blocked' : ($changes ? 'apply' : 'keep'),
        ];
    }

    private static function activity_name(array $chapter, array $activity): string {
        if ($activity['module'] === 'resource') {
            $role = str_starts_with($activity['idnumber'], 'bcm:tutorial:')
                ? (str_ends_with($activity['title'], 'HTML') ? 'HTML' : 'PDF') : '';
            return $chapter['title'] . ' (' . $role . ')';
        }
        return $activity['title'];
    }

    private static function sequence(int $courseid, int $sectionid): array {
        global $DB;

        $sequence = $DB->get_field('course_sections', 'sequence', [
            'course' => $courseid, 'id' => $sectionid,
        ], MUST_EXIST);
        if (!is_string($sequence) || $sequence === '') {
            return [];
        }
        $ids = explode(',', $sequence);
        foreach ($ids as $id) {
            if (!ctype_digit($id) || (int)$id < 1) {
                self::conflict();
            }
        }
        return array_map('intval', $ids);
    }

    private static function sequence_idnumbers(int $courseid, int $sectionid): array {
        global $DB;

        $result = [];
        foreach (self::sequence($courseid, $sectionid) as $cmid) {
            $cm = $DB->get_record('course_modules', ['id' => $cmid, 'course' => $courseid], '*', MUST_EXIST);
            $result[] = module_identity::identity($courseid, $cm);
        }
        return $result;
    }

    private static function create_missing(\stdClass $course, \stdClass $owner, array $desired, array $state): void {
        global $DB;

        foreach ($state['sections'] as $sectionplan) {
            if ($sectionplan['sectionid']) {
                continue;
            }
            $section = course_create_section($course);
            course_update_section($course, $section, ['name' => $sectionplan['title'], 'visible' => 0]);
            $DB->insert_record('local_bcm_subjects', (object)[
                'courseid' => $course->id, 'subjectkey' => $sectionplan['key'], 'sectionid' => $section->id,
            ]);
        }
        $state = self::inspect($course, $owner, $desired);
        if ($state['blockers']) {
            self::conflict();
        }
        foreach ($state['chapters'] as $chapter) {
            if ($chapter['cmid']) {
                continue;
            }
            $subject = $DB->get_record('course_sections', ['id' => $chapter['subjectsectionid']], '*', MUST_EXIST);
            create_module(chapter_pilot::module_data(
                $course->id, (int)$subject->section, 'subsection', $chapter['title'], $chapter['idnumber']));
        }
        $state = self::inspect($course, $owner, $desired);
        if ($state['blockers']) {
            self::conflict();
        }

        foreach ($desired['sections'] as $subject) {
            foreach ($subject['chapters'] as $chapter) {
                $chaptermatches = module_identity::find((int)$course->id, $chapter['idnumber']);
                if (count($chaptermatches) !== 1) {
                    self::conflict();
                }
                $chaptercm = reset($chaptermatches);
                $child = $DB->get_record('course_sections', [
                    'course' => $course->id, 'component' => 'mod_subsection', 'itemid' => $chaptercm->instance,
                ], '*', MUST_EXIST);
                foreach ($chapter['activities'] as $activity) {
                    if (module_identity::find((int)$course->id, $activity['idnumber'])) {
                        continue;
                    }
                    $name = self::activity_name($chapter, $activity);
                    $module = chapter_pilot::module_data(
                        $course->id, (int)$child->section, $activity['module'], $name, $activity['idnumber']);
                    if ($activity['module'] === 'resource') {
                        $module->files = 0;
                        $module->display = RESOURCELIB_DISPLAY_AUTO;
                        $module->printintro = 0;
                    } else if ($activity['module'] === 'label') {
                        $module->introeditor = [
                            'text' => '<p>' . s($name) . '</p>', 'format' => FORMAT_HTML, 'itemid' => 0,
                        ];
                    } else if ($activity['module'] === 'quiz') {
                        $module = chapter_pilot::quiz_data(
                            $course->id, (int)$child->section, $name, $activity['idnumber']);
                    }
                    create_module($module);
                }
            }
        }
    }

    private static function reorder(\stdClass $course, array $state): void {
        global $DB;

        $format = course_get_format($course);
        $previousnumber = 0;
        foreach ($state['sections'] as $section) {
            $record = $DB->get_record('course_sections', ['id' => $section['sectionid']], '*', MUST_EXIST);
            get_fast_modinfo($course, 0, true);
            $modinfo = get_fast_modinfo($course);
            $current = $modinfo->get_section_info((int)$record->section, MUST_EXIST);
            $previous = $modinfo->get_section_info($previousnumber, MUST_EXIST);
            if (!$format->move_section_after($current, $previous)) {
                self::conflict();
            }
            $previousnumber = (int)$DB->get_field('course_sections', 'section', ['id' => $record->id], MUST_EXIST);
        }

        $actions = \core_courseformat\formatactions::cm($course);
        foreach ($state['moduleorders'] as $order) {
            $current = [];
            foreach (self::sequence($course->id, $order['parentid']) as $cmid) {
                $current[] = $cmid;
            }
            $desired = [];
            foreach ($order['desired'] as $idnumber) {
                $matches = module_identity::find((int)$course->id, $idnumber);
                if (count($matches) !== 1) {
                    self::conflict();
                }
                $desired[] = (int)reset($matches)->id;
            }
            for ($index = 0; $index < count($desired); $index++) {
                if (($current[$index] ?? null) === $desired[$index]) {
                    continue;
                }
                $from = array_search($desired[$index], $current, true);
                if ($from === false || !isset($current[$index]) || !$actions->move_before(
                        $desired[$index], $current[$index])) {
                    self::conflict();
                }
                array_splice($current, $from, 1);
                array_splice($current, $index, 0, [$desired[$index]]);
            }
        }
    }

    private static function result(bool $dryrun, string $hash, int $courseid, array $state): array {
        return [
            'dryrun' => $dryrun, 'planhash' => $hash, 'courseid' => $courseid,
            'action' => $state['action'], 'operations' => $state['changes'], 'blockers' => $state['blockers'],
        ];
    }

    private static function conflict(): never {
        throw new \moodle_exception('coursestructureconflict', 'local_bosonancecoursemanager');
    }
}
