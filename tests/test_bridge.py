"""Offline tests for extras/idrac_bridge.py. No network, SSH, MQTT or IPMI is touched.

Run: python tests/test_bridge.py
"""
import json
import os
import subprocess
import sys
import tempfile
import unittest
from pathlib import Path
from unittest import mock

sys.dont_write_bytecode = True
sys.path.insert(0, str(Path(__file__).resolve().parent.parent / "extras"))
import idrac_bridge as bridge  # noqa: E402

NOW = 1_800_000_000


def beat(**changes):
    data = {"ts": NOW, "mode": "curve", "alarm": None, "temperatures": {"cpu": 50},
            "rpm": {"Fan1": 4000}, "command_pct": 25, "monitor": False}
    data.update(changes)
    return data


def raw(**changes):
    return json.dumps(beat(**changes)).encode()


class HeartbeatParsing(unittest.TestCase):
    def test_accepts_contract(self):
        self.assertEqual(bridge.parse_heartbeat(raw()), beat())

    def test_accepts_null_command_and_text_alarm(self):
        hb = bridge.parse_heartbeat(raw(command_pct=None, alarm="CPU hot", monitor=True))
        self.assertEqual((hb["command_pct"], hb["alarm"], hb["monitor"]), (None, "CPU hot", True))

    def test_empty_php_array_is_an_empty_object(self):
        self.assertEqual(bridge.parse_heartbeat(raw(rpm=[]))["rpm"], {})

    def test_drops_unknown_fields(self):
        self.assertNotIn("extra", bridge.parse_heartbeat(raw(extra="x")))

    def test_rejects_wrong_types(self):
        bad = {"ts": ["1", True, None, -1], "mode": [None, 3], "alarm": [False, 1],
               "temperatures": [None, [1]], "rpm": ["x"], "command_pct": ["5", True, 101, -1],
               "monitor": [0, None, "false"]}
        for key, values in bad.items():
            for value in values:
                with self.subTest(key=key, value=value), self.assertRaises(bridge.BadHeartbeat):
                    bridge.parse_heartbeat(raw(**{key: value}))

    def test_rejects_each_missing_field(self):
        for key in beat():
            data = beat()
            del data[key]
            with self.subTest(key=key), self.assertRaises(bridge.BadHeartbeat):
                bridge.parse_heartbeat(json.dumps(data).encode())

    def test_rejects_garbage(self):
        for text in (b"", b"{", b"[]", b"\xff", b'{"ts": NaN}', raw(ts=1e999), raw(rpm={"a": float("nan")}),
                     raw().replace(b"4000", b"1e999"), raw().replace(b"4000", b"9" * 400),
                     raw().replace(b"1800000000", b"9" * 400),
                     b"[" * 60000, raw() + b" " * bridge.MAX_HEARTBEAT_BYTES):
            with self.subTest(text=text[:20]), self.assertRaises(bridge.BadHeartbeat):
                bridge.parse_heartbeat(text)


def config(**changes):
    cfg = {"ssh": {"host": "unraid.example", "user": "root", "identity_file": "/keys/id", "known_hosts": "/keys/known_hosts"},
           "mqtt": {"config_dir": "/etc/bridge/mqtt", "topic": "idrac-fan-curves"},
           "idrac": {"host": "idrac.example", "user": "fanwatch", "password_file": "/keys/ipmi"}}
    cfg.update(changes)
    return bridge.check_config(cfg)


class ConfigRules(unittest.TestCase):
    def test_defaults(self):
        cfg = config()
        self.assertEqual((cfg["poll_s"], cfg["max_age_s"], cfg["ssh"]["port"]), (30, 300, 22))

    def test_mqtt_and_idrac_are_optional(self):
        cfg = bridge.check_config({"ssh": config()["ssh"]})
        self.assertIsNone(cfg["mqtt"])
        self.assertIsNone(cfg["idrac"])

    def test_rejects_unsafe_or_unknown_values(self):
        ssh, mqtt, idrac = config()["ssh"], config()["mqtt"], config()["idrac"]
        bad = [{"ssh": None}, {"ssh": {**ssh, "host": "-oProxyCommand=x"}}, {"ssh": {**ssh, "user": "a b"}},
               {"ssh": {**ssh, "port": 0}}, {"ssh": {**ssh, "port": True}}, {"ssh": {**ssh, "password": "x"}},
               {"ssh": {**ssh, "known_hosts": "/a b"}}, {"ssh": {**ssh, "identity_file": ""}},
               {"mqtt": {**mqtt, "topic": "a/#"}}, {"mqtt": {**mqtt, "password": "x"}},
               {"idrac": {**idrac, "password": "x"}}, {"idrac": {**idrac, "host": "-x"}},
               {"idrac": {**idrac, "cipher_suite": "3"}}, {"armed": True},
               {"poll_s": 1}, {"max_age_s": 60}, {"max_age_s": "300"}, {"poll_s": 200}]
        for change in bad:
            with self.subTest(change=change), self.assertRaises(bridge.BadConfig):
                config(**change)


