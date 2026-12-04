#!/usr/bin/env python3
"""Measure a release command and its GitHub jobs; keep unavailable observations null."""
import argparse
from collections import defaultdict
import json
import os
import re
import sys
import urllib.request
from datetime import datetime, timezone
from pathlib import Path
from uuid import uuid4

REPOSITORIES = {'backend': 'ablaki', 'frontend': 'ablaki-front', 'bot': 'ablaki-tg-bot'}


def instant(value):
    if not value:
        return None
    date = datetime.fromisoformat(value.replace('Z', '+00:00'))
    if date.tzinfo is None:
        raise ValueError('Timestamps must include a timezone')
    return date


def now():
    return datetime.now(timezone.utc).isoformat(timespec='milliseconds')


def seconds(start, end):
    return round((instant(end) - instant(start)).total_seconds(), 3) if start and end else None


def read_run(repo, run_id):
    headers = {'Accept': 'application/vnd.github+json', 'User-Agent': 'ablakin-release-timing'}
    if token := os.getenv('GH_TOKEN'):
        headers['Authorization'] = 'Bearer ' + token
    url = f'https://api.github.com/repos/fedornabilkin/{repo}/actions/runs/{run_id}'

    def fetch(suffix):
        with urllib.request.urlopen(urllib.request.Request(url + suffix, headers=headers), timeout=10) as response:
            return json.load(response)
    run = fetch('')
    jobs = fetch(f"/attempts/{run['run_attempt']}/jobs?per_page=100")
    if jobs['total_count'] > len(jobs['jobs']):
        raise ValueError('Incomplete job list')
    return run, jobs['jobs']


def summarize(receipt, component, target, run, jobs, reported=None):
    deploy_name = {'backend': f'Deploy backend to {target}', 'frontend': f'Deploy frontend ({target})',
                   'bot': 'Server deploy'}[component]
    active = [j for j in jobs if j['conclusion'] != 'skipped']
    deploy = next((j for j in active if j['name'] == deploy_name), {})
    ready = deploy.get('completed_at') if deploy.get('conclusion') == 'success' else None
    first = min((j['started_at'] for j in active if j.get('started_at')), default=None)
    background = [j for j in active if j['name'].startswith('Extended') and 'after test deployment' in j['name']]
    checks = [j for j in active if j != deploy and j not in background]
    steps = {s['name']: s for s in deploy.get('steps', []) if s.get('conclusion') == 'success'}
    activation = steps.get('Deploy the checked release') or steps.get('Upload and activate frontend') or steps.get('Deploy the checked image') or {}
    smoke = steps.get('Deploy world WebSocket and verify guest chronicle') or steps.get('Upload and activate frontend') or {}
    if reported and (not ready or seconds(ready, reported) < 0):
        raise ValueError('READY can only be reported after successful deployment')
    if ready and receipt['requested_at'] and seconds(receipt['requested_at'], ready) < -1:
        raise ValueError('The deployment was already complete at command time')
    total = seconds(receipt['requested_at'], reported)
    return dict(release_id=receipt['release_id'], component=component, environment=target,
                workflow_sha=run['head_sha'], url=run['html_url'], attempt=run['run_attempt'],
                requested_at=receipt['requested_at'], created_at=run['created_at'], first_job_at=first,
                queue_seconds=seconds(run['created_at'], first), checks_started_at=min(
                    (j['started_at'] for j in checks if j.get('started_at')), default=None),
                checks_ended_at=max((j['completed_at'] for j in checks if j.get('completed_at')), default=None),
                activation_started_at=activation.get('started_at'), activation_ended_at=activation.get('completed_at'),
                staging_started_at=steps.get('Stage frontend files on the server',{}).get('started_at'),
                staging_ended_at=steps.get('Stage frontend files on the server',{}).get('completed_at'),
                public_check_at=smoke.get('completed_at'), deploy_ready_at=ready, reported_at=reported,
                seconds_to_ready=seconds(receipt['requested_at'], ready), seconds_to_report=total,
                within_120_seconds=(total <= 120 if total is not None else None),
                publication=deploy.get('conclusion') or deploy.get('status') or 'no publication',
                background={j['name']: j['conclusion'] or j['status'] for j in background})


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    sub = parser.add_subparsers(dest='operation', required=True)
    start = sub.add_parser('start', help='Create one receipt at the start of a release command')
    start.add_argument('receipt', type=Path)
    start.add_argument('--requested-at', help='Actual command timestamp with timezone; default is now')
    report = sub.add_parser('report', help='Print one JSON line per publication')
    report.add_argument('receipt', type=Path)
    report.add_argument('component', choices=REPOSITORIES)
    report.add_argument('target', choices=['test', 'production'])
    report.add_argument('run_id', type=int)
    report.add_argument('--reported-at', help='Actual time of the owner notification, when known')
    report.add_argument('--snapshot', type=Path, help='Offline JSON with run and jobs from GitHub')
    series = sub.add_parser('series', help='Evaluate the last ten distinct publications per component and environment')
    series.add_argument('journal', type=Path)
    args = parser.parse_args()
    if args.operation == 'series':
        rows = [json.loads(line) for line in args.journal.read_text(encoding='utf-8-sig').splitlines() if line.strip()]
        for result in summarize_series(rows):
            print(json.dumps(result, ensure_ascii=False))
        return
    if args.operation == 'start':
        timestamp = args.requested_at or now()
        instant(timestamp)
        with args.receipt.open('x', encoding='utf-8') as stream:
            json.dump(dict(release_id=str(uuid4()), requested_at=timestamp), stream)
        return
    receipt = json.loads(args.receipt.read_text(encoding='utf-8-sig'))
    if args.snapshot:
        snapshot = json.loads(args.snapshot.read_text(encoding='utf-8-sig'))
        run, jobs = snapshot['run'], snapshot['jobs']
    else:
        run, jobs = read_run(REPOSITORIES[args.component], args.run_id)
    expected_url = f'https://github.com/fedornabilkin/{REPOSITORIES[args.component]}/actions/runs/{args.run_id}'
    if run['html_url'] != expected_url or not re.fullmatch('[a-f0-9]{40}', run['head_sha']):
        sys.exit('Run does not match the requested repository or id')
    if args.component == 'bot' and args.target != 'production':
        sys.exit('The Telegram bot deploys only to production')
    print(json.dumps(summarize(receipt, args.component, args.target, run, jobs, args.reported_at), ensure_ascii=False))


def summarize_series(rows):
    groups = defaultdict(dict)
    for row in rows:
        if row.get('already_published') or row['publication'] != 'success':
            continue
        group = groups[(row['component'],row['environment'])]
        key = row['url']
        # A later report may supply the actual notification for an earlier READY record.
        if key not in group or row.get('reported_at'):
            group[key] = row
    for (component,target), releases in sorted(groups.items()):
        recent = sorted(releases.values(),key=lambda row: instant(row['deploy_ready_at']))[-10:]
        times = [r['seconds_to_report'] for r in recent if r['seconds_to_report'] is not None]
        yield dict(component=component, environment=target, publications=len(recent), measured=len(times),
                   missing_notifications=len(recent)-len(times), maximum_seconds=max(times,default=None),
                   over_budget=[r['url'] for r in recent if r['within_120_seconds'] is False],
                   last_ten_within_budget=len(times)==10 and max(times)<=120)


if __name__ == '__main__':
    main()
