# Conditional multi-response questions

This Moodle 5.3 question type supports one scoring rule: all and only correct
selections earn full credit; a nonempty proper subset of correct selections
earns the configured fraction per selected correct option; any incorrect
selection earns the configured wrong fraction; a blank earns zero. It accepts
one or more correct options. It does not represent arbitrary conditional rules.

## Installation and use

Follow the [plugin installation steps](../../README.md#installation), copying
this directory to Moodle's `question/type/bsconditional`; complete the Moodle
upgrade before creating or importing questions of XML type `bsconditional`.
Qbank API preview/import additionally requires `local_bosonanceqbank` 1.3.8 or
newer. Historical extraction can produce this type from a reviewed per-paper
grading profile; see the [pipeline guide](https://github.com/tuhinkhanrah/academic-content-pipeline#reviewed-historical-paper-grading).

In Moodle XML, positive choice fractions identify correct options and sum to
100%; they do not themselves determine partial marks. The `partialfraction`
and `wrongfraction` elements contain fractions of `defaultgrade` and are
stored to seven decimal places. For example, with default grade 4, use 0.25
and -0.25 for +1 per selected correct option and -1 for any incorrect choice.

Use deferred feedback and keep the quiz slot mark equal to the question default
mark. Changing the slot mark later can rescale existing attempts. Per-choice
statistics are disabled because native multichoice assumes additive scoring.
Check quiz-level minimum grades and rounding separately.
Cross-course restore from a separate question bank with embedded files has not
been validated; test the intended backup and restore workflow separately.

Install on a test site first. This plugin does not convert existing questions,
alter existing attempts, or determine historical paper rules. Review the
question, answer key, scoring, import and quiz settings before use.
