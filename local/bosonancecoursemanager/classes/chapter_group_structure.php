<?php
namespace local_bosonancecoursemanager;

defined('MOODLE_INTERNAL') || die();

class chapter_group_structure {
    private const GROUP_TITLES = [
        'notes' => 'Chapter Notes/Tutorials',
        'practice' => 'Chapter Practice/Mock Tests',
        'exemplar' => 'NCERT Exemplar Test',
    ];

    public static function inspect(\stdClass $course, \stdClass $owner, array $desired,
            bool $migrationinprogress = false): array {
        global $DB;

        $catalog = catalog_provenance::course((int)$course->id, ['subject']);
        if (!$catalog || $catalog['owner']->identity !== $owner->identity) {
            self::conflict();
        }
        $metadata = $catalog['metadata'];
        $subjectkey = $metadata['subject'];
        $language = catalog_provenance::language($metadata);
        $expectedgroupids = $metadata['exam'] === 'neet-ug' ? ['notes', 'practice', 'exemplar'] : ['notes', 'practice'];
        $blockers = [];

        $subjectmaps = $DB->get_records('local_bcm_subjects', ['courseid' => $course->id]);
        $legacysubject = false;
        foreach ($subjectmaps as $subjectmap) {
            if ($subjectmap->subjectkey === $subjectkey) {
                $legacysubject = $subjectmap;
                break;
            }
        }
        if (count($subjectmaps) > ($legacysubject ? 1 : 0)) {
            $blockers[] = 'unexpected-subject-section-mapping';
        }
        $legacysection = $legacysubject
            ? $DB->get_record('course_sections', ['id' => $legacysubject->sectionid]) : false;
        if ($legacysubject && (!$legacysection || (int)$legacysection->course !== (int)$course->id
                || !(int)$legacysection->section || $legacysection->component !== null
                || $legacysection->visible || $legacysection->name !== ucfirst($subjectkey))) {
            $blockers[] = 'legacy-subject-section-conflict';
            $legacysection = false;
        }

        $chaptermappings = $DB->get_records('local_bcm_chapters', ['courseid' => $course->id]);
        $chaptermappingbyidentity = [];
        foreach ($chaptermappings as $mapping) {
            $chaptermappingbyidentity[$mapping->identity] = $mapping;
        }
        $desiredchapterids = array_column($desired['sections'], 'idnumber');
        foreach ($chaptermappingbyidentity as $identity => $mapping) {
            if (!in_array($identity, $desiredchapterids, true)) {
                $blockers[] = 'unexpected-managed-chapter-section:' . $identity;
            }
        }

        $chapterplans = [];
        $activityplans = [];
        $knownlegacyids = [];
        $knownsectionids = [];
        foreach ($desired['sections'] as $chapter) {
            $chapteridentity = $chapter['idnumber'];
            $sourceidentity = $chapter['id'];
            [, $chapterlanguage] = catalog_provenance::chapter((int)$course->id, $sourceidentity);
            $expectedchapteridentity = 'bcm:chapter:' . substr(
                hash('sha256', $sourceidentity . ':' . $chapterlanguage), 0, 32);
            if ($chapterlanguage !== $language || $expectedchapteridentity !== $chapteridentity) {
                $blockers[] = 'chapter-identity-mismatch:' . $chapteridentity;
            }

            $mapping = $chaptermappingbyidentity[$chapteridentity] ?? false;
            $section = $mapping ? $DB->get_record('course_sections', ['id' => $mapping->sectionid]) : false;
            if ($mapping && (!$section || (int)$section->course !== (int)$course->id
                    || !(int)$section->section || $section->component !== null || $section->visible
                    || $section->name !== $chapter['title'])) {
                $blockers[] = 'managed-chapter-section-conflict:' . $chapteridentity;
                $section = false;
            } else if (!$mapping) {
                $namesakes = $DB->get_records('course_sections', [
                    'course' => $course->id, 'name' => $chapter['title'], 'component' => null,
                ]);
                foreach ($namesakes as $candidate) {
                    if ((int)$candidate->section !== 0
                            && (!$legacysection || (int)$candidate->id !== (int)$legacysection->id)) {
                        $blockers[] = 'unmanaged-chapter-section-namesake:' . $chapteridentity;
                    }
                }
            }
            if ($section) {
                $knownsectionids[] = (int)$section->id;
            }

            $oldmatches = module_identity::find((int)$course->id, $chapteridentity);
            $oldcm = count($oldmatches) === 1 ? reset($oldmatches) : false;
            $oldchild = false;
            // Only apply() may inspect the temporary dual mapping created within its transaction.
            if (count($oldmatches) > 1 || ($oldcm && (
                    $DB->get_field('modules', 'name', ['id' => $oldcm->module], MUST_EXIST) !== 'subsection'
                    || !$legacysection || (int)$oldcm->section !== (int)$legacysection->id
                    || $oldcm->visible || $oldcm->deletioninprogress
                    || ($mapping && !$migrationinprogress)))) {
                $blockers[] = 'legacy-chapter-module-conflict:' . $chapteridentity;
                $oldcm = false;
            }
            if ($oldcm) {
                $oldchild = $DB->get_record('course_sections', [
                    'course' => $course->id, 'component' => 'mod_subsection', 'itemid' => $oldcm->instance,
                ]);
                if (!$oldchild || !$oldchild->section || $oldchild->visible
                        || $oldchild->name !== $chapter['title']
                        || $DB->get_field('subsection', 'name', ['id' => $oldcm->instance]) !== $chapter['title']) {
                    $blockers[] = 'legacy-chapter-child-conflict:' . $chapteridentity;
                    $oldchild = false;
                }
                $knownlegacyids[] = $chapteridentity;
            }

            $groups = [];
            $groupids = [];
            foreach ($chapter['groups'] as $group) {
                $groupidentity = 'bcm:group:' . substr(
                    hash('sha256', $sourceidentity . ':' . $language . ':' . $group['id']), 0, 32);
                if ($group['idnumber'] !== $groupidentity || !isset(self::GROUP_TITLES[$group['id']])
                        || $group['title'] !== self::GROUP_TITLES[$group['id']]
                        || in_array($group['id'], $groupids, true)) {
                    $blockers[] = 'chapter-group-identity-mismatch:' . $group['idnumber'];
                }
                $groupids[] = $group['id'];
                $matches = module_identity::find((int)$course->id, $groupidentity);
                $cm = count($matches) === 1 ? reset($matches) : false;
                $child = false;
                if (count($matches) > 1 || ($cm && (
                        $DB->get_field('modules', 'name', ['id' => $cm->module], MUST_EXIST) !== 'subsection'
                        || !$section || (int)$cm->section !== (int)$section->id
                        || $cm->visible || $cm->deletioninprogress))) {
                    $blockers[] = 'managed-chapter-group-conflict:' . $groupidentity;
                    $cm = false;
                }
                if ($cm) {
                    $child = $DB->get_record('course_sections', [
                        'course' => $course->id, 'component' => 'mod_subsection', 'itemid' => $cm->instance,
                    ]);
                    if (!$child || !$child->section || $child->visible
                            || $child->name !== $group['title']
                            || $DB->get_field('subsection', 'name', ['id' => $cm->instance]) !== $group['title']) {
                        $blockers[] = 'managed-chapter-group-child-conflict:' . $groupidentity;
                        $child = false;
                    }
                } else if ($section) {
                    $namesake = $DB->record_exists_sql('SELECT 1 FROM {course_modules} cm
                            JOIN {modules} m ON m.id = cm.module
                            JOIN {subsection} s ON s.id = cm.instance
                            WHERE cm.course = ? AND cm.section = ? AND m.name = ? AND s.name = ?',
                        [$course->id, $section->id, 'subsection', $group['title']]);
                    if ($namesake) {
                        $blockers[] = 'unmanaged-chapter-group-namesake:' . $groupidentity;
                    }
                }
                $groups[] = [
                    'id' => $group['id'], 'idnumber' => $groupidentity, 'title' => $group['title'],
                    'cmid' => $cm ? (int)$cm->id : 0, 'sectionid' => $child ? (int)$child->id : 0,
                    'action' => $cm ? 'keep' : 'create',
                    'activities' => $group['activities'],
                ];
            }
            if ($groupids !== $expectedgroupids) {
                $blockers[] = 'unsupported-chapter-group-layout:' . $chapteridentity;
            }
            if ($section) {
                $expectedgroupidentities = array_column($groups, 'idnumber');
                foreach ($DB->get_records('course_modules', [
                    'course' => $course->id, 'section' => $section->id,
                ]) as $cm) {
                    if (!in_array(module_identity::identity((int)$course->id, $cm),
                            $expectedgroupidentities, true)) {
                        $blockers[] = 'unmanaged-module-in-chapter-section:' . $cm->id;
                    }
                }
            }

            $chapterplans[] = [
                'id' => $sourceidentity, 'idnumber' => $chapteridentity, 'title' => $chapter['title'],
                'sectionid' => $section ? (int)$section->id : 0, 'action' => $section ? 'keep' : 'create',
                'legacycmid' => $oldcm ? (int)$oldcm->id : 0,
                'legacychildid' => $oldchild ? (int)$oldchild->id : 0,
                'groups' => $groups,
            ];

            foreach ($chapter['groups'] as $group) {
                $groupplan = current(array_filter($groups, static fn(array $item): bool =>
                    $item['id'] === $group['id']));
                foreach ($group['activities'] as $activity) {
                    $moduleid = $DB->get_field('modules', 'id', ['name' => $activity['module']]);
                    if (!$moduleid) {
                        $blockers[] = 'required-module-unavailable:' . $activity['module'];
                        continue;
                    }
                    $matches = module_identity::find((int)$course->id, $activity['idnumber']);
                    $cm = count($matches) === 1 ? reset($matches) : false;
                    $targetsectionid = (int)$groupplan['sectionid'];
                    $oldchildid = $oldchild ? (int)$oldchild->id : 0;
                    if (count($matches) > 1 || ($cm && ((int)$cm->module !== (int)$moduleid
                            || $cm->visible || $cm->deletioninprogress
                            || !in_array((int)$cm->section, array_filter([$targetsectionid, $oldchildid]), true)))) {
                        $blockers[] = 'managed-chapter-activity-conflict:' . $activity['idnumber'];
                        $cm = false;
                    }
                    $actualname = $cm ? $DB->get_field($activity['module'], 'name', [
                        'id' => $cm->instance, 'course' => $course->id,
                    ]) : false;
                    $expectedname = self::activity_name($chapter, $activity);
                    if ($cm && $actualname !== $expectedname) {
                        $blockers[] = 'managed-chapter-activity-name-conflict:' . $activity['idnumber'];
                    }
                    if (!$cm) {
                        $duplicate = $DB->record_exists_sql('SELECT 1 FROM {course_modules} cm
                                JOIN {modules} m ON m.id = cm.module
                                JOIN {' . $activity['module'] . '} instance ON instance.id = cm.instance
                                WHERE cm.course = ? AND cm.section IN (?, ?) AND m.name = ? AND instance.name = ?',
                            [$course->id, $targetsectionid ?: -1, $oldchildid ?: -1,
                                $activity['module'], $expectedname]);
                        if ($duplicate) {
                            $blockers[] = 'unmanaged-chapter-activity-namesake:' . $activity['idnumber'];
                        }
                    }
                    $action = !$cm ? 'create' : (
                        $targetsectionid && (int)$cm->section === $targetsectionid ? 'keep' : 'move');
                    $activityplans[] = [
                        'chapteridnumber' => $chapteridentity, 'groupidnumber' => $groupplan['idnumber'],
                        'groupid' => $group['id'], 'idnumber' => $activity['idnumber'],
                        'module' => $activity['module'], 'title' => $expectedname,
                        'cmid' => $cm ? (int)$cm->id : 0, 'oldsectionid' => $oldchildid,
                        'sectionid' => $targetsectionid, 'action' => $action,
                    ];
                }
            }
        }

        if (count($knownlegacyids) !== count($desired['sections']) && $legacysection) {
            foreach ($DB->get_records('course_modules', ['course' => $course->id, 'section' => $legacysection->id]) as $cm) {
                $identity = module_identity::identity((int)$course->id, $cm);
                if (!in_array($identity, $desiredchapterids, true)) {
                    $blockers[] = 'unmanaged-module-in-legacy-subject-section:' . $cm->id;
                }
            }
            if (count($knownlegacyids) !== count($desired['sections'])) {
                $blockers[] = 'incomplete-legacy-chapter-migration';
            }
        }
        if ($legacysection) {
            foreach ($DB->get_records('course_modules', ['course' => $course->id, 'section' => $legacysection->id]) as $cm) {
                $identity = module_identity::identity((int)$course->id, $cm);
                if (!in_array($identity, $knownlegacyids, true)) {
                    $blockers[] = 'unmanaged-module-in-legacy-subject-section:' . $cm->id;
                }
            }
        }

        $allowedsections = array_merge($knownsectionids, $legacysection ? [(int)$legacysection->id] : []);
        foreach ($DB->get_records('course_sections', ['course' => $course->id, 'component' => null]) as $section) {
            if ((int)$section->section === 0 || in_array((int)$section->id, $allowedsections, true)) {
                continue;
            }
            $blockers[] = 'unmanaged-course-section:' . $section->id;
        }
        $knownactivityids = array_column($activityplans, 'idnumber');
        foreach ($chapterplans as $chapterplan) {
            if ($chapterplan['legacychildid']) {
                foreach ($DB->get_records('course_modules', [
                    'course' => $course->id, 'section' => $chapterplan['legacychildid'],
                ]) as $cm) {
                    if (!in_array(module_identity::identity((int)$course->id, $cm), $knownactivityids, true)) {
                        $blockers[] = 'unmanaged-module-in-legacy-chapter:' . $cm->id;
                    }
                }
            }
            foreach ($chapterplan['groups'] as $group) {
                if (!$group['sectionid']) {
                    continue;
                }
                foreach ($DB->get_records('course_modules', [
                    'course' => $course->id, 'section' => $group['sectionid'],
                ]) as $cm) {
                    if (!in_array(module_identity::identity((int)$course->id, $cm), $knownactivityids, true)) {
                        $blockers[] = 'unmanaged-module-in-chapter-group:' . $cm->id;
                    }
                }
            }
        }

        $changes = [];
        foreach ($chapterplans as $chapter) {
            if ($chapter['action'] === 'create') {
                $changes[] = 'create-chapter-section:' . $chapter['idnumber'];
            }
            foreach ($chapter['groups'] as $group) {
                if ($group['action'] === 'create') {
                    $changes[] = 'create-chapter-group:' . $group['idnumber'];
                }
            }
        }
        foreach ($activityplans as $activity) {
            if ($activity['action'] === 'create' || $activity['action'] === 'move') {
                $changes[] = $activity['action'] . '-chapter-activity:' . $activity['idnumber'];
            }
        }
        if ($legacysubject) {
            $changes[] = 'remove-legacy-subject-section:' . $subjectkey;
        }
        if ($legacysection && $knownlegacyids) {
            $changes[] = 'remove-legacy-chapter-subsections';
        }

        $orderedsections = array_values(array_filter(array_map(
            static fn(array $item): int => (int)$item['sectionid'], $chapterplans)));
        $currentsections = array_values(array_map(
            static fn(\stdClass $section): int => (int)$section->id,
            array_filter(
                $DB->get_records('course_sections', ['course' => $course->id, 'component' => null], 'section ASC'),
                static fn(\stdClass $section): bool => in_array((int)$section->id, $knownsectionids, true)
            )
        ));
        if ($orderedsections !== $currentsections) {
            $changes[] = 'reorder-chapter-sections';
        }
        foreach ($chapterplans as $chapter) {
            $groupids = array_column($chapter['groups'], 'idnumber');
            if ($chapter['sectionid'] && self::sequence_idnumbers($course->id, $chapter['sectionid']) !== $groupids) {
                $changes[] = 'reorder-chapter-groups:' . $chapter['idnumber'];
            }
            foreach ($chapter['groups'] as $group) {
                if ($group['sectionid'] && self::sequence_idnumbers($course->id, $group['sectionid'])
                        !== array_column($group['activities'], 'idnumber')) {
                    $changes[] = 'reorder-chapter-activities:' . $group['idnumber'];
                }
            }
        }
        $blockers = array_values(array_unique($blockers));
        $changes = array_values(array_unique($changes));
        return [
            'chapters' => $chapterplans, 'activities' => $activityplans,
            'sectionorder' => $orderedsections, 'changes' => $changes, 'blockers' => $blockers,
            'action' => $blockers ? 'blocked' : ($changes ? 'apply' : 'keep'),
        ];
    }

