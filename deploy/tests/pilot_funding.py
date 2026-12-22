"""Summarise the test world's preflight without publishing accounts or user IDs."""
import json
import sys
from decimal import Decimal


def summary(snapshot):
    cities = snapshot['cities']
    starts = [c for c in cities if c['two_starts_funded']]
    rewards = any(c['two_reward_sets_funded'] for c in starts)
    npc = snapshot.get('npc') or {}
    jobs = npc.get('workplaces', [])
    positive = sum(Decimal(row['free_cr'] or '0') > 0 for row in jobs)
    wallet = Decimal(npc.get('wallet_cr') or '0') > 0
    return (f'two starts={"yes" if starts else "no"}, rewards in same city={"yes" if rewards else "no"}, '
            f'NPC wallet positive={"yes" if wallet else "no"}, positive budgets={positive}/{len(jobs)}')


if __name__ == '__main__':
    status = 'unknown'
    for line in sys.stdin:
        if '"pilot_funding"' not in line:
            print(line, end='')
            continue
        try:
            status = summary(json.loads(line)['pilot_funding'])
        except (ValueError, KeyError, TypeError, ArithmeticError):
            print('::warning::Could not read the pilot funding summary.')
    print('Pilot funding: ' + status)
    with open(sys.argv[1], 'a', encoding='utf-8') as output:
        print('funding=' + status, file=output)
