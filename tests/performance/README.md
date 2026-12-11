# local_coursectrl — k6 baseline (Local #52)

Load and latency baseline for the plugin's reads, the preview and isolated writes, against a
**disposable** Moodle site. Not part of any mandatory pipeline.

## What is measured

| Phase | Requests | Data |
|---|---|---|
| `reads` (cold, then warm) | dashboard, timeline, checks with a fresh deep analysis (`run=1`), web services `get_inventory` and `preview_bulk_action`, for each course size | p50/p95/p99/max per request name and size (`http_req_duration{name,size}`), error rate (`coursectrl_failed`), DB reads/writes and peak RAM per page from Moodle's performance footer (`coursectrl_db_reads`, `coursectrl_db_writes`, `coursectrl_ram_peak_mb`) |
| `writes` | shift by one day and its undo on the disposable course, one user | as above for `shift` and `rollback` |
| `contention` | several users shift the disposable course at the same time | `coursectrl_lock_refusals` (course lock answers "another change is running"), errors |

Fixtures are deterministic (`seed.php`): courses with 20, 100 and 300 activities built by one
rule (page/assignment/quiz in turn, a date per day, every fifth activity restricted to the
previous one), a teacher and a student, and a 20-activity course used for writes only. Cold cache
means all caches purged before the first read run; the second read run is warm. Users and
parallelism: `COURSECTRL_PERF_VUS` (default 4), iterations `COURSECTRL_PERF_ITERATIONS` (default 3).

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

## Reference measurement (session 026)

Moodle 4.5.17, PHP 8.3.6, PostgreSQL 16, PHP built-in server with 8 workers on a 2-core
container, k6 v1.3.0, 4 users × 3 iterations, no errors in any phase. Milliseconds (p50 / p95)
and DB reads per request (p50); warm = second run after the cache purge.

| Request | 20 activities | 100 activities | 300 activities | DB reads 20 / 100 / 300 |
|---|---|---|---|---|
| dashboard cold | 608 / 742 | 683 / 817 | 974 / 1212 | 81 / 189 / 453 |
| dashboard warm | 510 / 616 | 618 / 727 | 1027 / 1345 | 81 / 189 / 453 |
| timeline cold | 591 / 778 | 758 / 924 | 1168 / 1507 | 80 / 188 / 452 |
| timeline warm | 470 / 640 | 608 / 798 | 1278 / 1615 | 80 / 188 / 452 |
| checks + deep analysis cold | 575 / 687 | 610 / 931 | 1585 / 1727 | 133 / 399 / 1067 |
| checks + deep analysis warm | 511 / 613 | 757 / 967 | 1181 / 1646 | 133 / 399 / 1067 |
| web service inventory warm | 279 / 322 | 310 / 358 | 364 / 553 | – |
| web service preview warm | 326 / 433 | 467 / 783 | 977 / 1276 | – |

Writes on the disposable course (20 activities): shift 189 / 215, undo 209 / 234 (60 DB reads,
8 MB peak RAM). Peak RAM of all pages 8–13 MB. Contention: of 4 simultaneous shifts one ran and
three were refused by the course lock; the reset left no differing date.

Observation for later work: DB reads grow linearly with the activity count (about 1.5 per
activity on dashboard and timeline, 3.5 with the deep analysis); no limit is derived from it.