    public static function apply(\stdClass $course, \stdClass $owner, array $desired, array $state): void {
        global $DB;

        foreach ($state['chapters'] as $chapter) {
            if ($chapter['sectionid']) {
                continue;
            }
            $section = course_create_section($course);
            course_update_section($course, $section, ['name' => $chapter['title'], 'visible' => 0]);
            $DB->insert_record('local_bcm_chapters', (object)[
                'courseid' => $course->id, 'identity' => $chapter['idnumber'], 'sectionid' => $section->id,
            ]);
        }
        $state = self::inspect($course, $owner, $desired, true);
        if ($state['blockers']) {
            self::conflict();
        }
        foreach ($state['chapters'] as $chapter) {
            $section = $DB->get_record('course_sections', ['id' => $chapter['sectionid']], '*', MUST_EXIST);
            foreach ($chapter['groups'] as $group) {
                if ($group['cmid']) {
                    continue;
                }
                create_module(chapter_pilot::module_data(
                    $course->id, (int)$section->section, 'subsection', $group['title'], $group['idnumber']));
            }
        }
        $state = self::inspect($course, $owner, $desired, true);
        if ($state['blockers']) {
            self::conflict();
        }
        $actions = \core_courseformat\formatactions::cm($course);
        foreach ($state['activities'] as $activity) {
            if ($activity['action'] === 'keep') {
                continue;
            }
            if ($activity['action'] === 'move') {
                if (!$actions->move_end_section($activity['cmid'], $activity['sectionid'])) {
                    self::conflict();
                }
                $DB->set_field('local_bcm_modules', 'sectionid', $activity['sectionid'], [
                    'courseid' => $course->id, 'cmid' => $activity['cmid'],
                ]);
                continue;
            }
            $section = $DB->get_record('course_sections', [
                'id' => $activity['sectionid'], 'course' => $course->id,
            ], '*', MUST_EXIST);
            $module = chapter_pilot::module_data(
                $course->id, (int)$section->section, $activity['module'], $activity['title'], $activity['idnumber']);
            if ($activity['module'] === 'resource') {
                $module->files = 0;
                $module->display = RESOURCELIB_DISPLAY_AUTO;
                $module->printintro = 0;
            } else if ($activity['module'] === 'label') {
                $module->introeditor = [
                    'text' => '<p>' . s($activity['title']) . '</p>', 'format' => FORMAT_HTML, 'itemid' => 0,
                ];
            } else if ($activity['module'] === 'quiz') {
                $module = chapter_pilot::quiz_data(
                    $course->id, (int)$section->section, $activity['title'], $activity['idnumber']);
            }
            create_module($module);
        }

        $state = self::inspect($course, $owner, $desired, true);
        if ($state['blockers']) {
            self::conflict();
        }
        self::reorder($course, $state);
        $state = self::inspect($course, $owner, $desired, true);
        if ($state['blockers']) {
            self::conflict();
        }
        foreach ($state['chapters'] as $chapter) {
            if (!$chapter['legacycmid']) {
                continue;
            }
            if (self::sequence($course->id, $chapter['legacychildid'])) {
                self::conflict();
            }
            $DB->delete_records('local_bcm_modules', [
                'courseid' => $course->id, 'cmid' => $chapter['legacycmid'],
            ]);
            \core_courseformat\formatactions::cm($course)->delete($chapter['legacycmid']);
        }
        $subjectkey = self::subject_key($course->id);
        $subjectmapping = $DB->get_record('local_bcm_subjects', [
            'courseid' => $course->id, 'subjectkey' => $subjectkey,
        ]);
        if ($subjectmapping) {
            $section = $DB->get_record('course_sections', ['id' => $subjectmapping->sectionid], '*', MUST_EXIST);
            if (self::sequence($course->id, (int)$section->id)) {
                self::conflict();
            }
            $DB->delete_records('local_bcm_subjects', ['id' => $subjectmapping->id]);
            if (!course_delete_section($course, $section, false)) {
                self::conflict();
            }
        }
        $state = self::inspect($course, $owner, $desired);
        if ($state['blockers']) {
            self::conflict();
        }
        self::reorder($course, $state);
    }

