#!/usr/bin/env python3
"""Plan one CI run of a CourseCtrl plugin from the versioned files in .github/.

Reads .github/ci-matrix.json (compatibility matrix and profiles) and
.github/coursectrl-family.json (sibling repositories and branches), picks the profile for
the triggering event and writes the job plan as GitHub step outputs (or prints it locally).

Usage: ci_plan.py <repo-dir> <event> <ref> <base-ref> [<requested-profile>]
  event:  push | pull_request | workflow_dispatch | local
  ref:    refs/heads/<branch> | refs/tags/<tag> | refs/pull/<n>/merge
  base:   target branch of a pull request, otherwise empty
  requested-profile: auto | dev | full (workflow_dispatch input)

CourseCtrl siblings come from the newest commit of development (main only when development
does not exist); third-party test modules from exact, checked commits (full 40-character SHA,
null where the module has no release for that Moodle version). Whether a sibling satisfies the
plugin is checked by Moodle itself ($plugin->dependencies) at install.
"""
import json
import re
import os
import sys

# Without cells, in every profile; they report the names the rule for main asks for.
ALWAYS = ('workflow-lint', 'npm-audit')
JOBS = ('phplint', 'static', 'phpstan', 'phpunit', 'behat', 'playwright', 'release')


def fail(msg):
    print(f'::error::{msg}' if os.environ.get('GITHUB_ACTIONS') else f'ERROR: {msg}', file=sys.stderr)
    sys.exit(1)


def profile_for(event, ref, base, requested):
    if requested in ('dev', 'full'):
        return requested
    if ref.startswith('refs/tags/') or ref == 'refs/heads/main':
        return 'full'
    if event == 'pull_request' and base == 'main':
        return 'full'
    return 'dev'


def main():
    repo, event, ref, base = sys.argv[1:5]
    requested = sys.argv[5] if len(sys.argv) > 5 else 'auto'
    matrix = json.load(open(os.path.join(repo, '.github', 'ci-matrix.json'), encoding='utf-8'))
    family = json.load(open(os.path.join(repo, '.github', 'coursectrl-family.json'), encoding='utf-8'))
    profile = profile_for(event, ref, base, requested)
    plan = matrix['profiles'][profile]

    # Validate the compatibility matrix: every cell must be a declared Moodle/PHP/DB combination.
    versions = matrix['moodle']
    for kind in ('phpunit', 'behat', 'static'):
        for cell in plan.get(kind, []):
            spec = versions.get(cell['moodle'])
            if spec is None:
                fail(f'{kind}: unknown Moodle branch {cell["moodle"]}')
            if cell['php'] not in spec['php']:
                fail(f'{kind}: PHP {cell["php"]} is not valid for {cell["moodle"]} ({spec["php"]})')
            if 'database' in cell and cell['database'] not in spec['databases']:
                fail(f'{kind}: {cell["database"]} is not valid for {cell["moodle"]}')
    for php in plan.get('phplint', []):
        if tuple(int(x) for x in php.split('.')) < (8, 2):
            fail(f'phplint: PHP {php} is below 8.2')
    coverage = [c for c in plan.get('phpunit', []) if c.get('coverage')]
    if len(coverage) > 1:
        fail('more than one PHPUnit cell collects coverage')

    # Siblings name a repository and the branches to try; third-party modules an exact commit per
    # Moodle release (null: the module has no release for that Moodle version).
    component = family['component']
    siblings = family['siblings']
    for name, spec in siblings.items():
        if not spec.get('repository') or not spec.get('branches'):
            fail(f'{name}: sibling needs "repository" and "branches"')
    for name, spec in matrix.get('thirdparty', {}).items():
        unknown = set(spec['sha']) - set(versions)
        if unknown:
            fail(f'{name}: commit map names unknown Moodle releases {sorted(unknown)}')
        for branch, sha in spec['sha'].items():
            if sha is not None and not re.fullmatch(r'[0-9a-f]{40}', sha):
                fail(f'{name} on {branch}: "{sha}" is not a 40-character commit SHA')

    # A test kind without a cell would drop out of the aggregate check unnoticed.
    empty = [job for job in JOBS if job != 'release' and not plan.get(job)]
    if empty:
        fail(f'profile {profile} has no cell for: {", ".join(empty)}')
    if next(iter(matrix.get('suites', {})), None) != family['component']:
        fail('"suites" must start with the plugin itself')
    expected = list(ALWAYS) + [job for job in JOBS if plan.get(job)]
    if profile == 'full':
        expected.append('release')
    outputs = {
        'profile': profile,
        'component': component,
        'expected': json.dumps(sorted(set(expected))),
        'phplint': json.dumps(plan.get('phplint', [])),
        'static': json.dumps({'include': plan.get('static', [])}),
        'phpstan': json.dumps({'include': plan.get('phpstan', [])}),
        'phpunit': json.dumps({'include': plan.get('phpunit', [])}),
        'behat': json.dumps({'include': plan.get('behat', [])}),
        'playwright': json.dumps(plan.get('playwright', [])),
    }
    target = os.environ.get('GITHUB_OUTPUT')
    if target:
        with open(target, 'a', encoding='utf-8') as fh:
            for key, value in outputs.items():
                fh.write(f'{key}={value}\n')
    summary = [f'Profile: {profile} (event {event}, ref {ref}, base {base or "-"})',
               f'Expected jobs: {", ".join(sorted(set(expected)))}']
    for name, pin in siblings.items():
        summary.append(f'Sibling {name}: newest commit of {" or ".join(pin["branches"])}')
    for kind in ('phpunit', 'behat'):
        for cell in plan.get(kind, []):
            extra = ' [coverage]' if cell.get('coverage') else ''
            summary.append(f'{kind}: {cell["moodle"]} / PHP {cell["php"]} / {cell["database"]}{extra}')
    print('\n'.join(summary))
    if not target:
        print(json.dumps(outputs, indent=2))


if __name__ == '__main__':
    main()
