"""Use only through m3.sh against the disposable Compose project."""
import concurrent.futures
import datetime as dt
import http.cookiejar
import json
import os
from pathlib import Path
import secrets
import subprocess
import sys
import urllib.error
import urllib.request

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / "tools"))
import simulator

url = sys.argv[1]


class Client:
    def __init__(self, username, password):
        self.http = urllib.request.build_opener(urllib.request.ProxyHandler({}),
                                               urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
        self.csrf = self.call("auth/me")["csrf"]
        self.csrf = self.call("auth/login", username=username, password=password)["csrf"]

    def call(self, path, status=200, **data):
        req = urllib.request.Request(url + "/api/v1/" + path,
                                     json.dumps(data).encode() if data else None,
                                     {"Content-Type": "application/json", "X-CSRF-Token": getattr(self,"csrf","")})
        try:
            with self.http.open(req, timeout=8) as response:
                code, result = response.status, json.load(response)
        except urllib.error.HTTPError as err:
            code, result = err.code, json.load(err)
        assert status == code, (path, status, code, result.get("error"))
        return result


def post(body, status, endpoint="measurements", token=None):
    code, result = simulator.send(url, token or key, endpoint, body)
    assert code == status, (endpoint, code, status, result.get("error"))
    return result["id"] if code in (200,201) else None


admin = Client(input().strip(),input().strip())
password = secrets.token_hex(12)
uid = admin.call("admin/users", name="A", username="alice", password=password, role="user")["id"]
alice = Client("alice",password)
a = alice.call("patients")["items"][0]["id"]
b, c = [admin.call("admin/patients",name=x)["id"] for x in ["B","C"]]
device = admin.call("admin/devices",name="Robot")["id"]
key = admin.call("admin/devices",id=device,action="rotate_key")["temporary"]
bindings = [admin.call("admin/grants",type="device_patients",device_id=device,patient_id=p)["id"]
            for p in [a,b]]
now = dt.datetime.now(dt.timezone.utc)
_, body = simulator.sample(a,"full",now)
post(body,401,token="0"*64)
post(dict(body,patient_id=c),403)
for invalid in [{"patient_id":str(a)},{"device_id":1},{"ecg":[]},{"measured_at":"2026-02-30T12:00:00Z"},
                {"measured_at":"2026-02-01T12:00:00"},{"spo2_pct":101},{"heart_rate_bpm":True},
                {"body_temp_c":36.678},{"event_id":"bad"}]:
    post(dict(body,**invalid),422)
base = {k:body[k] for k in ("patient_id","measured_at","event_id")}
post(base,422)
post(dict(base,systolic_mmhg=123),422)
post(dict(base,humidity_pct=12),422,"environment")
alice.call("measurements",401,**body)
assert not alice.call(f"patients/{a}/measurements")["items"]
print("Invalid writes rejected")
first = post(body,201)
assert post(dict(reversed(list(body.items()))),200)==first
same_time = now.astimezone(dt.timezone(dt.timedelta(hours=8))).isoformat()
assert post(dict(body,measured_at=same_time),200)==first
post(dict(body,patient_id=b),409)
_, single = simulator.sample(a,"single",now+dt.timedelta(seconds=2))
with concurrent.futures.ThreadPoolExecutor(4) as pool:
    results = list(pool.map(lambda _:simulator.send(url,key,"measurements",single),range(4)))
assert sorted(x[0] for x in results)==[200,200,200,201]
assert len(set(x[1]["id"] for x in results))==1
_, old = simulator.sample(a,"single",now-dt.timedelta(hours=2))
post(old,201)
latest = alice.call(f"patients/{a}/latest")["latest"]
assert latest["heart_rate_bpm"]["value"]==single["heart_rate_bpm"]
assert latest["body_temp_c"]["id"]==first
history = f"patients/{a}/measurements"
page = alice.call(history+"?limit=2")
assert len(page["items"])==2 and page["next_before"]==first
assert len(alice.call(history+f"?before={first}")["items"])==1
assert len(alice.call(history+"?metric=body_temp_c")["items"])==1
assert len(alice.call(history+"?from="+now.strftime("%Y-%m-%dT%H:%M:%SZ"))["items"])==2
alice.call(f"patients/{b}/latest",404)
alice.call(f"patients/{b}/measurements",404)
envpath = f"devices/{device}/environment"
alice.call(envpath,404)
print("Concurrent retry, ordering, filters and isolation OK")
for mode, ids in [("mixed",[a,b]),("duplicate",[b]),("late",[b]),("unbound",[c]),("invalid-key",[b])]:
    subprocess.run([sys.executable,"-B",simulator.__file__,"--url",url,"--mode",mode,"--count",str(len(ids)),
                    "--patients",*map(str,ids)],env=dict(os.environ,VITAGUARD_DEVICE_KEY=key),check=True)
assert len(admin.call(f"patients/{b}/measurements")["items"])==4
assert len(alice.call(history)["items"])==4
assert len(admin.call(envpath)["items"])==2
alice.call(envpath,404)
assert admin.call("devices")["items"][0]["last_seen_at"]
assert admin.call(f"devices/{device}/latest")["latest"]["ambient_temp_c"]
grant = admin.call("admin/grants",type="device_viewers",device_id=device,user_id=uid)["id"]
assert len(alice.call(envpath)["items"])==2
admin.call("admin/grants",type="device_viewers",id=grant,action="revoke")
alice.call(envpath,404)
admin.call("admin/grants",type="device_patients",id=bindings[0],action="revoke")
post(body,403)
newkey = admin.call("admin/devices",id=device,action="rotate_key")["temporary"]
post(body,401)
admin.call("admin/devices",id=device,action="revoke_key")
post(body,401,token=newkey)
for _ in range(122):
    status, _result = simulator.send(url,"0"*64,"measurements",body)
    if status==429:
        break
    assert status==401
else:
    raise AssertionError("Missing rate limit")
print("Rate limiting OK")
print("M3 OK")
