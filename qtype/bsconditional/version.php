<?php
defined('MOODLE_INTERNAL') || die();

$plugin->component = 'qtype_bsconditional';
$plugin->version = 2026120601;
$plugin->requires = 2026100501;
$plugin->dependencies = ['qtype_multichoice' => 2026100500];
$plugin->maturity = MATURITY_ALPHA;
$plugin->release = '0.3.0';
