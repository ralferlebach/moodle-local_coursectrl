# Screen reader stories

What a person with a screen reader hears in Course Control Hub, the dates block and Learn Tip. The stories use a real screen reader and a real browser; keys go to the operating system. `tests/playwright` checks the markup, the order of the focus and axe; it cannot tell what is spoken.

## Orca (Linux)

```bash
apt-get install orca at-spi2-core xvfb openbox xdotool dbus-x11 speech-dispatcher
(cd ../playwright && npm ci && npx playwright install chromium)
eval "$(php <moodle>/blocks/coursectrllearntip/tests/playwright/seed.php)"
export LEARNTIP_STUDENT=$COURSECTRL_STUDENT LEARNTIP_PASSWORD=$COURSECTRL_PASSWORD
eval "$(php <moodle>/blocks/coursectrldates/tests/playwright/seed.php)"
export DATES_TEACHER=$COURSECTRL_TEACHER DATES_PASSWORD=$COURSECTRL_PASSWORD
eval "$(php <moodle>/local/coursectrl/tests/playwright/seed.php)"
bash run.sh report.md
```

The report holds every step with the words Orca spoke. A step counts when one try says everything that is expected. Orca driven by a program sometimes misses an event while it is still speaking, so a step is tried up to five times; the report tells how often. That is why this is not a job of the regular CI: a red result there would mostly be about timing.

## NVDA (Windows)

`.github/workflows/screenreader.yml` runs the same stories with NVDA through [Guidepup](https://www.guidepup.dev/) on a Windows runner. It starts only by hand and is not part of "CI complete". Until its first run on GitHub it is untested: no Windows computer was available when it was written.
