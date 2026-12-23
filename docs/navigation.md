# Links to activities and ways through the plugin (Local #54, #64, Dates #7)

One rule for the whole family. Every link comes from `local\navigation\activity_links`; a PHPUnit test
fails when another file builds such an address, and the browser stories compare the pages.

| Element | Target | Missing when |
|---|---|---|
| Name | Place in the course as the course format defines it, with `#module-ID` (`data-link="position"`) | the viewer cannot reach the section, or the activity is gone: plain text |
| Magnifier | The activity itself (`data-link="view"`) | the viewer cannot open it, or it has no page of its own (text and media area) |
| Cog | Settings of the activity (`data-link="settings"`) | the viewer may not edit activities |

The template `activity_link` renders the three together. Pages of this plugin open them in a new tab
(`rel="noopener noreferrer"`), so that filters, scroll position and simulation assumptions stay. The two
blocks sit on the course page itself and open them in the same tab.

## Inventory

| Page | Name | Magnifier | Cog | Notes |
|---|---|---|---|---|
| Dashboard: problems, next dates, dates in texts, activity list | yes | yes | yes | Course and section hits lead to the course or section |
| Checks: findings, risks | yes | yes | yes | Lists inside a finding (related, affected, path steps) carry the name only: they explain the finding, the main row has the actions. Repair buttons are separate and named after what they do |
| Simulation | yes | yes | yes | Sections: position and settings |
| Timeline: dates, dates in texts | yes | yes | yes | Shift buttons are actions of their own |
| Graph, Gantt | yes | no | no | One link per node; the node is too small for three targets |
| History, effect of a change | yes | yes | yes | Deleted activities are named as deleted, without links |
| Manage | – | – | – | Selection list for bulk changes, no navigation |
| Dates block | yes | yes | yes | Deleted or unreachable: explained, link to the timeline named as such |
| Learn Tip block | yes | yes | – | Learners have no settings |

## Back and to the course

`navigation_builder::make()` gives every page **Back** (primary, to the dashboard; from the effect page to
the history) and **To the course** (secondary). The dashboard has only the way to the course; the result
page after a shift without JavaScript has the same choices in its footer.

## Dialogs

`amd/src/dialog.js` is the only code that opens and closes a dialog: name and `aria-modal`, focus on the
title, Tab and Shift+Tab stay inside, Escape closes, one backdrop, focus back to the button. When a step
replaces the button that has the focus, the focus moves to the title.

## Tests

`tests/local/navigation/activity_links_test.php` (course formats, subsections, roles, missing pages),
`tests/js/dialog.test.js`, `tests/playwright/navigation.spec.js` (all pages, German and English, two roles,
every target opened), `tests/playwright/presentation.spec.js` (320, 360, 768 and 1280 px, 200 % zoom, Boost
and (up to Moodle 5.2) Classic, dark, forced colours, axe, dialogs, existence of every style class).
