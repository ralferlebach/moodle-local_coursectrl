#!/usr/bin/env python3
"""Every check the rule for main asks for must exist, and none may pass without having tested.

Usage: required_checks.py <repo-dir>

GitHub compares the names exactly: a rule that asks for a name no job reports blocks every merge.
And it counts a skipped job as passed, so a required job must run always and decide itself, or must
not depend on another job. The rule is .github/ruleset-main.json; the copy that is active on GitHub
can only be read there.
"""
import json
import os
import re
import sys

# Reported by GitHub code scanning itself as soon as the results of codeql.yml arrive.
CODE_SCANNING = {'CodeQL'}


def jobs(path):
    """Name, needs and condition of every job of a workflow."""
    text = open(path, encoding='utf-8').read().split('\njobs:\n', 1)[1]
    result = []
    for block in re.split(r'\n(?=  [a-z][a-z0-9-]*:\n)', '\n' + text):
        name = re.search(r'^    name: (.+)$', block, re.M)
        if name:
            result.append({
                'name': name[1].strip(),
                'needs': bool(re.search(r'^    needs:', block, re.M)),
                'always': bool(re.search(r'^    if: (\$\{\{ )?always\(\)( \}\})?$', block, re.M)),
                'if': bool(re.search(r'^    if:', block, re.M)),
            })
    return result


def main():
    repo = os.path.join(sys.argv[1], '.github')
    rules = json.load(open(os.path.join(repo, 'ruleset-main.json'), encoding='utf-8'))['rules']
    status = next(rule['parameters'] for rule in rules if rule['type'] == 'required_status_checks')
    required = [check['context'] for check in status['required_status_checks']]
    reported = jobs(os.path.join(repo, 'workflows', 'ci.yml'))
    problems = [] if required else ['the rule asks for no check']
    if not status['strict_required_status_checks_policy']:
        problems.append('the rule does not ask for a branch that contains main')
    for name in required:
        if name in CODE_SCANNING:
            print(f'{name}: reported by code scanning')
            continue
        # A name that depends on the profile is written as an expression with the names in quotes.
        found = [job for job in reported if job['name'] == name or f"'{name}'" in job['name']]
        if len(found) != 1:
            problems.append(f'"{name}" is the name of {len(found)} jobs, expected one')
        elif (found[0]['needs'] or found[0]['if']) and not found[0]['always']:
            problems.append(f'"{name}" can be skipped, and a skipped check counts as passed')
        else:
            print(f'{name}: reported by every run')
    # Both profiles may report "Static rules" for the same commit, so both must check the same.
    profiles = json.load(open(os.path.join(repo, 'ci-matrix.json'), encoding='utf-8'))['profiles']
    for kind in ('static', 'phpstan'):
        if profiles['dev'][kind] != profiles['full'][kind]:
            problems.append(f'"{kind}" differs between the profiles')
    for problem in problems:
        print(f'::error::{problem}')
    sys.exit(bool(problems))


if __name__ == '__main__':
    main()
