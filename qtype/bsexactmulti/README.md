# Exam multi-answer (+4/−1)

Moodle 5.3 source candidate for NEET Exemplar's all-or-nothing multi-answer
questions. XML type `bsexactmulti` uses native multichoice fields,
`<single>false</single>`, and default grade 4. Positive fractions identify
correct choices and must total 100%; zero or negative fractions identify
incorrect choices. Fractions do not award partial credit.

## Installation and use

Follow the [plugin installation steps](../../README.md#installation), copying
this directory to Moodle's `question/type/bsexactmulti`; complete the Moodle
upgrade before creating or importing this XML type. Qbank API preview/import
additionally requires `local_bosonanceqbank` 1.3.9 or newer. The pipeline does
not automatically convert extracted Exemplar questions to this type.

The -1 deduction is not established by the Exemplar source itself. Use this
type only when the intended quiz explicitly specifies that deduction; it
cannot represent a zero or different wrong-answer mark.

Exactly all correct selections earn +4; every other nonempty selection earns
−1; blank earns zero. Only deferred feedback and a 4-mark quiz slot are
accepted at attempt start. Moodle can later rescale existing attempts if the
slot mark is changed; do not change it during or after an exam. The native
per-choice statistics analysis is disabled because it assumes additive marks.

This source is not deployed; validate on an isolated Moodle copy before use.
It does not convert existing questions or regrade attempts.

Backup/restore of question definitions was tested for identical-question reuse
and recreation in another course. In Moodle 5.3.1 an activity import after
deleting the original question left an embedded answer file in the old context
instead of the restored question's context; the same occurred with native
multichoice. Do not rely on that restore path for questions with embedded files.
Student-attempt backup/restore has not been tested.
