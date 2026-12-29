#!/usr/bin/env python3
"""Sums up the commands in the log of a MongoDB server (standard input) by collection, command and plan."""
import collections
import json
import sys

totals = collections.defaultdict(lambda: [0, 0, 0, 0])
for line in sys.stdin:
    if '"Slow query"' not in line:
        continue
    attributes = json.loads(line)['attr']
    command = attributes.get('command', {})
    if '.system.' in attributes.get('ns', '') or not command:
        continue
    name = next(iter(command))
    entry = totals[(attributes['ns'], name, attributes.get('planSummary', '-')[:70])]
    entry[0] += 1
    entry[1] += attributes.get('durationMillis', 0)
    entry[2] += attributes.get('docsExamined', 0)
    entry[3] += attributes.get('workingMillis', 0)
print('commands   ms  documents read  collection, command, plan')
for key, (count, ms, documents, _) in sorted(totals.items(), key=lambda item: (-item[1][1], -item[1][0]))[:60]:
    print(f'{count:8} {ms:4} {documents:15}  {", ".join(key)}')
print('all commands:', sum(entry[0] for entry in totals.values()), 'ms:', sum(entry[1] for entry in totals.values()))
