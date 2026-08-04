#!/usr/bin/env python3
import re
import sys
from collections import defaultdict

path = sys.argv[1] if len(sys.argv) > 1 else "-"
text = sys.stdin.read() if path == "-" else open(path).read()
vals = defaultdict(dict)

for line in text.splitlines():
    for metric in ("storage_used_bytes", "files", "folders", "shares_received", "quota_bytes"):
        m = re.match(
            rf'nextcloud_usermetrics_user_{metric}\{{user="([^"]+)"\}} ([0-9.eE+-]+)',
            line,
        )
        if m:
            vals[m.group(1)][metric] = float(m.group(2))
    m = re.match(
        r'nextcloud_usermetrics_user_shares\{user="([^"]+)",type="([^"]+)"\} ([0-9.]+)',
        line,
    )
    if m:
        vals[m.group(1)]["shares"] = vals[m.group(1)].get("shares", 0.0) + float(m.group(3))

print(f'{"user":>8}  {"GiB":>7}  {"files":>6}  {"folders":>7}  {"shares":>6}  {"recv":>4}')
for u in sorted(vals):
    v = vals[u]
    print(
        f"{u:>8}  {v.get('storage_used_bytes', 0) / 1024**3:7.3f}  "
        f"{int(v.get('files', 0)):6d}  {int(v.get('folders', 0)):7d}  "
        f"{int(v.get('shares', 0)):6d}  {int(v.get('shares_received', 0)):4d}"
    )

print("---")
for line in text.splitlines():
    if line.startswith("nextcloud_usermetrics_users{") or line.startswith(
        "nextcloud_usermetrics_collector_duration"
    ):
        print(line)
