# Exam matching (+4/−1)

Moodle 5.3 source candidate for NEET Exemplar's all-or-nothing matching.
XML type `bsexactmatch` uses the native matching fields with an explicit
default grade of 4. At least two stems, three pairs/choices and two distinct
answer choices are required. Stems may share an answer; duplicate identical
stem/answer pairs are rejected to keep backup identity mapping unambiguous.
Empty stems with nonempty answers are distractors.

## Installation and use

Follow the [plugin installation steps](../../README.md#installation), copying
this directory to Moodle's `question/type/bsexactmatch`; complete the Moodle
upgrade before creating or importing this XML type. Qbank API preview/import
additionally requires `local_bosonanceqbank` 1.3.9 or newer. The pipeline does
not automatically convert extracted Exemplar questions to this type.

The -1 deduction is not established by the Exemplar source itself. Use this
type only when the intended quiz explicitly specifies that deduction; it
cannot represent a zero or different wrong-answer mark.

Exactly all correct pairs earn +4; any other nonempty response earns −1; blank
earns zero. Only deferred feedback and a 4-mark quiz slot are accepted at
attempt start. Moodle can later rescale existing attempts if the slot mark is
changed; do not change it during or after an exam. Per-part response analysis
is disabled because its native statistics assume additive marks.

Stem files use the `qtype_bsexactmatch/subquestion` file area, including editing,
rendering, XML and backup/restore. An isolated portable activity backup with a
quiz-local question restored its stem file and student attempt in another
course. However, when the source question was in a separate course question
bank, Moodle 5.3.1 restored the file into the course context while relocating
the question into a question-bank module context. The same context-mapping
problem was observed for native multichoice answer files. Do not rely on that
cross-course restore path for questions with embedded files.

This source is not deployed; validate in an isolated Moodle copy before use.
It does not convert existing questions or regrade attempts.
