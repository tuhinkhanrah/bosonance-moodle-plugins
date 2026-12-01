<?php
defined('MOODLE_INTERNAL') || die();

$functions = [
    'local_bosonanceboostunion_get_catalog' => [
        'classname' => 'local_bosonanceboostunion\external\get_catalog',
        'description' => 'Inspect registered Boost Union settings and native management pages.',
        'type' => 'read',
        'capabilities' => 'local/bosonanceboostunion:manage',
    ],
    'local_bosonanceboostunion_configure' => [
        'classname' => 'local_bosonanceboostunion\external\configure',
        'description' => 'Preview or apply a reviewed Boost Union settings patch using native setting writers.',
        'type' => 'write',
        'capabilities' => 'local/bosonanceboostunion:manage',
    ],
    'local_bosonanceboostunion_export_settings' => [
        'classname' => 'local_bosonanceboostunion\external\export_settings',
        'description' => 'Export portable Boost Union settings and their stored file contents.',
        'type' => 'read',
        'capabilities' => 'local/bosonanceboostunion:manage',
    ],
    'local_bosonanceboostunion_get_resources' => [
        'classname' => 'local_bosonanceboostunion\external\get_resources',
        'description' => 'Inspect native Boost Union menus, flavours, snippets and recommendations.',
        'type' => 'read',
        'capabilities' => 'local/bosonanceboostunion:manage',
    ],
    'local_bosonanceboostunion_manage_resource' => [
        'classname' => 'local_bosonanceboostunion\external\manage_resource',
        'description' => 'Preview or apply a reviewed native Boost Union resource operation.',
        'type' => 'write',
        'capabilities' => 'local/bosonanceboostunion:manage',
    ],
];
