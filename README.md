# Bosonance Moodle plugins

Source and Moodle PHPUnit tests (validated on Moodle 5.3.1):

| Plugin | Purpose | Guide |
| --- | --- | --- |
| `local_bosonanceblocks` | List blocks and update HTML blocks | [README](local/bosonanceblocks/README.md) |
| `local_bosonanceboostunion` | Reviewed settings/resource management, file-aware settings backups and native management portal | [README](local/bosonanceboostunion/README.md) |
| `local_bosonancecoursemanager` | Guarded course and content management | [README](local/bosonancecoursemanager/README.md) |
| `local_bosonanceqbank` | Question-bank inspection, import and guarded operations | [README](local/bosonanceqbank/README.md) |
| `qtype_bsconditional` | Conditional multi-response scoring | [README](qtype/bsconditional/README.md) |
| `qtype_bsnegativenum` | Numerical scoring with negative marks | [README](qtype/bsnegativenum/README.md) |
| `qtype_bsbonusnum` | Full marks for numerical attempts, including blanks | [README](qtype/bsbonusnum/README.md) |
| `qtype_bsbonuschoice` | Full marks for multiple-choice attempts, including blanks | [README](qtype/bsbonuschoice/README.md) |
| `qtype_bsexactmulti` | Fixed +4/-1 all-or-nothing multi-response | [README](qtype/bsexactmulti/README.md) |
| `qtype_bsexactmatch` | Fixed +4/-1 all-or-nothing matching | [README](qtype/bsexactmatch/README.md) |

Each plugin's README describes its supported Moodle version, installation,
grading or API limitations, and deployment status. The newer question types
are alpha; in particular, the exact types implement fixed +4/-1, not a
generic all-or-nothing policy. Do not deploy or import without reviewing the
relevant README and testing on an isolated Moodle site. The Boost Union
manager is also alpha; settings/resource writes require reviewed previews,
explicit backup confirmation and isolated staging validation.

The CLI clients are in [bosonance-moodle-cli](https://github.com/tuhinkhanrah/bosonance-moodle-cli);
site configuration and course templates remain in
[bosonance-moodle-site](https://github.com/tuhinkhanrah/bosonance-moodle-site).
This move does not install or upgrade plugins on any Moodle site.

## Installation

Back up the Moodle database and data directory and rehearse on an isolated
site. Copy each required plugin directory into the corresponding Moodle web
root directory: `local/<name>` or `question/type/<name>` for question types.
On the Moodle 5.3 layout the web root is `public/`. Complete the Moodle
upgrade through Site administration or its CLI, then configure the required
restricted web service and capabilities for the local plugins. Install the
question type before importing its XML. See each guide for dependencies,
grading, version constraints and additional deployment gates.

## Testing

Run the package-builder tests with `python3 -B -m unittest discover -s tests -p test.py`.
Moodle PHPUnit tests under each plugin require a configured isolated Moodle
test installation with the applicable plugins installed.