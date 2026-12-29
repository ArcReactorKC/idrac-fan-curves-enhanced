#!/usr/bin/env python3
"""Independent watchdog and Home Assistant bridge for iDRAC Fan Curves. See README.md."""
import argparse
import json
import math
import os
import re
import subprocess
import sys
import time
from collections import namedtuple

HEARTBEAT_PATH = "/var/local/idrac-fan-curves/heartbeat.json"   # fixed: this is all the bridge ever reads
DELL_AUTO = ["raw", "0x30", "0x30", "0x01", "0x01"]             # fixed: this is all it ever sends
MAX_HEARTBEAT_BYTES = 65536
CLOCK_SKEW_S = 60       # how far ahead of this machine's clock a heartbeat may be


class BadHeartbeat(ValueError):
    pass


class BadConfig(ValueError):
    pass


Result = namedtuple("Result", "code out err")    # code is None if the program didn't run to completion


def _number(value):
    return isinstance(value, (int, float)) and not isinstance(value, bool) and math.isfinite(value)


def _no_constants(name):
    raise ValueError(f"{name} is not JSON")


def _finite(text):
    """Refuse numbers that JSON allows but a float can't hold, wherever they are in the heartbeat."""
    if not math.isfinite(float(text)):
        raise ValueError("number out of range")
    return float(text) if re.search("[.eE]", text) else int(text)


def parse_heartbeat(data):
    """Validate heartbeat bytes and return only the contract's fields."""
    if len(data) > MAX_HEARTBEAT_BYTES:
        raise BadHeartbeat("heartbeat is too large")
    try:
        hb = json.loads(data.decode("utf-8"), parse_constant=_no_constants,
                        parse_float=_finite, parse_int=_finite)
    except (ValueError, RecursionError) as e:
        raise BadHeartbeat("heartbeat is not valid JSON") from e
    if not isinstance(hb, dict):
        raise BadHeartbeat("heartbeat is not an object")
    for key in ("temperatures", "rpm"):
        if hb.get(key) == []:      # PHP encodes an empty array as [] unless told otherwise
            hb[key] = {}
    checks = {
        "ts": lambda v: _number(v) and v > 0,
        "mode": lambda v: isinstance(v, str),
        "alarm": lambda v: v is None or isinstance(v, str),
        "temperatures": lambda v: isinstance(v, dict),
        "rpm": lambda v: isinstance(v, dict),
        "command_pct": lambda v: v is None or (_number(v) and 0 <= v <= 100),
        "monitor": lambda v: isinstance(v, bool),
    }
    for key, valid in checks.items():
        if key not in hb or not valid(hb[key]):
            raise BadHeartbeat(f"heartbeat field {key} is missing or invalid")
    return {key: hb[key] for key in checks}


# ---- configuration

def _matches(pattern):
    return lambda v: isinstance(v, str) and re.fullmatch(pattern, v) is not None


def _whole(low, high):
    return lambda v: isinstance(v, int) and not isinstance(v, bool) and low <= v <= high


_HOST = _matches(r"[A-Za-z0-9][A-Za-z0-9._:-]*")
_USER = _matches(r"[A-Za-z0-9_][A-Za-z0-9._-]*")
_PATH = _matches(r"[^\s\"'%~$-][^\s\"'%$]*")     # ssh splits and expands paths, so keep them plain
_REQUIRED = object()

_SECTIONS = {
    "ssh": {"host": (_HOST, _REQUIRED), "user": (_USER, _REQUIRED), "port": (_whole(1, 65535), 22),
            "identity_file": (_PATH, _REQUIRED), "known_hosts": (_PATH, _REQUIRED)},
    "mqtt": {"config_dir": (_PATH, _REQUIRED), "topic": (_matches(r"[A-Za-z0-9_-]+(/[A-Za-z0-9_-]+)*"), _REQUIRED)},
    "idrac": {"host": (_HOST, _REQUIRED), "user": (_USER, _REQUIRED), "password_file": (_PATH, _REQUIRED),
              "cipher_suite": (lambda v: v is None or _whole(0, 17)(v), None)},
}


