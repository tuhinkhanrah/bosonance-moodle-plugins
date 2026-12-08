# Bosonance course manager

Commands using `../bosonance-moodle-cli/` assume sibling checkouts and are
run from the plugin repository root.

Source candidate 0.6.27 adds an explicit total-duration option to assessment
quiz operations. A reviewed `durationseconds` requires
`secondsperquestion=0`; zero duration retains the legacy per-question mode.
The duration is bound to the preview hash, and a populated quiz with different
timing is rejected rather than retimed. Upgrade the plugin before using the
CLI's reviewed per-paper duration manifests.

Source candidate 0.6.25 accepts more than four chapter sections in grouped
subject plans while retaining the legacy subject-section limit. It also
corrects intermediate migration validation and new activity placement. The
course-manager suite and focused grouped migration tests passed in isolated
Moodle 5.3.1; review a fresh preview and backup before each deployment.

This Moodle local plugin provides inventory and opt-in course/content
operations used by the course lifecycle CLI:

- `local_bosonancecoursemanager_list_catalog`: returns course categories and
  courses, with IDs, hierarchy, names, visibility, and language metadata.
- `local_bosonancecoursemanager_catalog_entity_snapshot`: reads the core fields
  and course custom-field values for one exact course or category.
- `local_bosonancecoursemanager_catalog_entity_manage`: previews or explicitly
  creates, updates, or deletes one exact course or category through Moodle's
  supported APIs.
- `local_bosonancecoursemanager_course_shell`: previews or creates one hidden
  plugin-owned course from a reviewed, stable category path.
- `local_bosonancecoursemanager_course_structure`: previews or applies ordered
  subject sections, chapter subsections and empty activity shells from a
  reviewed structure plan.
- `local_bosonancecoursemanager_course_adoption`: separately previews or
  maps one explicitly selected existing hidden course.
- `local_bosonancecoursemanager_subject_adoption`: separately previews or
  maps one explicitly selected hidden subject section in a managed course.
- `local_bosonancecoursemanager_inspect_managed`: reads an explicitly selected
  course's actual identities, hierarchy, resource hashes and quiz references.
- `local_bosonancecoursemanager_pilot_chapter`: previews or provisions a fixed
  Physics chapter with HTML/PDF tutorials and an empty quiz shell.
- `local_bosonancecoursemanager_pilot_quiz`: previews or populates that shell
  from explicit confirmed question-bank import audit IDs.
- `local_bosonancecoursemanager_shared_bank_quiz`: previews or populates one
  separately managed hidden pilot quiz using an audited shared-bank import.
- `local_bosonancecoursemanager_shared_bank_chapter`: previews or provisions
  a reviewed Class 11 English Exemplar chapter and empty quiz in that pilot.
- `local_bosonancecoursemanager_primary_tutorial_resource`: previews or
  provisions or updates one checksum-verified tutorial resource beneath a reviewed chapter.
- `local_bosonancecoursemanager_primary_tutorial_resource_delete`: previews or
  separately deletes one exact managed tutorial resource.
- `local_bosonancecoursemanager_primary_bank_quiz`: previews or populates a
  primary quiz from individually audited shared-bank imports.
- `local_bosonancecoursemanager_assessment_quiz`: previews or populates one
  audited NEET Class 12 English previous-year or full-mock quiz.
- `local_bosonancecoursemanager_primary_chapter`: previews or provisions one
  reviewed NEET Class 11 English subject section, chapter subsection and empty
  quiz shell in a managed hidden course.

The inventory endpoint delegates listing to Moodle's core course APIs and limits the
response to identifying metadata. It is restricted to site administrators.
Inventory does not create, update, or delete Moodle data, and it does not expose
student or enrolment records.

## Installation

1. Use a disposable/local Moodle 5.3.1 installation first. Back up the
   database and Moodle data directory before installing on any shared site.
2. Copy this directory to Moodle's `local/bosonancecoursemanager` directory.
3. Complete the Moodle plugin upgrade through Site administration or Moodle's
   CLI.
4. Enable web services and the REST protocol. For inventory, create a
   read-only service containing only
   `local_bosonancecoursemanager_list_catalog`. Authorize the intended
   administrator and generate a token for that service.
5. For each write workflow, create a separate restricted service containing
   only its required functions (for example `course_structure`,
   `primary_tutorial_resource`, `primary_bank_quiz`, or `assessment_quiz`).
   Do not add write functions to the inventory-only service. Keep each write
   setting disabled until its preview/apply procedure and backup are reviewed.
6. Verify each selected function appears in Moodle's Web Services API
   Documentation. Test the CLI against localhost and compare inventory with
   the Moodle UI before enabling any writes.

The plugin does not change category or course data during installation.
Its `local_bcm_subjects` table stores only stable subject keys and course/section
IDs. Moodle course sections have no native `idnumber`; module identities use
native course-module idnumbers. `local_bcm_courses` records course ownership;
`local_bcm_adoptions` records explicitly mapped native IDs and category ancestry.

The 0.6.11 assessment endpoint is restricted to the managed hidden
`neet-ug:ncert:class12:english` course and is disabled by default via
`enableassessmentquiz`. It creates hidden quizzes in the mapped `Previous Year
Papers` or `Full Length Mock Tests` section from one exact audited XML import,
preserving question IDs, types, versions and marks.
It requires a fresh preview hash and uses unlimited attempts with explicitly
reviewed seconds per question and submission-only grace. Existing quizzes with
conflicting settings or slots are not adopted or altered. All historical paper
questions are included; optional-section rules are not represented.
Version 0.6.18 permits an explicitly requested, preview-bound rename of an
existing populated previous-year quiz from an exact `Year N` name to its
audited category's year and phase. It refuses collisions and attempts and
preserves the existing quiz and question slots. The existing write flag and
backup/exclusive-window requirements remain in force.

