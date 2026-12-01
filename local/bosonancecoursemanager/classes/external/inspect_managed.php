<?php
namespace local_bosonancecoursemanager\external;

defined('MOODLE_INTERNAL') || die();

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;

class inspect_managed extends external_api {
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'courseid' => new external_value(PARAM_INT, 'Explicit non-site-home course ID'),
        ]);
    }

    public static function execute(int $courseid): array {
        global $DB;

        $p = self::validate_parameters(self::execute_parameters(), ['courseid' => $courseid]);
        access::require_admin();
        if ($p['courseid'] <= SITEID) {
            throw new \invalid_parameter_exception('Select an explicit non-site-home course');
        }
        $course = $DB->get_record('course', ['id' => $p['courseid']], '*', MUST_EXIST);
        $coursecontextid = $DB->get_field('context', 'id',
            ['contextlevel' => CONTEXT_COURSE, 'instanceid' => $course->id], MUST_EXIST);
        self::validate_context(\context::instance_by_id($coursecontextid, MUST_EXIST));
        if ($DB->count_records('course_modules', ['course' => $course->id]) > 1000
                || $DB->count_records('course_sections', ['course' => $course->id]) > 1000) {
            self::limit();
        }
        $result = [
            'course' => [
                'id' => (int)$course->id, 'idnumber' => $course->idnumber, 'categoryid' => (int)$course->category,
                'shortname' => $course->shortname, 'fullname' => $course->fullname, 'format' => $course->format,
                'visible' => (int)$course->visible, 'lang' => $course->lang,
            ],
            'enrolmentcount' => $DB->count_records_sql('SELECT COUNT(*) FROM {user_enrolments} ue
                JOIN {enrol} e ON e.id=ue.enrolid WHERE e.courseid=?', [$course->id]),
            'subjects' => [], 'chaptersections' => [], 'sections' => [], 'modules' => [],
            'files' => [], 'quizzes' => [], 'warnings' => [],
        ];
        $sections = $DB->get_records('course_sections', ['course' => $course->id], 'section,id');
        foreach ($sections as $section) {
            $result['sections'][] = ['id' => (int)$section->id, 'number' => (int)$section->section,
                'name' => (string)$section->name, 'visible' => (int)$section->visible,
                'component' => (string)$section->component, 'itemid' => (int)$section->itemid];
        }
        foreach ($DB->get_records('local_bcm_subjects', ['courseid' => $course->id], 'subjectkey,id') as $map) {
            $result['subjects'][] = ['key' => $map->subjectkey, 'sectionid' => (int)$map->sectionid];
            if (!isset($sections[$map->sectionid])) {
                $result['warnings'][] = 'Subject mapping points outside the inspected course: ' . $map->subjectkey;
            }
        }
        foreach ($DB->get_records('local_bcm_chapters', ['courseid' => $course->id], 'identity,id') as $map) {
            $result['chaptersections'][] = [
                'identity' => $map->identity, 'sectionid' => (int)$map->sectionid,
            ];
            $section = $sections[$map->sectionid] ?? false;
            if (!$section || (int)$section->course !== (int)$course->id || !$section->section
                    || $section->component !== null || $section->visible) {
                $result['warnings'][] = 'Chapter section mapping is inconsistent: ' . $map->identity;
            }
        }
        $identities = [];
        $bytes = 0;
        $slotcount = 0;
        foreach ($DB->get_records('course_modules', ['course' => $course->id], 'id') as $record) {
            $cm = get_coursemodule_from_id(null, $record->id, $course->id, false, MUST_EXIST);
            $contextid = (int)$DB->get_field('context', 'id',
                ['contextlevel' => CONTEXT_MODULE, 'instanceid' => $cm->id], MUST_EXIST);
            $identity = (string)$cm->idnumber;
            $result['modules'][] = ['id' => (int)$cm->id, 'module' => $cm->modname,
                'instanceid' => (int)$cm->instance, 'sectionid' => (int)$cm->section,
                'contextid' => $contextid, 'idnumber' => $identity,
                'managedidentity' => \local_bosonancecoursemanager\module_identity::identity($courseid, $record),
                'name' => $cm->name,
                'visible' => (int)$cm->visible, 'deletioninprogress' => (int)$cm->deletioninprogress];
            if (!isset($sections[$cm->section])) {
                $result['warnings'][] = 'Module points outside the inspected course: ' . $cm->id;
            }
            if ($identity !== '') {
                if (isset($identities[$identity])) {
                    $result['warnings'][] = 'Duplicate module idnumber: ' . $identity;
                }
                $identities[$identity] = true;
            }
            if ($cm->modname === 'resource') {
                if ($DB->count_records_select('files', 'contextid=? AND component=? AND filename<>?',
                        [$contextid, 'mod_resource', '.']) + count($result['files']) > 10000) {
                    self::limit();
                }
                $records = $DB->get_records_select('files',
                    'contextid=? AND component=? AND filename<>?', [$contextid, 'mod_resource', '.'], 'id');
                foreach ($records as $file) {
                    $bytes += (int)$file->filesize;
                    if ($file->filesize > 20 * 1024 * 1024 || $bytes > 100 * 1024 * 1024) {
                        self::limit();
                    }
                    $stored = get_file_storage()->get_file_by_id($file->id);
                    if (!$stored) {
                        throw new \moodle_exception('inspectionchanged', 'local_bosonancecoursemanager');
                    }
                    $handle = $stored->get_content_file_handle();
                    $sha256 = hash_init('sha256');
                    $sha1 = hash_init('sha1');
                    $size = 0;
                    try {
                        while (!feof($handle)) {
                            $chunk = fread($handle, 65536);
                            if ($chunk === false) {
                                throw new \moodle_exception('inspectionchanged', 'local_bosonancecoursemanager');
                            }
                            $size += strlen($chunk);
                            if ($size > 20 * 1024 * 1024) {
                                self::limit();
                            }
                            hash_update($sha256, $chunk);
                            hash_update($sha1, $chunk);
                        }
                    } finally {
                        fclose($handle);
                    }
                    if ($size !== (int)$file->filesize || hash_final($sha1) !== $file->contenthash) {
                        throw new \moodle_exception('inspectionchanged', 'local_bosonancecoursemanager');
                    }
                    $result['files'][] = ['id' => (int)$file->id, 'cmid' => (int)$cm->id,
                        'filearea' => $file->filearea, 'itemid' => (int)$file->itemid,
                        'filepath' => $file->filepath, 'filename' => $file->filename,
                        'filesize' => $size, 'contenthash' => $file->contenthash, 'sha256' => hash_final($sha256)];
                }
            }
            if ($cm->modname === 'quiz') {
                $quiz = $DB->get_record('quiz', ['id' => $cm->instance], '*', MUST_EXIST);
                $slotcount += $DB->count_records('quiz_slots', ['quizid' => $quiz->id]);
                if ($slotcount > 10000) {
                    self::limit();
                }
                $slots = [];
                $records = $DB->get_records_sql('SELECT s.id,s.slot,s.page,s.maxmark,
                        r.questionbankentryid,r.version,v.questionid,v.status,c.contextid,
                        sr.questionscontextid
                    FROM {quiz_slots} s
                    LEFT JOIN {question_references} r ON r.itemid=s.id AND r.component=?
                        AND r.questionarea=? AND r.usingcontextid=?
                    LEFT JOIN {question_versions} v ON v.questionbankentryid=r.questionbankentryid
                        AND v.version=r.version
                    LEFT JOIN {question_bank_entries} e ON e.id=r.questionbankentryid
                    LEFT JOIN {question_categories} c ON c.id=e.questioncategoryid
                    LEFT JOIN {question_set_references} sr ON sr.itemid=s.id AND sr.component=?
                        AND sr.questionarea=? AND sr.usingcontextid=?
                    WHERE s.quizid=? ORDER BY s.slot,s.id',
                    ['mod_quiz', 'slot', $contextid, 'mod_quiz', 'slot', $contextid, $quiz->id]);
                foreach ($records as $slot) {
                    $kind = $slot->questionbankentryid ? ($slot->version ? 'pinned' : 'latest')
                        : ($slot->questionscontextid ? 'random' : 'missing');
                    if ($kind !== 'pinned' || !$slot->questionid || !$slot->contextid) {
                        $result['warnings'][] = 'Slot requires separate question resolution: ' . $slot->id . ' (' . $kind . ')';
                    }
                    $slots[] = ['id' => (int)$slot->id, 'slot' => (int)$slot->slot, 'page' => (int)$slot->page,
                        'maxmark' => (float)$slot->maxmark, 'referencekind' => $kind,
                        'entryid' => (int)$slot->questionbankentryid, 'version' => (int)$slot->version,
                        'questionid' => (int)$slot->questionid, 'questionstatus' => (string)$slot->status,
                        'sourcecontextid' => (int)($slot->contextid ?? $slot->questionscontextid ?? 0)];
                }
                $result['quizzes'][] = ['cmid' => (int)$cm->id, 'id' => (int)$quiz->id,
                    'grade' => (float)$quiz->grade, 'sumgrades' => (float)$quiz->sumgrades,
                    'behaviour' => $quiz->preferredbehaviour,
                    'attemptcount' => $DB->count_records('quiz_attempts', ['quiz' => $quiz->id]), 'slots' => $slots];
            }
        }
        $catalogowner = $DB->get_record('local_bcm_catalog', ['kind' => 'course', 'objectid' => $course->id]);
        if ($catalogowner && $catalogowner->identity !== $course->idnumber) {
            $result['warnings'][] = 'Catalog ownership does not match the native course idnumber';
        }
        $result['snapshotsha256'] = hash('sha256', json_encode(
            $catalogowner ? [$result, $catalogowner] : $result, JSON_THROW_ON_ERROR));
        return $result;
    }

    private static function limit(): never {
        throw new \moodle_exception('inspectionlimit', 'local_bosonancecoursemanager');
    }

    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'course' => new external_single_structure([
                'id' => new external_value(PARAM_INT, 'Course ID'),
                'idnumber' => new external_value(PARAM_RAW, 'Actual course identity'),
                'categoryid' => new external_value(PARAM_INT, 'Actual category ID'),
                'shortname' => new external_value(PARAM_RAW, 'Short name'),
                'fullname' => new external_value(PARAM_RAW, 'Full name'),
                'format' => new external_value(PARAM_RAW, 'Course format'),
                'visible' => new external_value(PARAM_INT, 'Visibility'),
                'lang' => new external_value(PARAM_RAW, 'Course language setting'),
            ]),
            'enrolmentcount' => new external_value(PARAM_INT, 'Enrolment records, not personal data'),
            'subjects' => new external_multiple_structure(new external_single_structure([
                'key' => new external_value(PARAM_RAW, 'Registered subject key'),
                'sectionid' => new external_value(PARAM_INT, 'Registered section ID'),
            ])),
            'chaptersections' => new external_multiple_structure(new external_single_structure([
                'identity' => new external_value(PARAM_RAW, 'Stable chapter-section identity'),
                'sectionid' => new external_value(PARAM_INT, 'Registered chapter section ID'),
            ])),
            'sections' => new external_multiple_structure(new external_single_structure([
                'id' => new external_value(PARAM_INT, 'Section ID'),
                'number' => new external_value(PARAM_INT, 'Section number'),
                'name' => new external_value(PARAM_RAW, 'Section name'),
                'visible' => new external_value(PARAM_INT, 'Visibility'),
                'component' => new external_value(PARAM_RAW, 'Delegating component, empty for normal sections'),
                'itemid' => new external_value(PARAM_INT, 'Delegating instance, zero for normal sections'),
            ])),
            'modules' => new external_multiple_structure(new external_single_structure([
                'id' => new external_value(PARAM_INT, 'Module ID'),
                'module' => new external_value(PARAM_RAW, 'Module type'),
                'instanceid' => new external_value(PARAM_INT, 'Instance ID'),
                'sectionid' => new external_value(PARAM_INT, 'Parent section ID'),
                'contextid' => new external_value(PARAM_INT, 'Module context ID'),
                'idnumber' => new external_value(PARAM_RAW, 'Actual module identity, possibly unmanaged'),
                'managedidentity' => new external_value(PARAM_RAW, 'Effective managed identity, preserving the native ID'),
                'name' => new external_value(PARAM_RAW, 'Activity name'),
                'visible' => new external_value(PARAM_INT, 'Visibility'),
                'deletioninprogress' => new external_value(PARAM_INT, 'Pending deletion'),
            ])),
            'files' => new external_multiple_structure(new external_single_structure([
                'id' => new external_value(PARAM_INT, 'Stored file ID'),
                'cmid' => new external_value(PARAM_INT, 'Resource module ID'),
                'filearea' => new external_value(PARAM_RAW, 'Resource file area'),
                'itemid' => new external_value(PARAM_INT, 'File item ID'),
                'filepath' => new external_value(PARAM_RAW, 'File path'),
                'filename' => new external_value(PARAM_RAW, 'File name'),
                'filesize' => new external_value(PARAM_INT, 'Verified size'),
                'contenthash' => new external_value(PARAM_ALPHANUM, 'Verified native SHA-1'),
                'sha256' => new external_value(PARAM_ALPHANUM, 'Verified content SHA-256'),
            ])),
            'quizzes' => new external_multiple_structure(new external_single_structure([
                'cmid' => new external_value(PARAM_INT, 'Quiz module ID'),
                'id' => new external_value(PARAM_INT, 'Quiz instance ID'),
                'grade' => new external_value(PARAM_FLOAT, 'Maximum grade'),
                'sumgrades' => new external_value(PARAM_FLOAT, 'Sum of slot marks'),
                'behaviour' => new external_value(PARAM_RAW, 'Question behaviour'),
                'attemptcount' => new external_value(PARAM_INT, 'Attempt count, including previews'),
                'slots' => new external_multiple_structure(new external_single_structure([
                    'id' => new external_value(PARAM_INT, 'Slot ID'),
                    'slot' => new external_value(PARAM_INT, 'Slot order'),
                    'page' => new external_value(PARAM_INT, 'Page'),
                    'maxmark' => new external_value(PARAM_FLOAT, 'Slot mark'),
                    'referencekind' => new external_value(PARAM_ALPHA, 'pinned/latest/random/missing'),
                    'entryid' => new external_value(PARAM_INT, 'Entry ID, zero for random/missing'),
                    'version' => new external_value(PARAM_INT, 'Pinned version, zero if not pinned'),
                    'questionid' => new external_value(PARAM_INT, 'Pinned question ID, zero if unresolved'),
                    'questionstatus' => new external_value(PARAM_RAW, 'Pinned status, empty if unresolved'),
                    'sourcecontextid' => new external_value(PARAM_INT, 'Source context, zero if missing'),
                ])),
            ])),
            'warnings' => new external_multiple_structure(new external_value(PARAM_RAW, 'Unresolved metadata warning')),
            'snapshotsha256' => new external_value(PARAM_ALPHANUM, 'Observation hash, never an apply authorization'),
        ]);
    }
}
