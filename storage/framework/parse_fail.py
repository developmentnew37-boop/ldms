import re
t=open(r"storage/framework/test-out.txt",encoding="utf-8",errors="ignore").read()
# find assertSeeText targets from message
for needle in ["Deleting links","Remote wiped: 0","under resource pressure","Next attempt","Remote wipe","Retry failed"]:
    print(needle, "->", ("contains \""+needle+"\"") in t or ("contains '"+needle+"'") in t)
idx=t.find("Failed asserting")
print(t[idx:idx+200] if idx>=0 else "no fail msg")
