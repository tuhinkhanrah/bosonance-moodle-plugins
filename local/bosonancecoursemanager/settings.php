<?php
defined('MOODLE_INTERNAL') || die();

if ($hassiteconfig) {
    $settings = new admin_settingpage(
        'local_bosonancecoursemanager',
        get_string('pluginname', 'local_bosonancecoursemanager')
    );
    $settings->add(new admin_setting_configtextarea(
        'local_bosonancecoursemanager/writehosts',
        get_string('writehosts', 'local_bosonancecoursemanager'),
        get_string('writehosts_desc', 'local_bosonancecoursemanager'),
        ''
    ));
    $settings->add(new admin_setting_configcheckbox(
        'local_bosonancecoursemanager/enablecourseshell',
        get_string('enablecourseshell', 'local_bosonancecoursemanager'),
        get_string('enablecourseshell_desc', 'local_bosonancecoursemanager'),
        0
    ));
    $settings->add(new admin_setting_configcheckbox(
        'local_bosonancecoursemanager/enablecourseadoption',
        get_string('enablecourseadoption', 'local_bosonancecoursemanager'),
        get_string('enablecourseadoption_desc', 'local_bosonancecoursemanager'),
        0
    ));
    $settings->add(new admin_setting_configcheckbox(
        'local_bosonancecoursemanager/enablesubjectadoption',
        get_string('enablesubjectadoption', 'local_bosonancecoursemanager'),
        get_string('enablesubjectadoption_desc', 'local_bosonancecoursemanager'),
        0
    ));
    $settings->add(new admin_setting_configcheckbox(
        'local_bosonancecoursemanager/enablemoduleadoption',
        get_string('enablemoduleadoption', 'local_bosonancecoursemanager'),
        get_string('enablemoduleadoption_desc', 'local_bosonancecoursemanager'),
        0
    ));
    $settings->add(new admin_setting_configcheckbox(
        'local_bosonancecoursemanager/enablecoursestructure',
        get_string('enablecoursestructure', 'local_bosonancecoursemanager'),
        get_string('enablecoursestructure_desc', 'local_bosonancecoursemanager'),
        0
    ));
    $settings->add(new admin_setting_configcheckbox(
        'local_bosonancecoursemanager/enableprimarystructure',
        get_string('enableprimarystructure', 'local_bosonancecoursemanager'),
        get_string('enableprimarystructure_desc', 'local_bosonancecoursemanager'),
        0
    ));
    $settings->add(new admin_setting_configcheckbox(
        'local_bosonancecoursemanager/enableprimarycontent',
        get_string('enableprimarycontent', 'local_bosonancecoursemanager'),
        get_string('enableprimarycontent_desc', 'local_bosonancecoursemanager'),
        0
    ));
    $settings->add(new admin_setting_configcheckbox(
        'local_bosonancecoursemanager/enableassessmentquiz',
        get_string('enableassessmentquiz', 'local_bosonancecoursemanager'),
        get_string('enableassessmentquiz_desc', 'local_bosonancecoursemanager'),
        0
    ));
    $settings->add(new admin_setting_configcheckbox(
        'local_bosonancecoursemanager/enablepilot',
        get_string('enablepilot', 'local_bosonancecoursemanager'),
        get_string('enablepilot_desc', 'local_bosonancecoursemanager'),
        0
    ));
    $settings->add(new admin_setting_configcheckbox(
        'local_bosonancecoursemanager/enablesharedquiz',
        get_string('enablesharedquiz', 'local_bosonancecoursemanager'),
        get_string('enablesharedquiz_desc', 'local_bosonancecoursemanager'),
        0
    ));
    $settings->add(new admin_setting_configcheckbox(
        'local_bosonancecoursemanager/enablesharedchapters',
        get_string('enablesharedchapters', 'local_bosonancecoursemanager'),
        get_string('enablesharedchapters_desc', 'local_bosonancecoursemanager'),
        0
    ));
    $settings->add(new admin_setting_configcheckbox(
        'local_bosonancecoursemanager/enablemanageddeletes',
        get_string('enablemanageddeletes', 'local_bosonancecoursemanager'),
        get_string('enablemanageddeletes_desc', 'local_bosonancecoursemanager'),
        0
    ));
    $settings->add(new admin_setting_configcheckbox(
        'local_bosonancecoursemanager/enablecoursecategorycrud',
        get_string('enablecoursecategorycrud', 'local_bosonancecoursemanager'),
        get_string('enablecoursecategorycrud_desc', 'local_bosonancecoursemanager'),
        0
    ));
    $settings->add(new admin_setting_configcheckbox(
        'local_bosonancecoursemanager/enablecatalogoperations',
        get_string('enablecatalogoperations', 'local_bosonancecoursemanager'),
        get_string('enablecatalogoperations_desc', 'local_bosonancecoursemanager'),
        0
    ));
    $ADMIN->add('localplugins', $settings);
}