class Commands(unittest.TestCase):
    def test_ssh_is_strict_noninteractive_and_only_reads_the_heartbeat(self):
        argv = bridge.ssh_command(config()["ssh"])
        for option in ("StrictHostKeyChecking=yes", "BatchMode=yes", "IdentitiesOnly=yes",
                       "UserKnownHostsFile=/keys/known_hosts", "GlobalKnownHostsFile=/dev/null"):
            self.assertIn(option, argv)
        self.assertEqual(argv[:3], ["ssh", "-F", "none"])
        self.assertEqual(argv[-3:], ["--", "root@unraid.example", "cat /var/local/idrac-fan-curves/heartbeat.json"])

    def test_ipmi_only_sends_dell_auto_with_password_from_file(self):
        self.assertEqual(bridge.ipmi_command(config()["idrac"]),
                         ["ipmitool", "-I", "lanplus", "-H", "idrac.example", "-U", "fanwatch", "-f", "/keys/ipmi",
                          "raw", "0x30", "0x30", "0x01", "0x01"])

    def test_ipmi_cipher_suite_is_optional(self):
        argv = bridge.ipmi_command(config(idrac={**config()["idrac"], "cipher_suite": 3})["idrac"])
        self.assertEqual(argv[argv.index("-C") + 1], "3")


class RunCommand(unittest.TestCase):
    """The one place a real process starts: this Python interpreter, never ssh, ipmitool or mosquitto_pub."""
    def test_passes_stdin_and_environment(self):
        code = "import os,sys; print(os.environ['BRIDGE_X'] + sys.stdin.read())"
        r = bridge.run_command([sys.executable, "-c", code], stdin=b"in", env={"BRIDGE_X": "env"})
        self.assertEqual((r.code, r.out.strip()), (0, b"envin"))

    def test_timeout_is_a_failure(self):
        r = bridge.run_command([sys.executable, "-c", "import time; time.sleep(20)"], timeout=0.3)
        self.assertIsNone(r.code)
        self.assertIn("timed out", r.err)

    def test_absent_program_is_a_failure(self):
        self.assertIsNone(bridge.run_command(["no-such-program-idrac-bridge"]).code)


class FakeRunner:
    """Stands in for ssh, ipmitool and mosquitto_pub, and records what would have run."""
    def __init__(self):
        self.ssh = bridge.Result(0, raw(), "")
        self.ipmi = bridge.Result(0, b"", "")
        self.mqtt = bridge.Result(0, b"", "")
        self.calls = []

    def __call__(self, argv, stdin=b"", env=None, timeout=20):
        self.calls.append((argv, stdin, env))
        return {"ssh": self.ssh, "ipmitool": self.ipmi, "mosquitto_pub": self.mqtt}[argv[0]]

    def count(self, program):
        return sum(argv[0] == program for argv, _, _ in self.calls)

    def published(self, suffix):
        """Latest payload for a topic."""
        found = [stdin for argv, stdin, _ in self.calls if argv[0] == "mosquitto_pub" and argv[2].endswith(suffix)]
        return json.loads(found[-1])


class WatchdogCase(unittest.TestCase):
    def make(self, armed=False, **changes):
        self.run_fake, self.t = FakeRunner(), 0
        self.log = []
        return bridge.Watchdog(config(**changes), armed, run=self.run_fake, wall=lambda: NOW + self.t,
                               mono=lambda: 5000 + self.t, log=self.log.append)


