# Contributing

Ideas and defects: [issues](https://github.com/ralferlebach/moodle-local_coursectrl/issues). Security problems: [security policy](SECURITY.md).

## Pull requests

1. Work on a branch of `development` and open the pull request against `development`.
2. Follow the [Moodle coding style](https://moodledev.io/general/development/policies/codingstyle). Code,
   comments and commit messages are in English; user-visible texts are language strings in English and German.
3. New behaviour comes with an automated test, a corrected defect with a test that fails without the
   correction. Permissions, groups and hidden content also need the negative case.
4. After a change in `amd/src`, build `amd/build` with Moodle's Grunt and commit both.
5. A change of the database needs an upgrade step and a new `$plugin->version`; an addition to the
   [changelog](CHANGELOG.md) says what changes for users.
6. Contributions are licensed under the GNU GPL v3 or later.

## Checks

| Check | Command, in the Moodle directory |
|---|---|
| PHPUnit | `vendor/bin/phpunit --testsuite local_coursectrl_testsuite` |
| Behat | `vendor/bin/behat --config <behat_dataroot>/behatrun/behat/behat.yml --tags=@local_coursectrl` |
| Browser and accessibility | `npx playwright test` in `tests/playwright` of the plugin, after its `seed.php` |
| Style, documentation, templates | `moodle-plugin-ci codechecker`, `phpdoc`, `mustache`, `validate`, `savepoints`, `grunt` |

The same checks run on GitHub for every pull request; [docs/ci.md](docs/ci.md) describes them.
