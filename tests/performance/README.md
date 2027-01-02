# local_coursectrl — k6 baseline (Local #52)

Load and latency baseline for the plugin's reads, the preview and isolated writes, against a
**disposable** Moodle site. Not part of any mandatory pipeline.

## What is measured

| Phase | Requests | Data |
|---|---|---|
| `reads` (cold, then warm) | teacher: dashboard, timeline, checks with a fresh deep analysis (`tab=risks&run=1` with the session key), web services `get_inventory` and `preview_bulk_action`; student: `get_my_recommendations` and a refused `get_inventory` (`denied`); for each course size | p50/p95/p99/max per request name and size (`http_req_duration{name,size}`), error rate (`coursectrl_failed`), DB reads/writes and peak RAM per page from Moodle's performance footer (`coursectrl_db_reads`, `coursectrl_db_writes`, `coursectrl_ram_peak_mb`) |
| `probe.csv` | the three web services per role and size, in one PHP process | DB reads/writes, time and peak RAM, cold and warm (AJAX answers have no performance footer) |
| `writes` | shift by one day and its undo on the disposable course, one user | as above for `shift` and `rollback` |
| `contention` | several users shift the disposable course at the same time | `coursectrl_lock_refusals` (course lock answers "another change is running"), errors |

Fixtures are deterministic (`seed.php`): courses with 20, 100 and 500 activities built by one
rule (page/assignment/quiz in turn, a date per day, every fifth activity restricted to the
previous one), a teacher and a student, and a 20-activity course used for writes only. Cold cache
means all caches purged before the first read run; the second read run is warm. Users and
parallelism: `COURSECTRL_PERF_VUS` (default 4), iterations `COURSECTRL_PERF_ITERATIONS` (default 3).

A request counts as an error unless its content is right: pages need the region of the plugin page,
web services the number of activities of the course, `denied` the refusal. Status 200 alone is no
success.

Writes and undos touch the disposable course only. `reset.php` undoes every remaining batch
(newest first) and compares each date with the seed rule; the run reports `differing_dates=0`
when the reset is complete.

## Run

```bash
MOODLE_ROOT=/path/to/moodle/public K6=/path/to/k6 bash tests/performance/run.sh
```

`run.sh` seeds, sets `$CFG->perfdebug = 15` for the duration of the run (restored afterwards),
records PHP, k6 and Moodle versions in `environment.txt`, runs the four phases and keeps each k6
summary (`*.json`) and log in `tests/performance/results/<UTC time>/` (or `OUT`). Keep that
directory with the release evidence; aggregated numbers are compared by request name and size.

## Limits

There are no thresholds yet. A limit is set only after a documented reference measurement on the
target infrastructure; the numbers of a developer container are a reference, not an SLA.

## JMeter

Not used. k6 already covers HTTP load, latency percentiles, error rates and scripted sessions,
runs from one binary in CI or on a workstation and keeps the scripts in JavaScript next to the
Playwright stories. JMeter would add a second load-test stack (JVM, XML test plans, separate
reporting) without measuring anything k6 cannot; it is worth evaluating again only if the
institution's load-test infrastructure is JMeter-based and should run these scenarios itself.

## Reference measurement (session 028)

Moodle 4.5.17, PHP 8.3.6, PostgreSQL 16, PHP built-in server with 8 workers on a 2-core container,
k6 v1.3.0, 4 users × 3 iterations. 504 read requests, no error. Milliseconds are p50 / p95, DB reads
and RAM p50; warm = second run after the cache purge.

| Request | 20 activities | 100 activities | 500 activities | DB reads 20 / 100 / 500 | Peak RAM (MB) 20 / 100 / 500 |
|---|---|---|---|---|---|
| dashboard cold | 635 / 775 | 782 / 1039 | 1381 / 1559 | 81 / 189 / 721 | 11.1 / 11.5 / 13.7 |
| dashboard warm | 692 / 765 | 680 / 857 | 1140 / 1413 | 81 / 189 / 721 | 11.1 / 11.5 / 13.7 |
| timeline cold | 731 / 855 | 924 / 1026 | 1893 / 2245 | 80 / 188 / 720 | 11.6 / 12.5 / 17.2 |
| timeline warm | 615 / 799 | 882 / 990 | 1906 / 2085 | 80 / 188 / 720 | 11.6 / 12.5 / 17.2 |
| checks cold | 690 / 891 | 834 / 925 | 1987 / 2609 | 111 / 271 / 1071 | 11.3 / 12.2 / 19.9 |
| checks warm | 646 / 716 | 738 / 1004 | 1795 / 2036 | 111 / 271 / 1071 | 11.3 / 12.2 / 19.9 |
| inventory cold | 362 / 413 | 384 / 496 | 675 / 1140 | see below | see below |
| inventory warm | 384 / 409 | 394 / 438 | 665 / 844 | see below | see below |
| preview cold | 451 / 551 | 647 / 749 | 2019 / 2770 | see below | see below |
| preview warm | 415 / 475 | 618 / 729 | 1586 / 1876 | see below | see below |
| recommendations cold | 413 / 499 | 571 / 668 | 1335 / 2669 | see below | see below |
| recommendations warm | 403 / 452 | 594 / 654 | 1166 / 1344 | see below | see below |
| denied cold | 354 / 376 | 350 / 418 | 344 / 514 | see below | see below |
| denied warm | 314 / 413 | 350 / 444 | 322 / 459 | see below | see below |

| Web service (probe) | DB reads 20 / 100 / 500 | Peak RAM (MB) 20 / 100 / 500 |
|---|---|---|
| inventory cold | 154 / 217 / 884 | 42.8 / 47.7 / 51.6 |
| inventory warm | 12 / 12 / 12 | 44 / 49 / 53 |
| preview cold | 99 / 365 / 1699 | 45.6 / 49.4 / 51.6 |
| preview warm | 93 / 359 / 1693 | 44.7 / 48.3 / 50.7 |
| recommendations cold | 149 / 324 / 1257 | 47.4 / 50.1 / 55.5 |
| recommendations warm | 57 / 111 / 377 | 48.4 / 50.7 / 56.1 |

The probe's RAM includes the command-line process itself (about 40 MB). Writes on the disposable
course (20 activities): shift 436 ms, undo 341 ms (p50). Contention: of 4 simultaneous shifts one ran
and three were refused by the course lock; the reset left no differing date.

Milliseconds only compare within one run. An earlier run of the same session was faster throughout, including
`denied` (180 instead of 350 ms), which does no work of the plugin: the machine differed. DB reads do compare: they fell
for the checks page (500 activities: 1735 to 1071) and for recommendations (cold 1579 to 1257, warm 702 to 377).

The earlier measurement (session 026, up to 300 activities) requested the checks page without
`tab=risks`: the analysis ran, but the page showed the other tab.

Observation for later work: DB reads grow linearly with the activity count (dashboard and timeline
about 1.3, deep analysis about 2, preview about 3.4 per activity); no limit is derived from it.
