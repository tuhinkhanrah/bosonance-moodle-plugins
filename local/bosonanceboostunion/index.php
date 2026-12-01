<?php
require(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

admin_externalpage_setup('local_bosonanceboostunion');
\local_bosonanceboostunion\access::require_admin();
$PAGE->set_cacheable(false);
$PAGE->set_url(new \core\url('/local/bosonanceboostunion/index.php'));
$PAGE->set_title(get_string('pluginname', 'local_bosonanceboostunion'));
$PAGE->set_heading(get_string('pluginname', 'local_bosonanceboostunion'));

$payload = optional_param('payload', '{"settings":[]}', PARAM_RAW);
$search = optional_param('search', '', PARAM_TEXT);
$action = optional_param('action', '', PARAM_ALPHA);
$result = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_sesskey();
    if (!in_array($action, ['preview', 'apply'], true)) {
        throw new invalid_parameter_exception('Unknown manager action.');
    }
    $result = \local_bosonanceboostunion\configuration::run($payload, $action !== 'apply',
        optional_param('expectedhash', '', PARAM_ALPHANUM),
        optional_param('backupconfirmed', false, PARAM_BOOL));
}
$catalog = \local_bosonanceboostunion\catalog::discover();

echo $OUTPUT->header();
echo $OUTPUT->notification(get_string('intro', 'local_bosonanceboostunion'), 'info');
echo html_writer::link(new \core\url('/admin/settings.php', ['section' => 'local_bosonanceboostunion_controls']),
    get_string('configureplugin', 'local_bosonanceboostunion'));
echo $OUTPUT->heading(get_string('administration'), 3);
echo html_writer::start_tag('ul');
foreach ($catalog['pages'] as $page) {
    echo html_writer::tag('li', html_writer::link($page['url'], s($page['label'])));
}
echo html_writer::end_tag('ul');

echo html_writer::start_tag('form', ['method' => 'get', 'action' => $PAGE->url->out(false)]);
echo html_writer::label(get_string('search', 'local_bosonanceboostunion'), 'search');
echo html_writer::empty_tag('input', ['type' => 'search', 'id' => 'search', 'name' => 'search', 'value' => $search]);
echo html_writer::tag('button', get_string('search'), ['type' => 'submit']);
echo html_writer::end_tag('form');
$table = new html_table();
$table->head = [get_string('name'), get_string('currentvalue', 'local_bosonanceboostunion'),
    get_string('edit')];
foreach ($catalog['settings'] as $name => $entry) {
    $setting = \local_bosonanceboostunion\catalog::describe($entry);
    if ($search !== '' && !str_contains(core_text::strtolower($name . ' ' . $setting['label']),
            core_text::strtolower($search))) {
        continue;
    }
    $table->data[] = [s($name) . '<br>' . s($setting['label']),
        html_writer::tag('pre', s(\local_bosonanceboostunion\catalog::encode($setting['value']))),
        html_writer::link($setting['url'], get_string('nativeedit', 'local_bosonanceboostunion'))
            . ($setting['apiwritable'] ? '' : '<br>' . get_string('nativeonly', 'local_bosonanceboostunion'))];
}
echo html_writer::table($table);
echo $OUTPUT->heading(get_string('patch', 'local_bosonanceboostunion'), 3);
echo html_writer::tag('p', s(get_string('patchhelp', 'local_bosonanceboostunion')));
if ($result) {
    echo $OUTPUT->notification(get_string($result['dryrun'] ? 'previewnotice' : 'applied',
        'local_bosonanceboostunion'), $result['dryrun'] ? 'info' : 'success');
    echo html_writer::tag('pre', s(json_encode(json_decode($result['changesjson'], true),
        JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)));
}
echo html_writer::start_tag('form', ['method' => 'post', 'action' => $PAGE->url->out(false)]);
echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'sesskey', 'value' => sesskey()]);
echo html_writer::label(get_string('patch', 'local_bosonanceboostunion'), 'payload');
echo html_writer::tag('textarea', s($payload), ['id' => 'payload', 'name' => 'payload',
    'rows' => 10, 'cols' => 100, 'class' => 'form-control']);
echo html_writer::tag('button', get_string('preview', 'local_bosonanceboostunion'),
    ['type' => 'submit', 'name' => 'action', 'value' => 'preview', 'class' => 'btn btn-secondary']);
if ($result && $result['dryrun']) {
    echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => 'expectedhash', 'value' => $result['planhash']]);
    echo html_writer::empty_tag('input', ['type' => 'checkbox', 'name' => 'backupconfirmed', 'id' => 'backupconfirmed', 'value' => 1]);
    echo html_writer::label(get_string('backupconfirmed', 'local_bosonanceboostunion'), 'backupconfirmed');
    echo html_writer::tag('button', get_string('apply', 'local_bosonanceboostunion'),
        ['type' => 'submit', 'name' => 'action', 'value' => 'apply', 'class' => 'btn btn-primary']);
}
echo html_writer::end_tag('form');
echo $OUTPUT->footer();
