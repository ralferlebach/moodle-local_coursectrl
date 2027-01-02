# Learner services

Issues: [#58](https://github.com/ralferlebach/moodle-local_coursectrl/issues/58) (ranking), [#59](https://github.com/ralferlebach/moodle-local_coursectrl/issues/59) (day context), [#60](https://github.com/ralferlebach/moodle-local_coursectrl/issues/60) (reminders, calendar), [#61](https://github.com/ralferlebach/moodle-local_coursectrl/issues/61) (status); Learn Tip #2, #3, #5, #8, #9, #10. Since 1.3.0 (2026122300).

Three things stay apart: **facts** from the [evidence graph](evidence-graph.md), the **order** of tips, and **personal wishes**. Wishes and signals change the order and the suggested day. They never change access, a deadline or a fact.

## Contract (version 2)

`local_coursectrl_get_my_recommendations(courseid)`: for the calling user only, capability `local/coursectrl:viewownrecommendations`, nothing is cached or stored. The structure is declared and described in `classes/external/get_my_recommendations.php`.

| Field | Content |
|---|---|
| `tip`, `alternative` | activity that can be worked on now, `reasons` (one or two: `code`, `value`, `label`), `deadline`, `minutes` (time limit set by the teacher), `certain`, `aside`, `plan`, `reminder`, `ranking` |
| `activities[]` | name, links, completion, grade, outcome, deadline, `still_reachable`, `still_open`, `status` ([learner status](evidence-graph.md#learner-status-evidence_graphstatus-61)) |
| `counts`, `progress` | numbers of activities; `progress` only of course completion criteria, with those whose result is not published |
| `recent` | activity really completed in the last 15 minutes |
| `goals`, `leads`, `choices` | goals to choose from, lead times for reminders, choices for today |

Version 1 (`reason` as single value) is no longer served. Learn Tip checks the version and every field, and shows a message instead of partial data.

## Ranking

Candidates are the activities of the filter `still_open`. A locked activity can only appear as a reason ("needed for …"). `ranker` is a pure function; the order of the input does not matter.

| Signal | Points | Source |
|---|---|---|
| `urgency` | 4000 on the last suitable day, 600 up to 3, 400 up to 7 suitable days | own deadline, study days |
| `recovery_possible` | 2000 | graph |
| `completion_required` | 1000 | course completion criterion |
| `goal_relevance` | 300 | goal chosen by the learner |
| `learning_need` | up to 150, half if uncertain | provider |
| `unlock_impact` | 100 + number, at most 199 | graph |
| `short_step` | 90 | learner asked for it, time limit up to 10 minutes |
| `milestone` | 50 | badge that can still be reached |

Activities whose state is not known come after all others, activities put aside today after those. Ties: earlier deadline, then course order. The points express priorities set by design. They are not estimated from data, and no learning gain is claimed.

**Deadline of a learner:** quiz, assign, lesson, SCORM and workshop report the learner's own date with overrides and extensions through the [recovery facts](evidence-graph.md#recovery-facts-localcontractrecovery_provider); other modules use the date of the activity. The expected completion date counts as well.

## Day context

`institutional_calendar::get_day('2026-06-04')` or `for_timestamp()` returns a `day_context`:

| Field | Content |
|---|---|
| `date`, `timezone`, `country`, `region` | the day at the institution; settings *Time zone of the institution* and the region of the calendar providers |
| `weekend` | Saturday or Sunday; neither a holiday nor lecture-free by itself |
| `entries[]` | `type` (`public_holiday`, `school_holiday`, `lecture_free`, `exam_period`, `institution_closed`, `teaching_day`, `unknown`), `name`, `scope` (national, regional, institution), `source`, `confidence` |
| `is_institutionally_free` | `yes`, `no`, `unknown` |
| `reason` | which rule decided |

Rules, in this order:

1. `teaching_day` in the manual calendar: not free, whatever else is entered.
2. An entry of a type the institution declared free (setting, default: public holidays and closing days): free.
3. An own entry without a type, a regional holiday without a configured region, or a source without an answer: unknown.
4. No source enabled: unknown.
5. Otherwise not free, also on weekends, in school holidays and in lecture-free periods.

A holiday of another region is ignored. Unknown is never treated as free. Data comes from the calendar providers and their site cache (`caldata`, filled by the scheduled task, no request while a page is built); it holds no personal data. Personal Moodle events are never read. Scope is the site; there is no course- or tenant-specific calendar.

## Personal settings

| What | Stored as | Scope | Ends |
|---|---|---|---|
| Weekend, free days, time of day, quiet hours, single days | user preference `local_coursectrl_timeprefs` | learner, all courses | when removed; past days are dropped |
| Goal, short steps, activities put aside | user preference `local_coursectrl_choices_<courseid>` | learner and course | choices for today at midnight of the learner; all of it with the course |

Only the learner can read and change them, on `mylearning.php` or through the forms of Learn Tip (POST with session key). There is no function for other users, and no report. Without settings every day counts the same.

`study_days` combines them: a single-day entry decides alone; otherwise a day that is kept free stays free. `plan()` returns the suitable days until the deadline, a suggested day and a conflict (`deadline_on_free_day`, `free_days`).

## Signals

Contract `learner_signal_provider`, callback `<component>_coursectrl_learner_signals()` in `lib.php`. Included: competencies of the course as goals, course badges as milestones, and two optional sources for the learning state (below). Setting *Additional signals* switches each source off.

* Types: `goal_relevance` (label, goal id), `learning_need` (0 to 1, confidence), `milestone` (label, further activities needed).
* Signals are checked: unknown types, foreign activities and malformed values are dropped, labels become plain text.
* A provider that throws loses its signals; the answer stays complete.
* A milestone is dropped when another activity it needs is hidden, finally failed or can never be opened.
* All activities are passed at once. A provider has to check its own capabilities, must not pass on hidden grades, and must not use clicks as evidence.

### Knowledge from quizzes, STACK and CATQuiz (Learn Tip #5)

Two sources, **off until the site switches them on** (setting *Additional signals*). Both need a decision of the teacher: which activity trains which topic. It is made with **tags**; nothing is guessed from names, clicks or time spent.

| | Own answers in quizzes | Adaptive tests of CATQuiz |
|---|---|---|
| Source | last finished attempt of every quiz of the course; automatically or manually graded answers of any question type, e.g. `qtype_stack` | results per scale of the last finished test in the course (`local_catquiz\local\result`, from 1.2.0) |
| Topic | question and activity have the same tag | the activity has the name of the scale as tag |
| Need when | the share of points is below 60 % even at the upper end of the 90 % Wilson interval, at least 3 answers | ability plus one standard error is below the threshold (setting, default 0) |
| Certain when | at least 8 answers | the same holds for 1.645 standard errors (90 %) |
| Left out | hidden quizzes and grades, reviews that do not show whether an answer is right, previews, running attempts, ungraded answers | hidden tests; scales CATQuiz marks as hidden, not reported or too imprecise; results without a standard error |

* A certain need weighs up to 150 points, an uncertain one half. The learner reads "fits your current level" or "may fit your current level" and the topic, never a value.
* Learners get tips from their own results only, computed when the page is built and not stored. There is no view for teachers.
* The quiz the answers come from is not suggested as practice; it can still appear as "try again".
* All quizzes, or all main scales, are read together. On Moodle 4.5 the quiz source needs 10 queries and the CATQuiz source 4, for 1, 10 or 30 of them (`test_queries_do_not_grow_with_the_quizzes`, `…_main_scales`). Closing times with overrides count as in `quiz_update_effective_access()`.
* The limits are decisions, not findings. They have not been validated with learners.
* **ALiSe** has no interface of its own. Its questions count when they are answered in a quiz of the same Moodle course and carry tags. Results that arrive from another Moodle through LTI are a single grade without topics and cannot be used.

Checked in December 2026 on Moodle 4.5 with the real plugins: `local_catquiz` 1.2.0 (commit 9e15399; it supports only Moodle 4.5) and `qtype_stack` (commit 0197b14) with Maxima. CATQuiz is not installed in the CI; the tests there check the rules and that a missing plugin changes nothing.

## Reminders

`reminders`, scheduled task `send_reminders` (every 10 minutes), message provider `deadline_reminder` (notification in Moodle on, email off by default; the learner changes that in Moodle).

* Only after the learner chose an activity and a lead time (setting, default 24 and 3 hours, or an own number of hours up to 14 days).
* Once per deadline. The state is stored before sending: after a crash a message is lost rather than sent twice. When Moodle does not take the message (for example, notifications of this kind are switched off for the site), it is tried three times; then the page says that it could not be sent, and Learn Tip offers the reminder again. A new date starts over. Calendar file and subscription do not depend on this.
* A moved deadline, an override or an extension moves the reminder, also when it was sent already. Changes are noticed through calendar events of the modules, at the latest after a day.
* Finished, hidden, deleted, unenrolled: no message.
* Quiet hours: shortly before they begin; if they have begun already, at their end; if the deadline comes first, at the wanted time.

## Calendar

`calendar_feed`: a file, or up to five subscriptions per learner.

* Content: name, course, time and place in the course. No grades, results, groups, descriptions or teachers.
* `UID` is the same in every file and feed of the learner. A new date raises `SEQUENCE` and `LAST-MODIFIED`. A dropped deadline becomes `STATUS:CANCELLED` without a name and stays for 30 days.
* Times are in UTC, so time zone and clock changes are clear. Deadlines do not repeat, so there is no `RRULE`. An entry with a reminder has a `VALARM`.
* Default for a subscription: only deadlines with a reminder.

| Threat | Handling |
|---|---|
| Address is passed on or stolen | 48 random characters, only a hash is stored; limited to one learner, scope and 180 days; revocable; shown once |
| Address in logs | calendar programs send it as part of the request, so it can be in the access log of the web server. It is in no Moodle log, page address or referrer (`Referrer-Policy: no-referrer`). Operators can leave out the query of `feed.php` in the access log |
| Guessing | 48 characters from 62; every wrong address gets the same answer (404) |
| Account closed, course left, permission withdrawn | checked with every request; rows are deleted on unenrolment and course deletion |
| Someone else revokes or reads feeds | every query is bound to the learner |
| Caches | `Cache-Control: private, no-store` |

Not included: a connection to the Google Calendar interface (free/busy, writing entries), dropped by decision of the owner on 30 December 2026 ([#60](https://github.com/ralferlebach/moodle-local_coursectrl/issues/60)), and reminders by external assistants. They need an external service, consent and a confirmed interface. The page says so and names the import or subscription as the way that works without them.

## Tests

`tests/local/learner/recommendation_test.php`, `tests/local/learner/knowledge_signals_test.php`, `tests/local/learner/learner_service_test.php`, `tests/local/calendar/institutional_calendar_test.php`, `tests/local/reminder/reminder_test.php`; in Learn Tip `tests/matrix_test.php` and the Playwright stories.