def _check(data, fields, where):
    if not isinstance(data, dict):
        raise BadConfig(f"{where} must be an object")
    unknown = set(data) - set(fields)
    if unknown:
        raise BadConfig(f"{where}: unknown setting {', '.join(sorted(unknown))}")
    out = {}
    for key, (valid, default) in fields.items():
        value = data.get(key, default)
        if value is _REQUIRED:
            raise BadConfig(f"{where}: {key} is required")
        if not valid(value):
            raise BadConfig(f"{where}: {key} is invalid")
        out[key] = value
    return out


def check_config(data):
    """Fill in defaults; refuse anything unknown so a typo or a pasted password is noticed."""
    anything = lambda v: True  # noqa: E731
    cfg = _check(data, {"poll_s": (_whole(5, 3600), 30), "max_age_s": (_whole(90, 86400), 300),
                        "ssh": (anything, _REQUIRED), "mqtt": (anything, None), "idrac": (anything, None)}, "config")
    if cfg["max_age_s"] < 3 * cfg["poll_s"]:
        raise BadConfig("config: max_age_s must be at least 3 x poll_s")
    for name, fields in _SECTIONS.items():
        if name == "ssh" or cfg[name] is not None:
            cfg[name] = _check(cfg[name], fields, name)
    return cfg


# ---- external programs

def run_command(argv, stdin=b"", env=None, timeout=20):
    """Run without a shell. Every failure comes back as a Result, never as an exception."""
    try:
        p = subprocess.run(argv, input=stdin, stdout=subprocess.PIPE, stderr=subprocess.PIPE,
                           env={**os.environ, **(env or {})}, timeout=timeout, check=False)
    except subprocess.TimeoutExpired:
        return Result(None, b"", f"{argv[0]} timed out")
    except OSError as e:
        return Result(None, b"", f"{argv[0]} could not be started: {e.strerror}")
    lines = p.stderr.decode("utf-8", "replace").strip().splitlines()
    return Result(p.returncode, p.stdout, lines[-1][:200] if lines else f"{argv[0]} exit code {p.returncode}")


def ssh_command(ssh):
    options = ["StrictHostKeyChecking=yes", f"UserKnownHostsFile={ssh['known_hosts']}", "GlobalKnownHostsFile=/dev/null",
               "BatchMode=yes", "IdentitiesOnly=yes", "ClearAllForwardings=yes", "ConnectTimeout=10"]
    argv = ["ssh", "-F", "none", "-T", "-p", str(ssh["port"]), "-i", ssh["identity_file"]]
    for option in options:
        argv += ["-o", option]
    return argv + ["--", f"{ssh['user']}@{ssh['host']}", f"cat {HEARTBEAT_PATH}"]


def ipmi_command(idrac):
    cipher = [] if idrac["cipher_suite"] is None else ["-C", str(idrac["cipher_suite"])]
    return ["ipmitool", "-I", "lanplus", *cipher, "-H", idrac["host"], "-U", idrac["user"],
            "-f", idrac["password_file"], *DELL_AUTO]


# ---- the watchdog

def read_heartbeat(ssh, run, now):
    """Return (heartbeat or None, age or None, status, reason)."""
    r = run(ssh_command(ssh))
    if r.code is None or r.code == 255:      # 255 is ssh's own failure, anything else came from cat
        return None, None, "unreachable", r.err
    if r.code != 0:
        return None, None, "missing", r.err
    try:
        hb = parse_heartbeat(r.out)
    except BadHeartbeat as e:
        return None, None, "invalid", str(e)
    age = now - hb["ts"]
    if age < -CLOCK_SKEW_S:
        return None, None, "invalid", "heartbeat is from the future; check both clocks"
    return hb, max(0, round(age)), "ok", None


