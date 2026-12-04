#!/usr/bin/env python3
"""Promote small, prepared fast-forward releases, waiting for the actual deployment job."""
import argparse
import json
import os
import re
import runpy
import shutil
import subprocess
import time
import urllib.request
from pathlib import Path
from uuid import uuid4

timing = runpy.run_path(str(Path(__file__).with_name('release-timing.py')))
REPOS = {'backend': 'ablaki', 'frontend': 'ablaki-front'}


def git(repo, *args):
    return subprocess.check_output(['git', '-C', str(repo), *args], text=True).strip()


def gh(path):
    if not os.getenv('GH_TOKEN') and shutil.which('gh'):
        return json.loads(subprocess.check_output(['gh', 'api', path], text=True))
    headers = {'Accept':'application/vnd.github+json','User-Agent':'ablakin-promote'}
    if token := os.getenv('GH_TOKEN'):
        headers['Authorization'] = 'Bearer ' + token
    with urllib.request.urlopen(urllib.request.Request('https://api.github.com/'+path, headers=headers), timeout=10) as response:
        return json.load(response)


def changed_blobs(repo, base, head):
    paths = git(repo, 'diff', '--no-renames', '--name-only', base, head).splitlines()
    return {path: git(repo, 'ls-tree', head, '--', path) for path in paths}


def paired(release, target):
    if set(release) != {'backend','frontend'}:
        return False
    front = release['frontend']
    trailer = git(front['directory'], 'show','-s',f'--format=%(trailers:key=Ablakin-Backend-{target},valueonly)',
                  front[target]['sha'])
    if trailer and trailer != release['backend'][target]['sha']:
        raise ValueError(f'Frontend expects a different {target} backend')
    return bool(trailer)


def validate(release, production):
    if not release or not set(release) <= REPOS.keys():
        raise ValueError('Specify backend and/or frontend')
    for component, spec in release.items():
        repo = spec['directory']
        remote = git(repo, 'remote', 'get-url', '--push', 'origin')
        if remote.removesuffix('.git') not in ('git@github.com:fedornabilkin/'+REPOS[component],
                                              'https://github.com/fedornabilkin/'+REPOS[component]):
            raise ValueError(f'Unexpected origin for {component}')
        for target in (['test','production'] if production else ['test']):
            if not all(re.fullmatch('[a-f0-9]{40}', spec[target][key]) for key in ('base','sha')):
                raise ValueError('A full, immutable SHA is required for every ref')
            git(repo, 'merge-base', '--is-ancestor', spec[target]['base'], spec[target]['sha'])
        if production:
            test = changed_blobs(repo, spec['test']['base'], spec['test']['sha'])
            prod = changed_blobs(repo, spec['production']['base'], spec['production']['sha'])
            if test != prod:
                raise ValueError(f'Test and production have different changed files or resulting blobs for {component}')


def publish_ref(repo, url, branch, candidate):
    current = gh(f'{url}/git/ref/heads/{branch}')['object']['sha']
    if current == candidate['sha']:
        return
    if current != candidate['base']:
        raise RuntimeError(f'{branch} moved since preparation. Recompute the delta and checks.')
    git(repo, 'push', 'origin', candidate['sha']+':refs/heads/'+branch)


def background_gate(url, component, candidate, fix_run):
    """A red background suite is cleared by a checked repair of this exact source."""
    file = 'backend.yml' if component == 'backend' else 'node.js.yml'
    remote = REPOS[component]
    actual_job = 'Deploy backend to test' if component == 'backend' else 'Deploy frontend (test)'
    endpoint = f'{url}/actions/workflows/{file}/runs?branch=test&per_page=20'
    for run in gh(endpoint)['workflow_runs']:
        jobs = gh(f"{url}/actions/runs/{run['id']}/jobs?per_page=100")['jobs']
        if not any(j['name'] == actual_job and j['conclusion'] == 'success' for j in jobs):
            continue
        red = [j for j in jobs if j['name'].startswith('Extended') and j['conclusion'] in ('failure','timed_out')]
        if red:
            if not fix_run:
                raise RuntimeError(f"Background regression in {run['html_url']}. Prepare and check the correction.")
            repair = gh(f'{url}/actions/runs/{fix_run}')
            required_workflow = 'backend.yml' if component == 'backend' else 'frontend-candidate.yml'
            if not (repair['head_sha'] == candidate and repair['conclusion'] == 'success' and repair['event'] == 'push'
                    and repair['head_branch'].startswith('feature/') and repair['head_repository']['full_name'] == 'fedornabilkin/'+remote
                    and repair['path'] == '.github/workflows/'+required_workflow):
                raise RuntimeError('Repair checks do not match the candidate')
            checks = gh(f'{url}/actions/runs/{fix_run}/jobs?per_page=100')['jobs']
            required = [j['name'].split(' / ')[-1] for j in red] if component == 'backend' else ['prepare (test)']
            if not all(any(j['name'].split(' / ')[-1] == name and j['conclusion'] == 'success' for j in checks) for name in required):
                raise RuntimeError('The repaired candidate has not passed the failed suite')
        return
    raise RuntimeError('Cannot identify the last test deployment; inspect run history')


