<?php
$string['pluginname'] = 'Conditional multi-response';
$string['pluginname_help'] = 'All correct selections earn full credit. A proper subset earns the configured fraction per selected correct option. Any wrong selection earns the configured wrong fraction. A blank earns zero. Use deferred feedback.';
$string['pluginnameadding'] = 'Adding a conditional multi-response question';
$string['pluginnameediting'] = 'Editing a conditional multi-response question';
$string['pluginnamesummary'] = 'Multi-response with per-correct partial credit and a wrong-selection mark.';
$string['partialfraction'] = 'Partial fraction per correct selection';
$string['wrongfraction'] = 'Fraction for any wrong selection';
$string['exactonly'] = 'Require the exact set (partial fraction must be zero)';
$string['acceptedsets'] = 'Alternative accepted sets (JSON option positions)';
$string['acceptedsets_help'] = 'Optional JSON array of distinct nonempty arrays of 1-based choice positions, for example [[3],[3,5]]. Requires exact-set mode. The positive-fraction choices must be exactly the union of the accepted sets.';
$string['invalidoptions'] = 'Provide a positive default mark, multiple selection, correct-choice fractions totalling 100%, and valid partial and wrong fractions.';
$string['unsupportedbehaviour'] = 'Conditional multi-response questions require deferred feedback.';
$string['invalidmaxmark'] = 'The quiz maximum mark must match the question default mark.';
$string['privacy:metadata'] = 'The conditional multi-response question type stores no personal data beyond Moodle question and attempt data.';