class FreshHeartbeat(WatchdogCase):
    def test_is_ok_and_never_touches_ipmi(self):
        state = self.make(armed=True).step()
        self.assertEqual((state["status"], state["failsafe"], state["heartbeat_age_s"]), ("ok", "none", 0))
        self.assertEqual(self.run_fake.count("ipmitool"), 0)

    def test_exactly_max_age_is_still_fresh(self):
        w = self.make(armed=True)
        self.t = 300
        self.assertEqual(w.step()["status"], "ok")

    def test_plugin_alarm_is_forwarded_without_failsafe(self):
        w = self.make(armed=True)
        self.run_fake.ssh = bridge.Result(0, raw(alarm="CPU hot"), "")
        w.step()
        self.assertEqual(self.run_fake.published("/alarm"), {"active": True, "message": "CPU hot"})
        self.assertEqual(self.run_fake.count("ipmitool"), 0)


class LostHeartbeat(WatchdogCase):
    def test_stale_when_not_armed_is_a_dry_run(self):
        w = self.make()
        self.t = 301
        state = w.step()
        self.assertEqual((state["status"], state["failsafe"]), ("stale", "dry_run"))
        self.assertEqual(self.run_fake.count("ipmitool"), 0)
        self.assertTrue(any("dry run" in line for line in self.log))

    def test_stale_when_armed_sends_dell_auto_once(self):
        w = self.make(armed=True)
        self.t = 301
        self.assertEqual(w.step()["failsafe"], "sent")
        self.t = 331
        self.assertEqual(w.step()["failsafe"], "sent")
        self.assertEqual(self.run_fake.count("ipmitool"), 1)

    def test_failed_send_is_retried(self):
        w = self.make(armed=True)
        self.t = 301
        self.run_fake.ipmi = bridge.Result(1, b"", "session refused")
        self.assertEqual(w.step()["failsafe"], "failed")
        self.assertIn("session refused", self.run_fake.published("/alarm")["message"])
        self.run_fake.ipmi = bridge.Result(0, b"", "")
        self.assertEqual(w.step()["failsafe"], "sent")

    def test_recovery_rearms_for_the_next_incident(self):
        w = self.make(armed=True)
        self.t = 301
        w.step()
        self.run_fake.ssh = bridge.Result(0, raw(ts=NOW + 301), "")
        self.assertEqual(w.step()["failsafe"], "none")
        self.t = 700
        w.step()
        self.assertEqual(self.run_fake.count("ipmitool"), 2)

    def test_unreadable_heartbeat_waits_until_the_last_one_is_too_old(self):
        failures = {"unreachable": bridge.Result(255, b"", "Host key verification failed."),
                    "missing": bridge.Result(1, b"", "No such file"), "invalid": bridge.Result(0, b"{", "")}
        for status, result in failures.items():
            with self.subTest(status=status):
                w = self.make(armed=True)
                self.t = 200
                w.step()                      # good read, but already 200 s old
                self.run_fake.ssh = result
                self.t = 300
                state = w.step()
                self.assertEqual((state["status"], state["failsafe"]), (status, "none"))
                self.assertFalse(self.run_fake.published("/alarm")["active"])
                self.t = 301
                self.assertEqual(w.step()["failsafe"], "sent")
                self.assertTrue(self.run_fake.published("/alarm")["active"])

    def test_never_seen_heartbeat_gets_max_age_from_startup(self):
        w = self.make(armed=True)
        self.run_fake.ssh = bridge.Result(None, b"", "ssh timed out")
        self.t = 300
        self.assertEqual(w.step()["failsafe"], "none")
        self.t = 301
        self.assertEqual(w.step()["failsafe"], "sent")

    def test_far_future_timestamp_is_not_trusted(self):
        w = self.make(armed=True)
        self.run_fake.ssh = bridge.Result(0, raw(ts=NOW + 1000), "")
        self.assertEqual(w.step()["status"], "invalid")
        self.t = 301
        self.assertEqual(w.step()["failsafe"], "sent")

    def test_old_readings_are_not_published(self):
        w = self.make()
        self.t = 301
        w.step()
        self.assertIsNone(self.run_fake.published("/state")["heartbeat"])

    def test_arming_needs_idrac_settings(self):
        with self.assertRaises(bridge.BadConfig):
            self.make(armed=True, idrac=None)


