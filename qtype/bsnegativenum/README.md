# Negative-mark numerical questions

This Moodle 5.3 question type uses native numerical answers and tolerances,
plus a final wildcard answer whose negative fraction specifies the mark for
every attempted incorrect answer. Correct answers have fraction 100%; blank
responses score zero. Units and partial-credit numerical answers are not
supported. Grade fractions must be supported by Moodle XML grade matching.

## Installation and use

Follow the [plugin installation steps](../../README.md#installation), copying
this directory to Moodle's `question/type/bsnegativenum`; complete the Moodle
upgrade before creating or importing questions of XML type `bsnegativenum`.
Qbank API preview/import additionally requires `local_bosonanceqbank` 1.3.8 or
newer. Historical extraction can produce this type from a reviewed per-paper
grading profile; see the [pipeline guide](https://github.com/tuhinkhanrah/academic-content-pipeline#reviewed-historical-paper-grading).

The quiz must use deferred feedback and the question slot's maximum mark must
equal the question's default mark. Changing the slot mark later can rescale
existing attempts. Check quiz-level minimum grades and rounding separately.
Cross-course restore from a separate question bank with embedded files has not
been validated; test the intended backup and restore workflow separately.

Install on a test site first. This plugin does not convert existing questions,
alter existing attempts, or determine the correct historical paper rules.
Review the question, answer key, tolerances, scoring, import and quiz settings
before use.