Primary chapter and Exemplar quiz population optionally accepts reviewed timing
values. Omitted values preserve existing behavior. Timing is applied only when
creating a quiz or populating a default empty shell; populated quizzes with
different settings are rejected. Enabling writes still requires the existing
per-operation flag, a restore-tested backup and exclusive local access.

## Reviewed ordered course structure and per-pattern quizzes (0.6.14)

`course_structure` consumes a hashed, read-only template plan and inventories
the exact managed target before changing anything. Apply creates only hidden
subject sections, chapter subsections, tutorial-resource shells, chapter
Text-and-media-area headings, pattern quiz shells, Exemplar quiz shells, and
Class 12 assessment sections; it never adopts or deletes unmanaged content.
It orders sections and modules through Moodle's course-format APIs, not direct
sequence-field writes. A fresh preview hash is required, and writes are
disabled by default with `enablecoursestructure`.

Tutorial population can fill a matching, exact-idnumber resource shell only
when it is still empty. Pattern quiz population requires the matching
`bcm:quiz-pattern:` identity and the exact filename-derived question type,
alongside the normal source-hash, qbank-import and quiz-slot checks. Assessment
quiz operations target the section mapping created by the structure step.
Enrolments, subscriptions, content upload beyond the dedicated tutorial
operation, and assessment inventory generation remain separate operations.

## Course shell and category paths (0.6.5)

The course proposal is the source of the destination category; the CLI no
longer accepts a numeric `--category-id`. Its ordered `category_path` describes
parents from root to leaf, with a semantic identity, deterministic
`bcm:category:` idnumber and Title Case name per node. The generated default
hierarchy matches production: `Online Test Series` → exam → class. For example,
JEE Advanced Class 11 is `Online Test Series` → `🚀JEE Advanced` → `🟢Class 11`.
Source-set and language variants share the same chain. Proposal idnumbers are
stable semantic keys, not Moodle numeric IDs.
The first node is a top-level category under Moodle's synthetic system root
(parent ID `0`), not under the site's default course category. Creating that
node requires category management capability in the system context.

`course_shell` resolves each node by stable idnumber, exact parent and exact
name. It reuses only an exact match, proposes absent nodes parent-first, and
rejects duplicate identities or unmanaged same-name categories. On an approved
new-course apply, missing course categories are created with Moodle's
`core_course_category::create()` and the hidden course is created in the leaf
category within the same delegated transaction. Existing courses must already
be in the resolved leaf category; this endpoint never moves or adopts an
existing course.

The category-path signature requires at least 0.6.5 / DB version 2026112705.
Local Moodle now runs 0.6.6. Keep `enablecourseshell` disabled except for an
explicitly reviewed, backed-up, exclusive localhost apply window.

## Explicit existing-course mapping (0.6.9 source candidate)

`course_adoption` maps one exact course and its explicit root-to-leaf
category IDs and proposal names. It preserves native course and category
idnumbers and never adopts or changes existing sections, modules or
categories. Preview displays the existing course names and content counts;
inspect the course separately before approval. The mapping is stored with the
native course idnumber and category ancestry, and later managed chapter access
fails if either changes. Existing unmanaged namesakes remain conflicts.

The target must be a hidden topics course with no enrolments or quiz attempts.
Only site administrators may use it. Applying requires an exact
fresh preview hash, explicit approval, and the separately disabled-by-default
`enablecourseadoption` plugin setting. It creates ownership and adoption rows
in a transaction and emits a course-adopted event. The course and category
records are not modified. Repeated matching mappings are no-ops.

This is an undeployed source candidate, not production adoption. The CLI
requires the exact native idnumber on managed chapter and content commands for
an adopted legacy course. Native chapter plans also require the proposal's
exact full name. Existing content requires explicit mappings; nothing is adopted by name.
Cooperating locks do not exclude UI or other plugin writers. Require an
exclusive window and a fresh restore-tested backup for any local apply.

`subject_adoption` separately maps an exact hidden ordinary subject or Class 12 assessment
section whose name matches the proposal subject. It requires the same managed-course
guards, an exact course identity, proposal hash, reviewed preview, explicit
approval and a distinct default-disabled `enablesubjectadoption` setting.
It registers only the subject mapping and emits an audit event. By default a
nonempty unmapped section is rejected. Version 0.6.19 adds an explicit
`allowpopulated` option on both preview and apply; the plan binds the inspected
course snapshot, but does not adopt or modify any activity. Later unmanaged
activities still block chapter provisioning. The hidden, unenrolled,
no-attempt course guards remain unchanged.

