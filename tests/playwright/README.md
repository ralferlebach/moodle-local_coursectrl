# local_coursectrl — Playwright user stories

End-to-end user stories against a **live Moodle site** (they cannot run in the static
moodle-plugin-ci pipeline). GitHub runs them on demand and on pushes to `main` and
`development` (`.github/workflows/ci.yml`, job "Playwright") — never on a schedule.

| Spec | User story |
|---|---|
| `simulation.spec.js` | A teacher selects/clears "passed" and sees every follow-up change; a run is stored as a token and survives reload, back and forward; 0 stays apart from empty; quick-edit controls change the same scenario; two windows keep their own scenario; values survive a change of the list; keyboard-only use; 360 px and axe |
| `deep_analysis.spec.js` | The deep analysis shows status, cause, five questions and actions; JSON export without probabilities; the witness scenario opens in the simulation; 360 px and axe |
| `dashboard_resilience.spec.js` | An HTTP 500 of the background text scan keeps the dashboard root and its four tiles, without page errors or retry loop; an empty course is scanned once, not on every visit |
| `shift_mode.spec.js` | Calendar days keep 09:00 across the clock change, elapsed time moves to 10:00, in the timeline and on the activity page (Local #44); the manage page previews the chosen mode and executes once after reopening (Local #42) |
| `workflow.spec.js` | Preview, execute and undo bring a date back; a failed preview request is shown and nothing is executed; a student cannot open the timeline or post a shift (Local #55, #50) |
| `navigation.spec.js` | On the timeline and in the consistency check, the name of an activity leads to its place in the course (visible there), the magnifier to the activity, the cog to its settings; with the keyboard (Local #64) |
| `i18n.spec.js` | Dashboard, timeline, manage, checks, history, simulation and the shift dialog show the plugin texts only in the chosen language, English and German (Local #39) |

## Run locally

```bash
make playwright                        # from the plugin root; installs Playwright on first run
# or manually, from tests/playwright:
npm ci && npx playwright install chromium
eval "$(php seed.php)"                 # creates a course and users, exports COURSECTRL_*
npm test
```

`seed.php` creates a new course with a unique name on every run (disposable test sites only).
`COURSECTRL_BASE_URL` comes from the site's `$CFG->wwwroot`.
