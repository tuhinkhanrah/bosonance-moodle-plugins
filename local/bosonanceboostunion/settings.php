<?php
defined('MOODLE_INTERNAL') || die();

if ($hassiteconfig) {
    $settings = new admin_settingpage('local_bosonanceboostunion_controls',
        get_string('pluginname', 'local_bosonanceboostunion'));
    $settings->add(new admin_setting_configcheckbox('local_bosonanceboostunion/enablewrites',
        get_string('enablewrites', 'local_bosonanceboostunion'),
        get_string('enablewrites_desc', 'local_bosonanceboostunion'), 0));
    $ADMIN->add('localplugins', $settings);
    $ADMIN->add('appearance', new admin_externalpage('local_bosonanceboostunion',
        get_string('pluginname', 'local_bosonanceboostunion'),
        new \core\url('/local/bosonanceboostunion/index.php'),
        'local/bosonanceboostunion:manage'));
}