The 0.6.19 `module_adoption` endpoint separately maps one reviewed chapter,
tutorial resource, label or quiz to a managed identity without changing its
Moodle idnumber or content. It validates the exact parent and inspected
snapshot and requires a fresh server preview, explicit approval and the
default-disabled `enablemoduleadoption` setting. Module mappings are stored
separately; managed inspection exposes both the native `idnumber` and the
effective `managedidentity`. Existing names and content still have to satisfy
each downstream operation's guards. Resource replacement uses the existing
explicitly approved file update; arbitrary populated-quiz replacement is not
supported. Managed section/module deletion is blocked in courses with module
mappings; `module_unadoption` can explicitly remove an exact mapping without
deleting content. See the [CLI lifecycle guide](https://github.com/tuhinkhanrah/bosonance-moodle-cli/blob/main/scripts/course-lifecycle-manager/README.md)
for the refresh and approval sequence.

## Managed primary content (0.6.8 source)

The 0.6.10 source candidate also accepts `quizkind=exemplar` on the
`primary_bank_quiz` endpoint for a separately identified NCERT Exemplar quiz
in a managed NEET course. It verifies the class, subject and language category
scope, audited imports and exact quiz identity. The caller must additionally
verify the reviewed chapter-to-Exemplar association; category scope alone does
not prove that association. This does not provision full papers or deploy the
plugin.

The primary tutorial, tutorial deletion and quiz endpoints also accept the
plugin-owned hidden courses created by `course_shell`, including supported
exam, class and language variants.
They verify the course ownership, registered subject and deterministic chapter
and language-specific content identities; existing unmanaged modules are not
adopted. The 0.6.9 source additionally recognizes explicitly mapped courses.
The earlier shared-bank pilot remains supported. A populated managed quiz is
left unchanged when the chapter structure is rechecked. Case-only chapter or
quiz renames require explicit approval and remain restricted to empty quizzes.
Chapter provisioning checks the exact preceding managed chapter sequence;
missing, reordered, duplicate or unmanaged predecessors are conflicts.

This is a source candidate, not an automatic deployment. Each write still
requires its reviewed server preview, disabled-by-default feature flag, and
an exclusive backed-up apply window. The CLI has bounded, reviewed
chapter-shell, tutorial and audited primary-quiz batches. Production adoption
remains unsupported.
Question imports and source assets must still pass their individual checks;
missing or placeholder sources are not fabricated.

## Remote write allowlist

Read-only inspection and previews may target any HTTPS Moodle URL. Course
content writes additionally require the exact hostname to be configured in
both places:

1. In Moodle, set **Site administration → Plugins → Local plugins → Bosonance
   course manager → Remote write hostnames** to one exact hostname per line
   (or comma-separated). The direct settings page is
   `/admin/settings.php?section=local_bosonancecoursemanager`; the local-plugin
   management list is separate and may not provide a settings link. Wildcards,
   ports, paths and IP addresses are rejected.
2. In the CLI environment, set `MOODLE_WRITE_HOSTS` to the same exact
   hostname(s), comma-separated.

The Moodle `wwwroot` must use HTTPS on port 443. The default allowlist is empty, so remote
writes fail closed; loopback remains available for development. The client
and plugin both require an authenticated site-administrator service, and the
existing hidden-course, no-enrolment/attempt, feature-flag, exact-preview-hash,
backup and exclusive-window safeguards still apply. The fixed pilot and
shared-bank pilot endpoints remain localhost-only. This setting does not
deploy the plugin or authorize applying to any particular live site.

Version 0.6.17 corrects managed course-structure creation by checking actual
module instance names, loading the resource library for empty shells, and
retrieving Moodle's refreshed section cache correctly. It does not change the
write guards or populate tutorial files and quizzes.

## Local pilot contract

Register the pilot function in a **separate restricted service** for an
authorized site administrator. Keep the inventory service read-only, with no
pilot function. The pilot is registered as `write` even when previewing;
file-upload/download service permissions are not needed.

Parameters:

- `courseid`: explicit target course ID.
- `htmlbase64`, `pdfbase64`: base64 file bytes, each nonempty and at most 5 MiB
  after decoding; UTF-8 standalone HTML and a PDF with its header.
- `dryrun`: boolean, defaults to `true`.
- `expectedhash`: reviewed preview `planhash`, required to apply.

Returns `dryrun`, `planhash` (SHA-256), and five ordered `objects`: subject,
chapter, HTML, PDF, quiz. Each object has `key`, `action` (`create`/`keep`) and
`id` (section ID for subject; course-module ID for the rest; zero if absent).
Apply returns resolved post-apply IDs; its hash refers to the pre-apply plan.

Safety boundaries:

- Both preview and apply require a site administrator, loopback `wwwroot`,
  and the hidden `topics` course identified by `bosonance:automation:pilot`.
- Reject enrolled courses and courses with any quiz attempts.
- Apply additionally requires plugin config `enablepilot=1` (off by default)
  and an exact plan hash computed under a per-course Moodle lock.
- Creation uses core section, module, and file APIs with a DB transaction and
  normal Moodle module/section events. Preview does not stage files or mutate
  course content. Managed resource bytes are checked using SHA-256.
- Deterministic `bcm:pilot:physics:keph101:*` module identities and the subject
  mapping prevent duplicate creation. Unmanaged matching names, missing or
  mismatched parents/types/names/files and visible managed modules cause
  conflicts, not overwrites. The chapter endpoint recognizes the partial quiz
  populated by the separate quiz endpoint without modifying its slots.
  No general content update,
  deletion, name-based adoption, or question import is exposed.
- The lock cannot exclude Moodle UI/other plugin writers: operators must
  provide an exclusive-edit window and a separate backup. File storage and
  caches are not filesystem transactions; Moodle owns orphan-file cleanup.

Native `core_courseformat_new_module` only accepts quick-create targets, not
the populated content/settings/stable identifiers required here.
`core_courseformat_update_course` routes course-editor actions rather than a
complete content synchronization contract. This narrow endpoint calls
`course_create_section`, `course_update_section`, `create_module`, and Moodle's
file API; it does not write directly to core course/module tables.

See the [lifecycle CLI README](https://github.com/tuhinkhanrah/bosonance-moodle-cli/blob/main/scripts/course-lifecycle-manager/README.md)
for exact local commands and tested limitations. The local pilot service is
`bosonance_local_chapter_pilot`; its token profile is private and not part of
this repository. Pilot writes were disabled again after live verification.

## Read-only managed inspection (0.6.0)

`inspect_managed(courseid)` is an administrator-only **read** function for one
explicit non-site-home course. It does not require the pilot identities,
hidden status, zero enrolments, or any write flag; inspecting a legacy course
does not make it managed. It requires existing course/module contexts and
never creates missing contexts or adopts/repairs content.

The response contains actual course metadata, registered subject keys, all
section/module IDs and parent relationships, resource file metadata and
verified content SHA-1/SHA-256, quiz grades/behaviour, aggregate enrolment/
attempt counts, and fixed slot entry/version/question/source-context IDs.
No question text, answers, enrolment identities or file bytes are returned.
Only `mod_resource` files are hashed, not arbitrary module uploads or shared
question-bank attachments. Duplicate identities and dangling subject/parent
relationships are reported as warnings. Latest-version, random or missing
slot references remain explicitly unresolved; no version is guessed.

Limits: 1000 modules and sections, 10000 slots and resource files, 20 MiB per
resource file and 100 MiB total resource files. Unavailable/corrupt file
content and limit violations fail explicitly without a verified response.
`snapshotsha256` identifies observed metadata, **not an atomic snapshot or
apply authorization**; native UI/other writers are not locked out.

Use a restricted read-only service with uploads/downloads disabled. The CLI
can save a site/template-bound `review-only` target mapping after checking
the explicitly expected course idnumber, including an explicitly blank
legacy idnumber. A mapping recheck verifies every recorded target field,
but does not authorize updates or adopt any module. General adoption and
template-wide apply remain unimplemented; the bounded per-item tutorial and
quiz operations are documented below and do not inherit approval from a mapping.

Local verification inspected course **4** (3 registered subjects, 43 chapter
subsections/quizzes, 740 pinned references from context 16) and course **2**
(2 real tutorial resources with verified hashes, 30 quiz-private references
from context 22). A fresh mapped recheck produced identical observations,
with zero warnings. Nullable legacy module idnumbers are reported as empty
identities without backfilling the database.
Protected course/module/context/question/slot/file rows stayed unchanged.
A current full SQL/code/moodledata backup passed isolated restore verification
before the metadata-only upgrade. Tests pass **27** CLI cases and **36**
Moodle cases (**115** assertions). The temporary read service is disabled,
its tokens expired, and original services/cron/maintenance restored.
Production/staging were not changed.

## Local quiz population contract

Requires the existing `local_bosonanceqbank` import audit table. The inventory
and chapter endpoints remain usable without this optional integration.
Add `local_bosonancecoursemanager_pilot_quiz` only to the separate restricted
localhost pilot service, never to the read-only inventory service.

Parameters: `courseid`, `importids` (1-10 distinct confirmed import audit IDs),
`dryrun=true`, `expectedhash=''`. No XML upload, question content mutation, or
automatic import occurs in this endpoint. Imported questions must belong to
the managed quiz's own module context and exact category path
`chapterwise-question-bank/neet-ug/ncert-old/class11/physics/keph1dd/keph101/english`.
At most 100 ready, positive-mark multichoice/matching questions are accepted,
with one version per entry; duplicate-override imports are refused.

Response: `dryrun`, `planhash`, `quizcmid`, `action` (`populate`/`keep`),
`questioncount`, `totalmarks`, and ordered `questions` with `questionid`,
`entryid`, `version`, `qtype`, `maxmark`, `slot`, `slotid`. No question text or
answers are returned. The hash binds the target, imports, current question
definitions/options/tags, slots, and bank file metadata. Preview does not
create slots, stage files, or update grades.

Apply uses the existing opt-in write flag and locality/admin/hidden-course/
enrolment/attempt protections. It holds both the course pilot lock and the
existing qbank import lock; operators must still exclude UI/other writers.
Only an empty managed shell or an exact no-op repeat is accepted. A changed
or partially populated quiz is never repaired, reordered, or overwritten.
Source question defaults determine slot maxmarks; total grade equals their
sum, without rescaling or inferring new negative-marking rules.

Core `quiz_add_quiz_question` creates slots. The native quiz structure API pins
each slot to its imported version, and the native grade calculator recomputes
totals/maximum grade. Core `set_coursemodule_name` labels the resulting hidden
quiz `Chapter quiz (partial pilot)`. The transaction emits normal slot-created,
slot-version-updated, and course-module update events. A fresh chapter preview
continues to recognize this populated quiz.

Local validation imported all **30 available** English questions using the
existing qbank plugin, confirmed a full source-data export roundtrip and
native in-memory grading at **120/120**, and verified no-op repeat/stale-plan
and duplicate-import rejection. The source manifest is still in progress;
three planned XML files are absent. The quiz remains hidden with zero real
attempts. Both the course write flag and the dedicated import service were
disabled after testing; production and staging were untouched.

## Shared-bank quiz pilot contract (0.4.0)

The separate `shared_bank_quiz` endpoint does not widen the fixed quiz-private
pilot. It requires an administrator on localhost, a hidden `topics` course
with idnumber `bosonance:automation:shared-bank-pilot`, no enrolments or quiz
attempts, and a hidden deferred-feedback quiz with the exact requested name
(default `Exemplar quiz (shared-bank pilot)`). Its module idnumber must be
`bcm:shared-bank:` followed by the exact category path with `/` replaced by `:`.
No name-based adoption, course/quiz creation or template apply is exposed.

Parameters: `quizcmid`, `bankcontextid`, `importid`, `sourcesha256`,
`categorypath` (below `top`), `dryrun=true`, `expectedhash=''`, and optional
`quizname` (the exact name returned by `shared_bank_chapter`).
The source must be a shared `qbank` module, not a quiz-private or system
context. Bank view/use capabilities and each question's use permission are
checked in the source context; references use the target quiz context.
The audit must match the source context/hash and exact Exemplar category
for Class 11/12, subject, book code and language. Duplicate-override imports,
non-ready entries, repeated entries, modified question timestamps and any
entry with more than one version are refused. This pilot accepts at most
100 multichoice/match questions, pinned to their original version 1.

The response uses the same metadata-only schema as `pilot_quiz`. Its reviewed
hash binds source definitions/answers/tags, source files, bank identity,
managed target state, audit IDs/hash and slots. Apply requires the separate
default-disabled `enablesharedquiz=1` flag and an exact fresh hash. Only empty
shells or exact no-op repeats are accepted; drifted or partial slots fail.
Native slot/version/grade helpers are shared with the original pilot, without
copying/importing questions or altering their types/default marks.

Register only this endpoint in a separate restricted administrator service
with uploads/downloads disabled. Disable the service and write flag after
an approved window. The per-course/source-import locks do not exclude UI,
other services or global writers: restore-test a current full-state backup
and provide exclusivity before preview through apply. Ambiguous apply failures
require slot/audit inspection, never an automatic retry.

Focused validation passes 19 CLI tests and 25 database-backed plugin tests
(74 assertions), including unchanged quiz-private pilot behavior, cross-bank
version-pinned reuse, no-op repeats, source-hash/stale-answer rejection,
managed identities, attempted quizzes and disabled writes.

Local live verification used a separate hidden course 4, quiz module 13
(quiz 3/context 30), and import audit 10 from shared bank context 16.
Its 18 English Exemplar questions (15 multichoice, 3 match) have version-1
references and original 4-mark slots, total grade/sumgrades 72. Native
in-memory correct-response grading reaches that total within Moodle's
fraction-rounding tolerance; no attempts were saved.
An exact repeat kept all 18 slot IDs. The shared bank still has 740 entries;
the total question count remains 770, including the original 30 quiz-private
questions. Every pre-existing question/tag/quiz/slot/audit row remained
identical. A current full SQL/code/moodledata backup was independently restored
and verified before provisioning/populating this separate pilot.
The new service and `enablesharedquiz` flag are disabled, its token expired,
and original services/cron/maintenance restored. No production/staging changes
or population of all 43 chapter quizzes occurred in that initial slice.

## Shared-bank chapter provisioning contract (0.5.0)

The separate `shared_bank_chapter` endpoint retains the shared pilot's
localhost/admin/hidden-course/no-enrolment/no-attempt guards. Parameters are
`courseid`, `bankcontextid`, `importid`, `sourcesha256`, `categorypath`,
`chapterid`, `title`, `dryrun=true`, and `expectedhash=''`.
The CLI binds these to the reviewed Class 11 NEET `ncert` English Exemplar
proposal and verified import report. Source questions must pass the existing
audit, category, version and permission checks. No imports or tutorials occur.

Apply requires the separate default-disabled `enablesharedchapters=1` flag,
an exact fresh preview hash, and a restore-tested backup/exclusive window.
Native APIs create hidden subject sections, chapter `subsection` activities,
and empty deferred-feedback quizzes named `NCERT Exemplar - <reviewed title>`.
Subject keys are `shared:physics`, `shared:chemistry`, `shared:biology`;
chapter idnumbers are `bcm:shared-chapter:<chapterid>`. Quiz identities remain
source-category-based. The hash binds source data and relevant managed
hierarchy/slots. Unmanaged matching subject names or matching child names in
the intended parent conflict rather than being adopted. Identical chapter
titles in different subjects are valid, for example Thermodynamics.

Only the existing generic, correctly identified shared pilot quiz in General
can be renamed/moved once into its chapter, using the native course-format
module action; its module, slot and reference IDs are preserved. Other
misplaced or drifted managed content fails without repair.
The metadata-only response contains `dryrun`, `planhash`, `courseid`,
`subjectsectionid`, `chaptercmid`, `quizcmid`, `quizname`, and
`action` (`create`/`organize`/`keep`). Absent preview IDs are zero; apply
returns resolved IDs and `keep`. Population is a separate reviewed
`shared_bank_quiz` call using the returned exact `quizname`.

This is not general template apply, production-course adoption, or support
for other classes/languages. Restrict a temporary service to these two
functions, with uploads/downloads disabled, and always disable both flags,
disable the service/expire its token, and restore original site gates after
the window. Ambiguous failures require native state inspection, not retries.

Local rollout verified all **43** chapter subsections/quizzes in hidden course
**4**: Physics **14**, Chemistry **10**, Biology **19**, with **740** unique
version-1 references from site-home shared bank context **16**. All source
default marks are **4**, total maximum grade **2960** across the quizzes.
Native correct-response grading passed a **1e-6 per-question** tolerance
without saved attempts. Fresh applies kept every chapter/quiz/slot ID.
Original quiz module **13**, its **18** slots and **72** marks were preserved.
No questions/import audits were added: shared entries remain **740**, total
questions **770**. Protected source/answer/tag/audit/slot and unrelated quiz
rows, and all **163** stored file contents, remained unchanged.
Current full-state backups passed isolated SQL/file restore verification.
Both flags/services are disabled, tokens expired, original services/cron/
maintenance restored. Production/staging, tutorials and primary quizzes were
not changed. Focused tests pass **22** CLI tests and **31** Moodle tests
(**98** assertions).

## Response

The response contains `categories` and `courses` arrays.

Category entries contain `id`, `parent`, `name`, `idnumber`, `visible`,
`depth`, and `path`. Course entries contain `id`, `categoryid`, `fullname`,
`shortname`, `idnumber`, `visible`, and `lang`.

The response reflects what Moodle's core APIs return to the authorized
administrator. Keep production credentials read-only and use
`https://bosonance.com` only to inspect existing architecture. Use
`http://localhost` for plugin installation and development; do not use
staging until explicitly approved.

## Guarded course catalog operations (0.6.22)

`local_bosonancecoursemanager_catalog_operation` accepts `payload` (one JSON
object), `dryrun` (default `true`), and `expectedhash` (default empty).
It returns `dryrun`, `planhash` (SHA256), `action` (`create`, `update`, `keep`),
`objectid` (native ID, zero before creation), and `state` (JSON reviewed state,
or verified resulting state after apply). Apply requires the exact fresh preview
hash, site administrator access, `enablecatalogoperations`, and the existing
write-host policy. Preview never creates nodes or ownership records.

All keys below are required; unknown keys are rejected. Values are strings except
references, which also accept exact native integer IDs of catalog-owned objects,
and `curriculumclass`, which is an integer or null:

* Category: `{"kind":"category","identity":"bosonance-category-learning-programs","idnumber":"bosonance-category-learning-programs","name":"Learning Programs","parentid":"","description":"<p>Programs</p>"}`.
* Course: `{"kind":"course","identity":"bosonance-course-neet-ug-example","idnumber":"bosonance-course-neet-ug-example","shortname":"neet-ug-example","fullname":"NEET UG Example","categoryid":"bosonance-category-learning-programs","role":"subject","exam":"neet-ug","language":"english","deliveryprofile":"online","sourceset":"ncert","curriculumclass":11,"subject":"physics","summary":"<p>Description</p>","general":"<p>General section</p>"}`.
* Link: `{"kind":"link","sourceid":"bosonance-course-neet-ug-hub","targetid":"bosonance-course-neet-ug-example"}`.

Category `parentid`, course `categoryid`, and link `sourceid`/`targetid` accept
managed kebab identities or exact Moodle integer IDs with the same strict catalog
ownership checks. Empty string or integer zero `parentid` means the root.
Numeric strings are not accepted as IDs. Create parents before children.
Identities equal idnumbers, use the shown kebab-case prefixes, and have at most
100 bytes. Names/shortnames never cause adoption. Existing native objects without
the exact `local_bcm_catalog` ownership record block the operation. Parent moves,
identity changes, publishing, deletion, and role/exam/language/profile/selection changes are
not supported. Native IDs and other content remain unchanged on metadata updates.
Categories support exact name/HTML description updates; courses support exact
fullname/shortname/HTML summary and General-section HTML summary updates.
New courses are hidden topics courses. Existing courses must remain hidden/topics
with no user enrolments or quiz attempts.

Roles are `subject`, `hub`, `assessment`, and `sample`; exams are `neet-ug`,
`jee-main`, `jee-advanced`, and `wbjee`. Languages are `english`, `english-hindi`,
and `english-bengali`, excluding JEE Advanced/Bengali and WBJEE/Hindi.
Only the reviewed catalog's `online` delivery profile is currently supported.
Role metadata is immutable provenance stored separately from legacy ownership.
Subject courses additionally require a nonempty kebab-case `sourceset`, integer
`curriculumclass` 11 or 12, and exactly one supported `subject` (`physics`,
`chemistry`, and `biology` for NEET UG; `physics`, `chemistry`, and `mathematics`
for the other exams). All other roles require `sourceset:""`,
`curriculumclass:null`, and `subject:""`. Selections are explicit; none are
inferred from a course name or parsed from its kebab identity.

Links require catalog-created hub → subject/assessment courses with identical
exam/language/profile metadata. Meta enrolment must be enabled. Moodle stores the
meta instance **on the target**, with `customint1` pointing to the source hub.
Unmanaged/duplicate existing links, cycles (including unmanaged and disabled
native edges), incompatible roles, and populated endpoints block writes.
The plugin serializes catalog changes with the existing catalog/per-course locks,
re-reads state, checks the preview hash, uses a transaction, and verifies the result.
Out-of-band core writes do not participate in plugin locks; do not run concurrent
administrator/core catalog changes during reviewed apply.

The catalog endpoint itself creates metadata and relationships only. Content uses
the existing separate reviewed endpoints described below. Missing reviewed assets
and question-bank audit records remain import blockers. No live-site schema
upgrade or catalog write is implied by installing this code.

### Role-aware content reuse

`catalog_provenance` validates and resolves the real catalog ownership record,
without inserting into `local_bcm_courses` or synthesizing a combined-course
identity. Existing legacy ownership, adoption and identity validation remain in
place for legacy courses. Simultaneous legacy/catalog ownership is a conflict.

* `course_structure`: pass the real kebab identity in `desiredjson.course_identity`.
  A subject accepts exactly its selected subject section and no assessment
  sections. An assessment accepts no subject sections and exactly
  `full-length-mock-tests` / `previous-year-papers`, using the existing canonical
  titles and managed-section mappings. The optional `assessment-years` layout
  creates year subsections newest first for both kinds. Its reviewed preview
  moves only matching, audited managed quizzes from the parent section; it never
  recreates or renames them. Unknown content, mismatched identities or audit
  evidence, and stale previews block the move. Hidden assessment courses with
  enrolments or attempts may use this migration, which preserves quiz IDs,
  slots, attempts and grades. Existing flat layouts remain supported.
* `primary_chapter`, `primary_tutorial_resource`, `primary_bank_quiz`, and tutorial
  deletion accept a subject only when its chapter identity's
  `exam:source:class:subject:chapter` matches all four stored selections. Chapter,
  tutorial, and quiz hashes retain the existing module identity conventions:
  metadata `english-hindi` / `english-bengali` becomes the content language token
  `english+hindi` / `english+bengali` (bank path token `english_hindi` /
  `english_bengali`). This is language encoding, not course-identity aliasing.
  NEET NCERT Exemplar reuse requires a subject explicitly selected from `ncert`.
* `assessment_quiz` accepts standalone assessment ownership and derives
  `bcm:assessment:sha256(actual-kebab-course-identity:kind:categorypath)[:32]`.
  Run `course_structure` first to provision its owned assessment sections.
  Previous-year paths must be
  `previous-year-question-bank/{exam}/{year[-pi|-pii]}/{paper segments}/{language}`;
  full mocks must be
  `full-length-mock-papers/{exam}/{year}/{language}/test_NNN/{paper}`.
  Supported paper IDs include `full_paper`, JEE `paper1`/`paper2`, and WBJEE
  `mathematics`/`physics_chemistry` as appropriate to the exam.
  Exact stored exam/language must match; empty/control/traversal segments are
  rejected. Historical paper segment names may include spaces and colons.
  Existing source audit, question-type, marks, timing and rename checks remain.
  Set `yeargrouped` to require the managed year subsection; a missing or invalid
  subsection blocks the operation and the requirement is bound to the preview
  hash. The default is false for legacy callers.
  In a grouped course with existing enrolments or attempts, the endpoint can
  verify an existing populated quiz but cannot create, populate or rename one.
  Legacy assessment courses retain their original NEET UG Class 12 English
  restriction; this does not broaden legacy source acceptance.
* Hubs and samples reject content and structure endpoints. Subjects cannot receive
  full-paper assessments; assessment courses cannot receive subject content.
* `inspect_managed` keeps its existing strict response shape and native course /
  module identities for every role. Catalog ownership/provenance participates in
  its snapshot hash, without adding unrecognized wire fields; legacy snapshots
  keep their existing hash construction.

All routes retain administrator/host policy, hidden/topics, no-user-enrolment,
no-quiz-attempt, exact section/module ownership, capability, flag, lock, audit,
transaction and preview-hash checks. Content hashes bind catalog ownership and
selection provenance (plus site/user), so changing provenance invalidates a
reviewed preview. No bypass of guards or name-based adoption is used.

## Tests

Catalog-operation validation: **16 tests / 45 assertions**, including numeric
and kebab-identity references, exact HTML updates, stale previews, ownership,
hub-content rejection, populated/published courses, link direction, unmanaged
links, cycles, and language constraints. The combined catalog/content focused
suite passes **24 tests / 90 assertions**, including actual subject tutorial/quiz
and standalone bilingual assessment population from isolated audited fixtures,
cross-selection rejection, provenance-stale hashes and quiz attempts.
The full course-manager regression suite passed **147 tests / 690 assertions**;
the final focused run additionally covers provenance-aware inspection snapshots
and rejection of immutable selection changes. All 67 plugin PHP files passed lint,
and the schema XML parsed successfully.

The new code was tested with a read-only container overlay, without replacing
the shared site's installed plugin or upgrading its live tables:

```bash
docker run --rm --volumes-from moodle_app \
  -v "$PWD/local/bosonancecoursemanager:/var/www/html/public/local/bosonancecoursemanager:ro" \
  --network container:moodle_app --user www-data --entrypoint php \
  netresearch/moodle:5.3.1 /var/www/html/vendor/bin/phpunit \
  --configuration /var/www/html/phpunit.xml \
  /var/www/html/public/local/bosonancecoursemanager/tests/catalog_operation_test.php
```

Run from the plugin repository root. If necessary, first use the same overlay
with `/var/www/html/public/admin/tool/phpunit/cli/util.php --upgrade` instead of
the PHPUnit arguments; this upgrades only Moodle's isolated PHPUnit tables.
Select `--testsuite local_bosonancecoursemanager_testsuite` for the whole suite.

Run the plugin test from the Moodle checkout's test working directory after
installing the plugin and initializing Moodle's PHPUnit test database:

```bash
docker exec --user www-data moodle_app php /var/www/html/vendor/bin/phpunit \
  --configuration /var/www/html/phpunit.xml \
  /var/www/html/public/local/bosonancecoursemanager/tests/external_test.php
```

The course-shell category path tests run with the same configuration:

```bash
docker exec --user www-data moodle_app php /var/www/html/vendor/bin/phpunit \
  --configuration /var/www/html/phpunit.xml \
  /var/www/html/public/local/bosonancecoursemanager/tests/course_shell_test.php
```

Version 0.6.6 is deployed locally. The WBJEE Class 11 category-path plan and
server preview were read-only; no categories or courses were created. The
restricted primary-chapter service was restored as a custom service after the
upgrade removed its incorrectly plugin-owned predecessor; its authorization
and function are unchanged, and it has no tokens.

The four existing local Physics chapters and empty quizzes have been migrated
from their legacy uppercase names to their Title Case proposal names. Their
module identities are unchanged and all four preview as `keep`.
Version 0.6.6 previews an exact managed, case-only chapter and empty
quiz rename as `update`, including the current names and a state-bound hash.
Apply requires the usual write flag and hash plus explicit `allowupdate`.
It rejects changed wording, unowned or ambiguous names, stale previews and
nonempty quizzes; no existing content is adopted. The local migration used a
fresh restore-tested backup and an exclusive maintenance window.

The course management plan tracks the later template-generation,
course-update, and broader plugin capability phases.

## Reviewed primary tutorial and quiz operations (0.6.2)

The primary-content CLI now has separate `primary-tutorial-resource` and
`primary-bank-quiz` commands. Each accepts the saved read-only primary-content
plan, the exact hidden pilot course, chapter identity, and a new private output
path. Tutorial operations read one HTML/PDF asset from the explicit artifact
root and verify its planned SHA-256. Quiz operations require one qbank import
result per planned XML and verify each XML hash, category, question ID/type,
generated default mark and audit ID before the request.

The tutorial endpoint accepts only verified Class 11 English assets, hidden
subsection parents with the exact shared-chapter idnumber, and exact
plugin-managed resource identities. It creates an absent resource, keeps an
exact match, or proposes a checksum-bound file update; changing an existing
file requires `--approve-update`. The separate
`prune-primary-tutorial-resource` operation deletes only an exact hidden
managed resource after review of its module ID, stable idnumber, and current
file hash. It requires `--approve-delete`; ordinary create/update operations
never delete content. The quiz endpoint accepts up to 250 supported questions
from the shared bank, including numerical questions, and preserves their
generated question types and default marks. It pins original shared-bank
question versions and only creates an empty quiz or performs an exact no-op
repeat.

All operations default to dry-run. Apply requires a fresh reviewed response
hash, an independent backup, an exclusive edit window, localhost, the hidden
`bosonance:automation:shared-bank-pilot` course, zero enrolments/attempts, and
the default-disabled `enableprimarycontent` flag. Each operation is limited to
one tutorial resource or one quiz; operators must rerun the plan and inspect
the result for every action. Use a separate restricted service for write
functions, never the inventory service. At the time of this earlier 0.6.2
pilot, these endpoints were declared in code but the plugin database had not
been upgraded and no write service had been registered or used; no course
content was written. That deployment snapshot is historical; confirm the
installed plugin version, current service registration, and per-operation
write settings before using any write endpoint.
The `kech103` full-credit fractions and dependent hashes have been corrected
in source and combined XML; imports and grade review remain separate operator
actions. The focused Moodle suite passes **41 tests/159 assertions**.

## Course/category CRUD (0.6.16)

The `catalog-entity` CLI command supports exact-ID inspection and create,
update, and delete operations. Course fields use Moodle's core course create
and update API allowlist, including course custom-field values. Category
fields are `name`, `idnumber`, `parent`, `description`, `descriptionformat`,
`theme`, and `visible`. Computed/internal database fields, arbitrary columns,
course custom-field definitions, and category custom fields are not supported.

Every write is server-disabled by default with `enablecoursecategorycrud`.
Preview and apply are separate calls: the CLI takes a fresh preview, compares
its hash with `--expected-plan`, and requires `--confirm`, a backup, and an
exclusive edit window before sending the write. Existing entities require
their exact current name and idnumber. Course deletion additionally requires
`--allow-unmanaged` for courses not owned by the plugin and `--allow-populated`
when modules, enrolments, or quiz attempts exist. A category may be deleted
only when it has no courses, child categories, cohorts, question-bank
categories, content-bank items, or event subscriptions; it will never
recursively delete those records. Changing a managed entity's `idnumber` can
break matching with its stable course-template identity; review that impact
before applying the change.

Inspect an exact entity without enabling writes:

```bash
python3 ../bosonance-moodle-cli/scripts/course-lifecycle-manager/manage-moodle-courses.py --url "$MOODLE_URL" catalog-entity \
  --entity-type course --operation inspect --entity-id 123 \
  --output /private/path/course-snapshot.json
```

For create/update, pass a private JSON object in `--fields-file`. Review the
preview output, then repeat the exact command with `--apply`, the reviewed
`--expected-plan`, `--confirm`, `--backup-confirmed`, and `--exclusive`.
Deletion uses `--operation delete` with the exact ID, `--expected-name`, and
`--expected-idnumber` (pass `''` when blank). Test CRUD only against disposable
local courses/categories before enabling it on a shared Moodle site.

## Managed deletion and write controls (0.6.15)

The plugin settings page now exposes every write-enable switch used by the
course-management services. All write switches default to off, including
course shell creation, course/subject adoption, course and primary structure,
primary content, assessment quizzes, local pilots, shared-bank operations,
managed deletion, and course/category CRUD. Enable only the operation currently being tested; the
switch is an additional server-side gate, not a replacement for the CLI's
review hash, exact target identities, backup confirmation, exclusive window,
or administrator authorization.

The `delete-managed` CLI command previews or deletes one exact managed course,
ordinary section, or course module through Moodle's core deletion APIs. It
requires an existing plugin-owned/adopted course mapping; arbitrary database
fields/columns are never deleted. Whole-course deletion lets Moodle remove
course custom-field values as part of normal course cleanup. Course
custom-field values can be edited with `catalog-entity`; custom-field
definitions and category custom fields are not managed by this plugin.

```bash
python3 ../bosonance-moodle-cli/scripts/course-lifecycle-manager/manage-moodle-courses.py --url "$MOODLE_URL" delete-managed \
  --course-id 123 --course-idnumber 'bcm:course:...' \
  --target-type module --target-id 456 --target-name 'Chapter PDF' \
  --target-module resource --target-idnumber 'bcm:tutorial:...' \
  --output /private/path/delete-preview.json
```

Review the private JSON preview and its counts/hash. Apply only by rerunning
the same exact target arguments with `--apply --expected-plan PLAN_HASH_FROM_REVIEW
--confirm-delete --backup-confirmed --exclusive`. If the preview identifies
enrolments, quiz attempts, or nested content, include `--allow-populated` on
both preview and apply; it is bound into the hash. A fresh preview mismatch
aborts before the apply request. Never test deletion against production until
the plugin is deployed and upgraded locally and these CLI and Moodle tests
have passed against a disposable managed course.

## Primary chapter structure (0.6.4; deployed locally)

`primary_chapter` is a create-only structure operation for course identity
`neet-ug:ncert:class11:english`. It refuses unowned, visible, enrolled or
attempted courses, name-based adoption, mismatched subject mappings, and
conflicting chapter/quiz modules. A successful operation creates or verifies
the managed subject mapping, a hidden chapter subsection, and an empty hidden
quiz. It imports no questions, creates no tutorials, and changes no existing
content. Apply is controlled by the default-off `enableprimarystructure`
config and an exact server preview hash.

The CLI accepts only an intact, read-only `plan-template` report bound to the
same proposal, course ID and verified question XMLs. It handles one chapter
per invocation; process subject and chapter entries in the proposal's order
to preserve Moodle display order. A restricted web service must expose
`local_bosonancecoursemanager_primary_chapter` separately from inventory and
question-bank services. Version **0.6.4 / 2026112704** is deployed on
localhost, and its dedicated service is admin-restricted with file transfers
disabled.

The first four applied chapters are NEET Class 11 English Physics `keph101`
(“Units and Measurements”), `keph102` (“Motion in a Straight Line”),
`keph103` (“Motion in a Plane”) and `keph104` (“Laws of Motion”) in hidden
course 5. They share the hidden Physics subject section and each has a hidden
chapter subsection and empty hidden quiz. None of the quizzes has question
slots or attempts; no tutorials, question content or enrolments were added.
The short-lived service tokens were revoked and the default-off write flag was
returned to its unset state after each apply. Production and staging were not
changed. The isolated Moodle PHPUnit tests pass **3 tests/19 assertions**.
