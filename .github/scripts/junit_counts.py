#!/usr/bin/env python3
"""Read the JUnit report of one suite and append its counts to ci-logs/phpunit-suites.{tsv,md}.

Usage: junit_counts.py <component> <exit-status|missing> <junit.xml|none> <log-directory>

Exit 1 when the report is missing or empty, holds no test of the component or tests of another
component: then the suite did not run, whatever the exit status of PHPUnit says.
"""
import os
import re
import sys
import xml.etree.ElementTree as ET

component, status, report, logs = sys.argv[1:5]
tests = assertions = failures = errors = skipped = 0
foreign = set()
problem = ''
if status == 'missing':
    problem = 'no tests in the plugin'
elif not os.path.isfile(report):
    problem = 'no JUnit report'
else:
    for case in ET.parse(report).getroot().iter('testcase'):
        owner = (case.get('class') or '').lstrip('\\').split('\\')[0]
        if owner != component:
            foreign.add(owner or '?')
            continue
        tests += 1
        assertions += int(case.get('assertions') or 0)
        failures += case.find('failure') is not None
        errors += case.find('error') is not None
        skipped += case.find('skipped') is not None
    if foreign:
        problem = 'tests of another component: ' + ', '.join(sorted(foreign))
    elif tests == 0:
        problem = 'no test of this component ran'

log = os.path.join(logs, f'phpunit-{component}.log')
summary = ''
if os.path.isfile(log):
    text = re.sub(r'\x1b\[[0-9;]*m', '', open(log, encoding='utf-8', errors='replace').read())
    lines = re.findall(r'^(?:OK \(.*\)|OK, but.*|Tests: .*)$', text, re.M)
    summary = lines[-1] if lines else ''
notes = {k: int(v) for k, v in re.findall(r'(Warnings|Notices|Deprecations): (\d+)', summary)}
row = [component, status, str(tests), str(assertions), str(failures), str(errors), str(skipped),
       str(notes.get('Warnings', 0)), str(notes.get('Notices', 0) + notes.get('Deprecations', 0)), problem or 'ran']
head = ['suite', 'exit', 'tests', 'assertions', 'failures', 'errors', 'skipped', 'warnings', 'notices/deprecations', 'result']
for name, sep, rule in (('phpunit-suites.tsv', '\t', None), ('phpunit-suites.md', ' | ', '|' + '---|' * len(head))):
    path = os.path.join(logs, name)
    new = not os.path.exists(path)
    with open(path, 'a', encoding='utf-8') as fh:
        for cells in ([head] if new else []) + [row]:
            line = sep.join(cells)
            fh.write((f'| {line} |' if rule else line) + '\n')
            if rule and cells is head:
                fh.write(rule + '\n')
print(' '.join(f'{k}={v}' for k, v in zip(head, row)))
if problem:
    print(f'::error::{component}: {problem}')
    sys.exit(1)
