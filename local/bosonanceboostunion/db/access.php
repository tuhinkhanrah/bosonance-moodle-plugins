<?php
defined('MOODLE_INTERNAL') || die();

$capabilities = [
    'local/bosonanceboostunion:manage' => [
        'riskbitmask' => RISK_CONFIG | RISK_XSS,
        'captype' => 'write',
        'contextlevel' => CONTEXT_SYSTEM,
        'archetypes' => [],
    ],
];