def await_publication(url, component, target, sha, receipt, journal):
    branch = 'test' if target == 'test' else 'master'
    file = 'backend.yml' if component == 'backend' else 'node.js.yml'
    endpoint = f'{url}/actions/workflows/{file}/runs?event=push&branch={branch}&head_sha={sha}&per_page=5'
    deploy = f'Deploy backend to {target}' if component == 'backend' else f'Deploy frontend ({target})'
    deadline = time.monotonic() + 1800
    run = None
    while time.monotonic() < deadline:
        if not run:
            runs = gh(endpoint)['workflow_runs']
            run = next((r for r in runs if r['head_sha'] == sha and r['head_branch'] == branch), None)
        if run:
            result = gh(f"{url}/actions/runs/{run['id']}/attempts/{run['run_attempt']}/jobs?per_page=100")
            jobs = result['jobs']
            publication = next((job for job in jobs if job['name'] == deploy), {})
            if publication.get('conclusion') == 'success':
                if gh(f'{url}/git/ref/heads/{branch}')['object']['sha'] != sha:
                    raise RuntimeError(f'{branch} advanced during publication. Inspect the active version.')
                # A previously deployed SHA can precede this retry's command timestamp.
                prior = timing['seconds'](receipt['requested_at'], publication['completed_at']) < 0
                measured = receipt if not prior else {**receipt, 'requested_at': None}
                row = timing['summarize'](measured, component, target, run, jobs)
                row.update(source_sha=sha, already_published=prior, observed_at=timing['now']())
                with journal.open('a', encoding='utf-8') as stream:
                    stream.write(json.dumps(row)+'\n')
                print(f"{component} {target} ready {sha} {run['html_url']}", flush=True)
                if any(j['conclusion'] == 'failure' for j in jobs):
                    raise RuntimeError('A release check failed. Review the run before promoting.')
                return
            if jobs and all(job['status'] == 'completed' for job in jobs):
                run = gh(f"{url}/actions/runs/{run['id']}")
            if run['status'] == 'completed' or publication.get('conclusion') in ('failure','cancelled'):
                raise RuntimeError(f"Deployment did not succeed: {run['html_url']}")
        time.sleep(4)
    raise TimeoutError(f'No confirmed publication for {component} {target} {sha}')


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('manifest', type=Path)
    parser.add_argument('--production', action='store_true', help='Promote to master after all test deployments')
    parser.add_argument('--apply', action='store_true', help='Push exact refs; default only validates the release')
    parser.add_argument('--journal', type=Path, default=Path('release-timing.jsonl'))
    clock = parser.add_mutually_exclusive_group()
    clock.add_argument('--requested-at', help='Actual command time, with timezone')
    clock.add_argument('--receipt', type=Path, help='Use the receipt already created for this user command')
    args = parser.parse_args()
    if args.receipt:
        receipt = json.loads(args.receipt.read_text(encoding='utf-8-sig'))
    else:
        receipt = {'requested_at': args.requested_at or timing['now'](), 'release_id': str(uuid4())}
    if not receipt['release_id'] or not timing['instant'](receipt['requested_at']):
        raise ValueError('Missing release id or command timestamp')
    release = json.loads(args.manifest.read_text(encoding='utf-8-sig'))
    validate(release, args.production)
    environments = ['test','production'] if args.production else ['test']
    parallel = {target: paired(release,target) for target in environments}
    if not args.apply:
        print('Validated release plan. No refs updated.')
        return
    os.environ.setdefault('GIT_TERMINAL_PROMPT','0')
    for target in environments:
        pending = []
        for component in REPOS:
            if component not in release:
                continue
            spec = release[component]
            url = 'repos/fedornabilkin/'+REPOS[component]
            background_gate(url, component, spec[target]['sha'], spec[target].get('fix_run'))
            publish_ref(spec['directory'], url, 'test' if target == 'test' else 'master', spec[target])
            parameters = (url, component, target, spec[target]['sha'], receipt, args.journal)
            if parallel[target]:
                pending.append(parameters)
            else:
                await_publication(*parameters)
        for parameters in pending:
            await_publication(*parameters)


if __name__ == '__main__':
    main()
