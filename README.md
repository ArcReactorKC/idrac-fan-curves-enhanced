# iDRAC Fan Curves Enhanced · Unraid

Experimental, monitor-first adaptation of [bentanvil/iDRAC-Fan-Curves](https://github.com/bentanvil/iDRAC-Fan-Curves/tree/dea2a681a248086bcdaaca55de29e6fb3bfc653a), based on 2026.12.02. Original MIT license and credit retained. Not affiliated with Dell or Unraid. **Not validated on live hardware.**

This fork keeps the upstream dashboard and curve editor. The daemon starts with Dell in control unless a separate, local hardware policy explicitly arms it. Monitoring can issue an automatic-control command; it is not a passive bus sniffer. Do not combine with another fan controller. The plugin ID and configuration paths are shared with upstream: do not co-install or upgrade over an existing installation. Back up settings first. The [upstream notes](docs/upstream.md) are historical, not commissioning instructions.

## What changes

- Maximum demand across enabled CPU, GPU, inlet and exhaust curves and configured storage curves. CPU is mandatory when armed. Raw upward demand overrides smoothing and ramp limits; downward hold remains. Minimum command 30%, **not** a guarantee of adequate cooling. Maximum must be 100%, polling interval at most 10 s. Fixed output, automated calibration and changes to the PCIe cooling response are blocked in the daemon.
- Optional [PERC, drive and NVMe inputs](docs/storage.md). Each included device needs its own curve, so the hottest disk wins for identical disk curves. No proprietary controller utilities shipped.
- Per-fan minimum acceptable RPM versus command, after a settling period. A missing or stopped expected fan trips immediately. No assumption of a linear duty/RPM relationship. This is a lower-bound alarm, not closed-loop speed regulation.
- Sensor, actuator and inventory faults request Dell control and latch for the daemon lifetime. Inspect the alarm, fix the issue, disarm and restart. Watchdog restarts clear process state. CPU thermal trips retain upstream hysteresis. Neither a local daemon nor cron can guarantee handoff during a kernel hang, power loss or failed IPMI link.
- [Independent watchdog and Home Assistant bridge](extras/README.md). The daemon writes `/var/local/idrac-fan-curves/heartbeat.json` locally. No external services are contacted by default.

## Storage telemetry (2026.12.29.01)

The daemon launches separate CLI workers for NVMe (15 s), controller (30 s) and disk inventory (60 s); actual starts are quantized to the control loop. The disk job also queries the controller list. A failed query retains the last complete sample and holds at least 40% or the prior command, whichever is higher, while armed. At twice the sampling interval, or without an initial reading, the controller requests Dell auto. After a stale trip it requires two consecutive fresh samples from the affected provider. Invalid individual readings, fan faults and missing configured devices still latch. Check `storage_health` in the heartbeat for ages and errors. A slow cold start may leave Dell auto active until data arrives.

## Commissioning

Use the fork's `idrac-fan-curves.plg` only on a test host first. Prefer local IPMI. For remote access use ipmitool, not FreeIPMI; restrict access to settings and the management LAN. Check actual fan RPM and Dell control with an independent management session before and after every change.

The hardware policy is `/boot/config/plugins/idrac-fan-curves/guard.json`. Without it the daemon stays in monitor mode. Start with `{"armed":false,"perc":false,"nvme":false}`. Enable only installed sensor providers; inspect the heartbeat to identify the exact device keys. Replace the example below with values validated on your machine. Write changes by atomic rename, not in-place. Do not arm on the basis of these example numbers.

```json
{
  "armed": false,
  "cpu_count": 2,
  "fans": ["Fan1", "Fan2", "Fan3", "Fan4", "Fan5", "Fan6"],
  "rpm_floor": [[30, 3500], [50, 6000], [100, 12000]],
  "perc": false, "nvme": false,
  "storage": {}, "exclude": []
}
```

`rpm_floor` maps percent to a measured conservative lower RPM bound. `storage` maps each exact device key to ascending integer `[temperature °C, demand %]` points, e.g. `[[25,30],[45,60],[55,100]]`. `exclude` is an exact list of storage keys only. Exclusion removes that device's protection; verify bay identity after changes. A missing configured sensor or unconfigured discovered device blocks manual operation. Disabled providers cannot protect hardware. Do not omit critical devices. The dashboard's raw demand is a proposal, not feedback.

Validate all thermal sources, missing sensors, fan loss, IPMI failure, controller restart, and independent recovery on a test rig. Keep Dell control if any test fails. To roll back, select Dell auto, disarm, verify automatic control externally, then stop/remove the plugin. Avoid switching management targets while active.

## Development

Linux, PHP CLI, Python 3 and GNU tar/xz. Run `php tests/test_engine.php`, `php tests/test_guard.php`, `php tests/test_storage.php`, `python3 tests/simulate.py` and `python3 -m unittest discover -s tests`. Build with `bash build.sh YYYY.MM.DD`. Simulator tests never access real IPMI hardware.