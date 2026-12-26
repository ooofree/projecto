#!/usr/bin/env bash
cd /tmp
python3 - <<'EOF'
import re
h=open("pg_materials.html",encoding="utf-8").read()
# 统计每个 select 的 option 数与 name/id
sel=re.findall(r"<select[^>]*>.*?</select>", h, re.S)
from collections import Counter
c=Counter()
for s in sel:
    tag=re.match(r"<select[^>]*>", s).group(0)
    n=s.count("<option")
    key=re.search(r'(name|id)="([^"]+)"', tag)
    c[(key.group(2) if key else "?", n)] += 1
for k,v in c.most_common(12):
    print(k, "x", v)
print("total select", len(sel), "total option", h.count("<option"))
EOF