    private static function reorder(\stdClass $course, array $state): void {
        global $DB;

        $format = course_get_format($course);
        $previousnumber = 0;
        foreach ($state['chapters'] as $chapter) {
            $record = $DB->get_record('course_sections', ['id' => $chapter['sectionid']], '*', MUST_EXIST);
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
        foreach ($state['chapters'] as $chapter) {
            self::reorder_modules($course, $actions, $chapter['sectionid'],
                array_column($chapter['groups'], 'idnumber'));
            foreach ($chapter['groups'] as $group) {
                self::reorder_modules($course, $actions, $group['sectionid'],
                    array_column($group['activities'], 'idnumber'));
            }
        }
    }

    private static function reorder_modules(\stdClass $course, object $actions, int $sectionid, array $identities): void {
        if (!$sectionid) {
            return;
        }
        $current = self::sequence($course->id, $sectionid);
        $desired = [];
        foreach ($identities as $identity) {
            $matches = module_identity::find((int)$course->id, $identity);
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
            if ($from === false || !isset($current[$index])
                    || !$actions->move_before($desired[$index], $current[$index])) {
                self::conflict();
            }
            array_splice($current, $from, 1);
            array_splice($current, $index, 0, [$desired[$index]]);
        }
    }

    private static function activity_name(array $chapter, array $activity): string {
        if ($activity['module'] === 'resource') {
            $role = str_ends_with($activity['title'], 'HTML') ? 'HTML' : 'PDF';
            return $chapter['title'] . ' (' . $role . ')';
        }
        return $activity['title'];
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

    private static function sequence(int $courseid, int $sectionid): array {
        global $DB;

        $sequence = $DB->get_field('course_sections', 'sequence', [
            'course' => $courseid, 'id' => $sectionid,
        ]);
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

    private static function subject_key(int $courseid): string {
        $catalog = catalog_provenance::course($courseid, ['subject']);
        if (!$catalog) {
            self::conflict();
        }
        return $catalog['metadata']['subject'];
    }

    private static function conflict(): never {
        throw new \moodle_exception('coursestructureconflict', 'local_bosonancecoursemanager');
    }
}
