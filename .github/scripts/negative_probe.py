#!/usr/bin/env python3
"""Prove that a defect turns a suite red: break one line of the installed copy, run the suite, restore.

Usage: negative_probe.py <repo-dir> <moodle-dir> <log-directory>

The probes stand in .github/ci-matrix.json ("probes"): file (below the Moodle web root), the text
to replace (must occur exactly once), the suite and an optional test filter. A probe passes only
when PHPUnit ends with an error status and the JUnit report names failed tests of that suite; a
crash without a report is no proof. The result goes to <log-directory>/negative-probe.md.
"""
import json
import os
import subprocess
import sys
import xml.etree.ElementTree as ET

repo, moodle, logs = (os.path.abspath(p) for p in sys.argv[1:4])
matrix = json.load(open(os.path.join(repo, '.github', 'ci-matrix.json'), encoding='utf-8'))
webroot = os.path.join(moodle, 'public') if os.path.isdir(os.path.join(moodle, 'public')) else moodle
os.makedirs(logs, exist_ok=True)
rows = []
bad = 0
for probe in matrix['probes']:
    path = os.path.join(webroot, probe['file'])
    with open(path, encoding='utf-8') as fh:
        original = fh.read()
    if original.count(probe['search']) != 1:
        rows.append((probe['name'], '-', '-', f'not run: text found {original.count(probe["search"])} times'))
        bad += 1
        continue
    if os.path.exists('junit.xml'):
        os.remove('junit.xml')
    directory = matrix['suites'][probe['suite']]
    config = 'phpunit.xml' if directory == '.' else directory + '/phpunit.xml'
    command = ['moodle-plugin-ci', 'phpunit', '--log-junit', '--configuration', config]
    if probe.get('filter'):
        command += ['--filter', probe['filter']]
    try:
        with open(path, 'w', encoding='utf-8') as fh:
            fh.write(original.replace(probe['search'], probe['replace']))
        run = subprocess.run(command, capture_output=True, text=True)
    finally:
        with open(path, 'w', encoding='utf-8') as fh:
            fh.write(original)
    red = []
    if os.path.exists('junit.xml'):
        for case in ET.parse('junit.xml').getroot().iter('testcase'):
            if case.find('failure') is not None or case.find('error') is not None:
                if (case.get('class') or '').lstrip('\\').split('\\')[0] == probe['suite']:
                    red.append(case.get('name'))
        os.remove('junit.xml')
    proven = run.returncode != 0 and bool(red)
    bad += not proven
    result = 'red as expected: ' + ', '.join(sorted(set(red))[:5]) if proven else 'NOT detected'
    rows.append((probe['name'], str(run.returncode), str(len(red)), result))
    if not proven:
        print(run.stdout[-3000:], run.stderr[-1000:])
with open(os.path.join(logs, 'negative-probe.md'), 'w', encoding='utf-8') as fh:
    fh.write('| defect | PHPUnit exit | failed tests | result |\n|---|---|---|---|\n')
    for row in rows:
        fh.write('| ' + ' | '.join(row) + ' |\n')
        print(' | '.join(row))
if bad:
    print('::error::a deliberate defect did not turn its suite red')
sys.exit(1 if bad else 0)
