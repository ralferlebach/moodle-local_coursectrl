# Effect of a change (Local #57)

Every batch and every undo compares the course before and after it. The history links to the result
("See the effect"), which can be downloaded as JSON (`local_coursectrl/impact`, version 1: ids, dates and
codes, no names).

## What is compared

`local\impact\course_state` reads Moodle's own tables twice, with the same time base and the same group
constellations. No learner data is involved: reachability is that of hypothetical learners without
progress, one per group profile of the deep analysis.

| Facet | Content |
|---|---|
| Settings | Dates of modules, completion and restrictions; visible, completion tracking, pass grade, other restrictions, criteria of the course completion |
| Reachable | Never, later, always per activity and profile, from the evidence graph |
| Course completion | The same for activities the course completion needs |
| Findings | Results of the consistency check |
| Deadlines | Ahead or over |
| Calendar | Entries of the activities in Moodle's calendar |

Two equal courses have the same hash; an undo that restored everything is recognisable by that.

## What it says

*Effect*: worse, unclear, better, or changed without a judgement (a moved date is neither good nor bad).

*Cause*: "changed by this action" only for the fields the batch itself recorded. Consequences are assigned
to the action only when nothing else changed in the meantime; otherwise the report says that they cannot be
assigned with certainty, and names the foreign change.

## Limits

- Texts, grades, real progress and other plugins are not compared; the page says so.
- Cost: two readings of the course, on the reference machine 0.1 s for 100 and 0.5 s for 500 activities
  each.
- When the number of group constellations is cut, the page says so.
- At most 500 differences are stored; the counts are complete.
- The comparison never prevents a change. If it fails, the batch says "not evaluated". Site setting
  *Evaluate the effect of changes* switches it off.
- Changes of dates in texts (text review) have their own record of the text before and after and no
  comparison.

Tests: `tests/local/impact/impact_test.php` (single shift, several modules, partial failure, undo by hash,
foreign change, no learner data, failure, export), each against the tables of the modules.