class Mqtt(WatchdogCase):
    def test_publishes_state_by_stdin_with_credentials_left_in_the_client_config(self):
        self.make().step()
        argv, stdin, env = next(c for c in self.run_fake.calls if c[0][0] == "mosquitto_pub")
        self.assertEqual(argv, ["mosquitto_pub", "-t", "idrac-fan-curves/state", "-q", "1", "-s"])
        self.assertEqual(env, {"XDG_CONFIG_HOME": "/etc/bridge/mqtt"})
        self.assertEqual(json.loads(stdin)["heartbeat"], beat())

    def test_failsafe_runs_before_publishing_and_survives_a_dead_broker(self):
        w = self.make(armed=True)
        self.t = 301
        self.run_fake.mqtt = bridge.Result(None, b"", "mosquitto_pub timed out")
        self.assertEqual(w.step()["failsafe"], "sent")
        self.assertEqual([c[0][0] for c in self.run_fake.calls][:3], ["ssh", "ipmitool", "mosquitto_pub"])

    def test_is_optional(self):
        self.make(mqtt=None).step()
        self.assertEqual(self.run_fake.count("mosquitto_pub"), 0)


class CommandLine(WatchdogCase):
    def main(self, *args, cfg=None):
        with tempfile.TemporaryDirectory() as d:
            path = Path(d, "config.json")
            path.write_text(json.dumps(cfg if cfg is not None else config()), encoding="utf-8")
            return bridge.main([str(path), *args], run=self.run_fake, log=self.log.append)

    def setUp(self):
        self.run_fake, self.log = FakeRunner(), []

    def test_check_reads_once_and_changes_nothing(self):
        self.run_fake.ssh = bridge.Result(0, raw(ts=1), "")
        self.assertEqual(self.main("--check"), 1)
        self.assertEqual([c[0][0] for c in self.run_fake.calls], ["ssh"])

    def test_check_succeeds_on_a_fresh_heartbeat(self):
        import time
        self.run_fake.ssh = bridge.Result(0, raw(ts=time.time()), "")
        self.assertEqual(self.main("--check"), 0)

    def test_check_fails_at_once_if_unreachable(self):
        self.run_fake.ssh = bridge.Result(255, b"", "refused")
        self.assertEqual(self.main("--check"), 1)

    def test_check_cannot_be_combined_with_arm(self):
        with self.assertRaises(SystemExit), open(os.devnull, "w") as null:
            old, sys.stderr = sys.stderr, null
            try:
                self.main("--check", "--arm")
            finally:
                sys.stderr = old

    def run_loop(self, *args):
        """Run the real loop for one check, with real (temporary) private files."""
        with tempfile.TemporaryDirectory() as d:
            for name in ("ipmi", "mosquitto_pub"):
                Path(d, name).write_text("x")
                Path(d, name).chmod(0o600)
            d = Path(d).as_posix()
            cfg = config(mqtt={"config_dir": d, "topic": "fans"}, idrac={**config()["idrac"], "password_file": f"{d}/ipmi"})
            with mock.patch.object(bridge.time, "sleep", side_effect=KeyboardInterrupt), self.assertRaises(KeyboardInterrupt):
                self.main(*args, cfg=cfg)

    def test_loop_is_a_dry_run_by_default(self):
        self.run_fake.ssh = bridge.Result(0, raw(ts=1), "")
        self.run_loop()
        self.assertEqual(self.run_fake.count("ipmitool"), 0)
        self.assertEqual(self.run_fake.published("/state")["failsafe"], "dry_run")

    def test_loop_with_arm_sends_dell_auto(self):
        self.run_fake.ssh = bridge.Result(0, raw(ts=1), "")
        self.run_loop("--arm")
        self.assertEqual(self.run_fake.count("ipmitool"), 1)

    def test_bad_config_exits_2(self):
        self.assertEqual(self.main(cfg={"ssh": {}}), 2)
        self.assertEqual(self.run_fake.calls, [])

    @unittest.skipUnless(os.name == "posix", "POSIX file modes")
    def test_refuses_password_file_others_can_read(self):
        with tempfile.TemporaryDirectory() as d:
            secret = Path(d, "ipmi")
            secret.write_text("x")
            secret.chmod(0o644)
            cfg = config(idrac={**config()["idrac"], "password_file": str(secret)})
            self.assertEqual(self.main("--arm", cfg=cfg), 2)

    def test_example_config_is_valid(self):
        path = Path(bridge.__file__).with_name("config.example.json")
        bridge.check_config(json.loads(path.read_text(encoding="utf-8")))


if __name__ == "__main__":
    unittest.main()
