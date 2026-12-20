"""VitaGuard_Q synthetic readings. Python 3.9+, no external packages."""
import argparse
import datetime as dt
import getpass
import json
import os
import random
import sys
import time
import urllib.error
import urllib.request
import uuid


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, req, fp, code, msg, headers, newurl):
        return None


def send(url, key, endpoint, data):
    """Reuse the event ID and encoded body after a transport failure."""
    request = urllib.request.Request(
        url.rstrip("/") + "/api/v1/" + endpoint,
        json.dumps(data, allow_nan=False).encode(),
        {"Content-Type": "application/json", "Authorization": "Bearer " + key},
    )
    opener = urllib.request.build_opener(urllib.request.ProxyHandler({}), NoRedirect())
    for attempt in range(3):
        try:
            with opener.open(request, timeout=6) as response:
                return response.status, json.load(response)
        except urllib.error.HTTPError as error:
            if error.code < 500 or attempt == 2:
                try:
                    return error.code, json.load(error)
                except ValueError:
                    return error.code, {"error": "non_json_response"}
        except OSError:
            if attempt == 2:
                raise
        time.sleep(2 ** attempt)


def sample(patient, mode, when):
    data = {"event_id": str(uuid.uuid4()), "measured_at": when.isoformat()}
    if mode == "environment":
        data.update(ambient_temp_c=round(random.uniform(19, 27), 2),
                    humidity_pct=random.randint(35, 75))
        return "environment", data
    data.update(patient_id=patient, heart_rate_bpm=random.randint(60, 95))
    if mode != "single":
        data.update(spo2_pct=random.randint(95, 100),
                    systolic_mmhg=random.randint(105, 130),
                    diastolic_mmhg=random.randint(65, 85),
                    body_temp_c=round(random.uniform(36, 37.2), 1))
    return "measurements", data


def main():
    cli = argparse.ArgumentParser(description=__doc__)
    cli.add_argument("--url", default="http://127.0.0.1:8080")
    cli.add_argument("--patients", nargs="+", type=int, help="Medical record IDs, in rotation")
    cli.add_argument("--mode", choices=["full", "single", "environment", "mixed",
                                       "duplicate", "late", "invalid-key", "unbound"], default="full")
    cli.add_argument("--count", type=int, default=1, help="Number of rounds")
    cli.add_argument("--interval", nargs=2, type=float, default=(0, 0), metavar=("MIN", "MAX"))
    args = cli.parse_args()
    if args.mode != "environment" and not args.patients:
        cli.error("Supply --patients with one or more medical record IDs")
    if args.count < 1 or any(x < 1 for x in args.patients or []) or not 0 <= args.interval[0] <= args.interval[1]:
        cli.error("Check IDs, count and interval")
    key = "0" * 64 if args.mode == "invalid-key" else os.getenv("VITAGUARD_DEVICE_KEY") or getpass.getpass("Device key: ")
    if len(key) != 64 or any(c not in "0123456789abcdef" for c in key):
        cli.error("Expected a 64-character lowercase hexadecimal device key")
    for i in range(args.count):
        patient = args.patients[i % len(args.patients)] if args.patients else None
        now = dt.datetime.now(dt.timezone.utc)
        event = sample(patient, args.mode, now)
        jobs = [(event, {"invalid-key": 401, "unbound": 403}.get(args.mode, 201))]
        if args.mode == "duplicate":
            jobs.append((event, 200))
        elif args.mode == "late":
            jobs.append((sample(patient, "single", now - dt.timedelta(hours=1)), 201))
        elif args.mode == "mixed":
            jobs.append((sample(None, "environment", now), 201))
        for (endpoint, data), expected in jobs:
            status, body = send(args.url, key, endpoint, data)
            print(endpoint, status, "id=", body.get("id"), body.get("error", ""))
            if status != expected and not (expected == 201 and status == 200 and body.get("duplicate")):
                return 1
        if i + 1 < args.count:
            time.sleep(random.uniform(*args.interval))
    return 0


if __name__ == "__main__":
    try:
        sys.exit(main())
    except (OSError, ValueError) as exc:
        sys.exit("Upload failed: " + type(exc).__name__)
