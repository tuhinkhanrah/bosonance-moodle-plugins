# Bonus multiple-choice questions

This alpha Moodle 5.3 question type awards the question's full mark to every
response, including a blank, when a deferred-feedback attempt finishes. It
preserves single-choice and multi-response controls but suppresses
answer-specific correctness and feedback. Use only where the official final
key awards all candidates marks; explain the bonus in general feedback. It
does not create attempts or grades for users who never start the quiz.

Install `bsbonuschoice` under `question/type/` and complete the Moodle upgrade
before importing XML of this type. Use deferred feedback and keep the quiz
slot mark equal to the positive question default mark. Test quiz submission,
gradebook totals, backup and restore on the intended site before production.
For the qbank API, install `local_bosonanceqbank` 1.3.11 or newer.
