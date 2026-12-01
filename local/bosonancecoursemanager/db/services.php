<?php
defined('MOODLE_INTERNAL') || die();

$functions = [
    'local_bosonancecoursemanager_catalog_operation' => [
        'classname' => 'local_bosonancecoursemanager\external\catalog_operation',
        'description' => 'Preview or apply one strictly owned catalog node or hub-to-learning meta link.',
        'type' => 'write',
    ],
    'local_bosonancecoursemanager_module_adoption' => [
        'classname' => 'local_bosonancecoursemanager\external\module_adoption',
        'description' => 'Preview or explicitly map one existing chapter or activity without changing it.',
        'type' => 'write',
    ],
    'local_bosonancecoursemanager_module_unadoption' => [
        'classname' => 'local_bosonancecoursemanager\external\module_unadoption',
        'description' => 'Preview or explicitly remove one existing module mapping without changing the module.',
        'type' => 'write',
    ],
    'local_bosonancecoursemanager_managed_delete' => [
        'classname' => 'local_bosonancecoursemanager\external\managed_delete',
        'description' => 'Preview or explicitly delete one exact managed course, ordinary section, or course module.',
        'type' => 'write',
    ],
    'local_bosonancecoursemanager_course_structure' => [
        'classname' => 'local_bosonancecoursemanager\external\course_structure',
        'description' => 'Preview or apply a reviewed managed course structure and order without adopting unmanaged content.',
        'type' => 'write',
    ],
    'local_bosonancecoursemanager_assessment_quiz' => [
        'classname' => 'local_bosonancecoursemanager\external\assessment_quiz',
        'description' => 'Preview or populate a reviewed hidden NEET Class 12 full-paper quiz from an audited import.',
        'type' => 'write',
    ],
    'local_bosonancecoursemanager_subject_adoption' => [
        'classname' => 'local_bosonancecoursemanager\external\subject_adoption',
        'description' => 'Preview or explicitly map one existing hidden subject section without adopting its contents.',
        'type' => 'write',
    ],
    'local_bosonancecoursemanager_course_adoption' => [
        'classname' => 'local_bosonancecoursemanager\external\course_adoption',
        'description' => 'Preview or explicitly map one existing hidden course without adopting its contents.',
        'type' => 'write',
    ],
    'local_bosonancecoursemanager_primary_chapter' => [
        'classname' => 'local_bosonancecoursemanager\external\primary_chapter',
        'description' => 'Preview, provision or explicitly update the case of one managed primary chapter and empty quiz.',
        'type' => 'write',
    ],
    'local_bosonancecoursemanager_course_shell' => [
        'classname' => 'local_bosonancecoursemanager\external\course_shell',
        'description' => 'Preview or manage one plugin-owned hidden course and its reviewed category chain.',
        'type' => 'write',
    ],
    'local_bosonancecoursemanager_inspect_managed' => [
        'classname' => 'local_bosonancecoursemanager\external\inspect_managed',
        'description' => 'Read explicit course identities, hierarchy, resource hashes and quiz references without adoption.',
        'type' => 'read',
    ],
    'local_bosonancecoursemanager_shared_bank_chapter' => [
        'classname' => 'local_bosonancecoursemanager\external\shared_bank_chapter',
        'description' => 'Preview or provision one managed Class 11 English Exemplar chapter/quiz in the hidden local pilot.',
        'type' => 'write',
    ],
    'local_bosonancecoursemanager_shared_bank_quiz' => [
        'classname' => 'local_bosonancecoursemanager\external\shared_bank_quiz',
        'description' => 'Preview or populate a managed hidden localhost quiz from an audited shared bank.',
        'type' => 'write',
    ],
    'local_bosonancecoursemanager_primary_bank_quiz' => [
        'classname' => 'local_bosonancecoursemanager\external\primary_bank_quiz',
        'description' => 'Preview or populate a reviewed hidden primary quiz from individually audited shared-bank imports.',
        'type' => 'write',
    ],
    'local_bosonancecoursemanager_primary_tutorial_resource' => [
        'classname' => 'local_bosonancecoursemanager\external\primary_tutorial_resource',
        'description' => 'Preview or provision one checksum-verified tutorial resource beneath a reviewed hidden chapter.',
        'type' => 'write',
    ],
    'local_bosonancecoursemanager_primary_tutorial_resource_delete' => [
        'classname' => 'local_bosonancecoursemanager\external\primary_tutorial_resource_delete',
        'description' => 'Preview or explicitly delete one exact managed hidden tutorial resource.',
        'type' => 'write',
    ],
    'local_bosonancecoursemanager_pilot_quiz' => [
        'classname' => 'local_bosonancecoursemanager\external\pilot_quiz',
        'description' => 'Preview or populate the hidden localhost pilot quiz from confirmed qbank imports.',
        'type' => 'write',
    ],
    'local_bosonancecoursemanager_pilot_chapter' => [
        'classname' => 'local_bosonancecoursemanager\external\pilot_chapter',
        'description' => 'Preview or explicitly provision a fixed chapter in the hidden localhost pilot only.',
        'type' => 'write',
    ],
    'local_bosonancecoursemanager_list_catalog' => [
        'classname' => 'local_bosonancecoursemanager\external\list_catalog',
        'description' => 'List course categories and courses for inventory.',
        'type' => 'read',
    ],
    'local_bosonancecoursemanager_catalog_entity_snapshot' => [
        'classname' => 'local_bosonancecoursemanager\external\catalog_entity_snapshot',
        'description' => 'Read current core fields and custom-field values for one exact course or category.',
        'type' => 'read',
    ],
    'local_bosonancecoursemanager_catalog_entity_manage' => [
        'classname' => 'local_bosonancecoursemanager\external\catalog_entity_manage',
        'description' => 'Preview or explicitly create, update, or delete one exact course or category.',
        'type' => 'write',
    ],
];
