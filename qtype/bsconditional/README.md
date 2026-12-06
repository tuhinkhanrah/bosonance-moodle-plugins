# Conditional multi-response questions

This Moodle 5.3 question type supports one scoring rule: all and only correct
selections earn full credit; a nonempty proper subset of correct selections
earns the configured fraction per selected correct option; any incorrect
selection earns the configured wrong fraction; a blank earns zero. It accepts
one or more correct options. It does not represent arbitrary conditional rules.
The partial fraction may equal the full mark when no proper subset can exceed
it, for example when either of two correct options earns full credit.
With `exactonly` set to 1 and `partialfraction` set to 0, any nonempty
selection other than the exact correct set earns `wrongfraction`. XML without
`exactonly` retains the original partial-credit behavior. This mode requires
version 0.2.0 or newer; upgrade existing installations before importing it.

Version 0.3.0 optionally accepts alternative exact sets via `<acceptedsets>`,
a JSON array of nonempty arrays of 1-based choice positions in original
answer order, e.g. `[[3],[3,5]]`. It requires `exactonly=1` and zero partial
fraction. Each listed set earns full credit; any other nonempty selection
earns the wrong fraction, and blank earns zero. The union of the sets must
match exactly the positive-fraction choices. Choice shuffling is supported.
Reordering or removing choices requires updating the positions. Explain the
accepted sets in general feedback; per-choice correctness and the single
right-answer summary are suppressed because they would be misleading.
This does not implement partial-credit rules for alternative sets.
Native Moodle XML import and older qbank versions do not guard against an old
plugin ignoring the field. Check that version 0.3.0 or newer is installed
before importing. Qbank API validation requires `local_bosonanceqbank`
1.3.11 or newer.

## Installation and use

Follow the [plugin installation steps](../../README.md#installation), copying
this directory to Moodle's `question/type/bsconditional`; complete the Moodle
upgrade before creating or importing questions of XML type `bsconditional`.
Qbank API preview/import additionally requires `local_bosonanceqbank` 1.3.8 or
newer; use 1.3.10 or newer for its exact-mode version safeguard. Native Moodle
XML import does not provide that safeguard. Historical extraction can produce
this type from a reviewed per-paper grading profile; see the
[pipeline guide](https://github.com/tuhinkhanrah/academic-content-pipeline#reviewed-historical-paper-grading).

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