class Watchdog:
    def __init__(self, cfg, armed, run=run_command, wall=time.time, mono=time.monotonic, log=print):
        if armed and cfg["idrac"] is None:
            raise BadConfig("--arm needs the idrac section")
        self.cfg, self.armed, self.run, self.wall, self.mono, self.log = cfg, armed, run, wall, mono, log
        self.alive_at = mono()       # monotonic time of the newest heartbeat; startup counts as one
        self.failsafe = "none"       # none, dry_run, sent or failed, for the current incident
        self.last_status = None

    def step(self):
        """One check: read, act if the heartbeat is lost, then tell Home Assistant."""
        hb, age, status, reason = read_heartbeat(self.cfg["ssh"], self.run, self.wall())
        if hb and age > self.cfg["max_age_s"]:
            hb, status, reason, lost = None, "stale", f"heartbeat is {age} s old", True
        elif hb:
            self.alive_at, lost = self.mono() - age, False
        else:
            lost = self.mono() - self.alive_at > self.cfg["max_age_s"]
        if status != self.last_status:
            self.log(f"heartbeat {status}" + (f": {reason}" if reason else ""))
            self.last_status = status

        problem = None
        if lost:
            problem = f"Heartbeat {status}: {reason}. {self._dell_auto()}"
        elif hb:
            self.failsafe = "none"
        message = problem or (hb["alarm"] if hb else None)

        state = {"status": status, "reason": reason, "heartbeat_age_s": age, "armed": self.armed,
                 "failsafe": self.failsafe, "heartbeat": hb}
        self._publish("state", state)
        self._publish("alarm", {"active": message is not None, "message": message})
        return state

    def _dell_auto(self):
        """Hand the fans to Dell once per incident, retrying until the iDRAC accepts it."""
        if not self.armed:
            if self.failsafe != "dry_run":
                self.log("dry run: would set Dell automatic fan control (start with --arm to do it)")
            self.failsafe = "dry_run"
            return "Dry run: fans were not changed"
        if self.failsafe != "sent":
            r = self.run(ipmi_command(self.cfg["idrac"]))
            self.failsafe = "sent" if r.code == 0 else "failed"
            self.log("Dell automatic fan control set" if r.code == 0 else f"could not set Dell auto: {r.err}")
            if r.code != 0:
                return f"Could not set Dell automatic fan control: {r.err}"
        return "Dell automatic fan control was set"

    def _publish(self, name, payload):
        mqtt = self.cfg["mqtt"]
        if mqtt is None:
            return
        # Broker address and login are read by mosquitto_pub itself from <config_dir>/mosquitto_pub
        r = self.run(["mosquitto_pub", "-t", f"{mqtt['topic']}/{name}", "-q", "1", "-s"],
                     stdin=json.dumps(payload).encode(), env={"XDG_CONFIG_HOME": mqtt["config_dir"]})
        if r.code != 0:
            self.log(f"MQTT publish failed: {r.err}")


def _check_private(path):
    if os.name == "posix":
        try:
            mode = os.stat(path).st_mode
        except OSError as e:
            raise BadConfig(f"{path}: {e.strerror}") from e
        if mode & 0o077:
            raise BadConfig(f"{path} must only be readable by its owner (chmod 600)")


def main(argv=None, run=run_command, log=lambda text: print(text, flush=True)):
    parser = argparse.ArgumentParser(description="Watch the iDRAC Fan Curves heartbeat from another machine.")
    parser.add_argument("config", help="path to config.json")
    action = parser.add_mutually_exclusive_group()
    action.add_argument("--check", action="store_true", help="read the heartbeat once, print it and exit; changes nothing")
    action.add_argument("--arm", action="store_true", help="really set Dell automatic fan control when the heartbeat is lost")
    args = parser.parse_args(argv)
    try:
        with open(args.config, encoding="utf-8") as f:
            cfg = check_config(json.load(f))
        if args.check:
            hb, age, status, reason = read_heartbeat(cfg["ssh"], run, time.time())
            if hb and age > cfg["max_age_s"]:
                status = "stale"
            log(json.dumps({"status": status, "reason": reason, "heartbeat_age_s": age, "heartbeat": hb}, indent=2))
            return 0 if status == "ok" else 1
        if args.arm and cfg["idrac"]:
            _check_private(cfg["idrac"]["password_file"])
        if cfg["mqtt"]:
            _check_private(os.path.join(cfg["mqtt"]["config_dir"], "mosquitto_pub"))
        watchdog = Watchdog(cfg, args.arm, run=run, log=log)
    except (OSError, ValueError) as e:
        log(f"config error: {e}")
        return 2
    log("armed" if args.arm else "dry run: fans will not be changed")
    while True:
        watchdog.step()
        time.sleep(cfg["poll_s"])


if __name__ == "__main__":
    try:
        sys.exit(main())
    except KeyboardInterrupt:
        sys.exit(0)
