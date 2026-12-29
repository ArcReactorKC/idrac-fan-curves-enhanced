# Optional: independent watchdog and Home Assistant bridge

`idrac_bridge.py` runs on a **different, always-on Linux machine** (a Raspberry Pi, a small VM on another host).
Every 30 seconds it reads the plugin's heartbeat over SSH. It can:

- publish the plugin's state and alarms to Home Assistant over MQTT;
- ask the iDRAC for Dell automatic fan control if the heartbeat is lost, **only when started with `--arm`**.
  Without `--arm` it is a dry run: it logs and publishes what it would have done.

The plugin works without it, and its own watchdog on the server still runs. This one covers the case where the
whole server's software has hung.

> Tested offline with simulated SSH, MQTT and IPMI only. It has not been run against a real iDRAC, so do the
> dry-run and armed tests below before relying on it.

## What it does

| Heartbeat | Status | After `max_age_s` (300 s by default) |
|---|---|---|
| Valid and recent | `ok` | - |
| Valid but too old | `stale` | Alarm and Dell auto straight away |
| File can't be read | `missing` | Alarm and Dell auto once the last good heartbeat is that old |
| SSH fails or times out | `unreachable` | Same |
| Not valid, or dated over 60 s in the future | `invalid` | Same |

If no heartbeat has been seen since the bridge started, the time counts from startup.

Dell auto is sent **once per incident**, and retried at each check if the iDRAC refuses it. A fresh heartbeat ends
the incident. The bridge only ever runs `cat /var/local/idrac-fan-curves/heartbeat.json` on the server and only
ever sends `raw 0x30 0x30 0x01 0x01` to the iDRAC. It never sets a fan speed.

## Setup

You need Python 3.8 or later, the OpenSSH client, `mosquitto_pub` and, for `--arm`, `ipmitool`. On Debian:

```sh
sudo apt install python3 openssh-client mosquitto-clients ipmitool
sudo useradd --system --shell /usr/sbin/nologin idrac-bridge
sudo install -d /opt/idrac-bridge
sudo install -d -o idrac-bridge -m 700 /etc/idrac-bridge /etc/idrac-bridge/mqtt
sudo install -m 644 idrac_bridge.py /opt/idrac-bridge/
sudo install -o idrac-bridge -m 600 config.example.json /etc/idrac-bridge/config.json
```

Edit `/etc/idrac-bridge/config.json`. Leave out the `mqtt` or `idrac` section if you don't want that part.
Unknown settings are refused, and passwords don't belong in this file.

### 1. SSH key, limited to reading the heartbeat

```sh
sudo -u idrac-bridge ssh-keygen -t ed25519 -N '' -f /etc/idrac-bridge/id_ed25519
sudo cat /etc/idrac-bridge/id_ed25519.pub
```

On Unraid, add the public key to root's authorized keys (**Users → root**) as one line with this prefix. It stops
the key being used for anything else:

```
restrict,command="cat /var/local/idrac-fan-curves/heartbeat.json" ssh-ed25519 AAAA... idrac-bridge
```

### 2. Server host key

Host checking is strict: an unknown or changed key is refused, never accepted automatically. Fetch the key:

```sh
ssh-keyscan -t ed25519 unraid.example | sudo -u idrac-bridge tee /etc/idrac-bridge/known_hosts
ssh-keygen -lf /etc/idrac-bridge/known_hosts
```

Compare that fingerprint with the one shown **on the server's own console or web terminal** by
`ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub`. Don't continue if they differ. Use the same host name in
`config.json` as in `ssh-keyscan`; for a port other than 22, add `-p PORT`.

### 3. MQTT login

`mosquitto_pub` reads its options from a file named exactly `mosquitto_pub` in `config_dir`. Create
`/etc/idrac-bridge/mqtt/mosquitto_pub`, one option per line:

```
-h mqtt.example
-u fanbridge
-P your-mqtt-password
```

For TLS, add `-p 8883` and `--cafile /etc/ssl/certs/ca-certificates.crt`. Without TLS the login crosses your
network in plain text.

### 4. iDRAC login (only for `--arm`)

Enable *IPMI over LAN* in the iDRAC and create a separate user for this. Dell's fan command needs the
**Administrator** IPMI privilege. Put only the password in `/etc/idrac-bridge/ipmi-password`. If `ipmitool` can't
agree a cipher with an older iDRAC, add `"cipher_suite": 3` to the `idrac` section.

Then make the files private. The bridge won't start if the MQTT or IPMI password file is readable by others:

```sh
sudo chown -R idrac-bridge: /etc/idrac-bridge
sudo chmod 600 /etc/idrac-bridge/mqtt/mosquitto_pub /etc/idrac-bridge/ipmi-password
```

### 5. Test, then start

```sh
sudo -u idrac-bridge python3 /opt/idrac-bridge/idrac_bridge.py /etc/idrac-bridge/config.json --check
```

`--check` reads the heartbeat once, prints it and changes nothing. It should say `"status": "ok"`. Then:

```sh
sudo cp idrac-bridge.service /etc/systemd/system/
sudo systemctl enable --now idrac-bridge
journalctl -u idrac-bridge -f
```

**Dry-run test:** stop the bridge's access, for example by removing its key on Unraid. After `max_age_s` the log
should say `dry run: would set Dell automatic fan control`. Put the key back and check that it returns to `ok`.

**Arming:** add `--arm` to the `ExecStart` line, then run `sudo systemctl daemon-reload` and
`sudo systemctl restart idrac-bridge`. Repeat the test while watching the server's fans and temperatures. The log
should say `Dell automatic fan control set`.

## Home Assistant

Two topics are published at every check, under the configured `topic`:

- `idrac-fan-curves/state`: `status`, `reason`, `heartbeat_age_s`, `armed`, `failsafe` (`none`, `dry_run`, `sent` or
  `failed`) and `heartbeat` (the plugin's data, or `null` unless the status is `ok`).
- `idrac-fan-curves/alarm`: `active` and `message`. Active for a lost heartbeat or an alarm from the plugin itself.

Messages aren't retained. `expire_after` turns the entities *unavailable* if the bridge itself stops, and the
second automation reports that. Add to `configuration.yaml`:

```yaml
mqtt:
  binary_sensor:
    - name: "Server fan alarm"
      unique_id: idrac_fan_curves_alarm
      device_class: problem
      state_topic: "idrac-fan-curves/alarm"
      value_template: "{{ 'ON' if value_json.active else 'OFF' }}"
      json_attributes_topic: "idrac-fan-curves/alarm"
      expire_after: 180
  sensor:
    - name: "Server fan bridge"
      unique_id: idrac_fan_curves_status
      state_topic: "idrac-fan-curves/state"
      value_template: "{{ value_json.status }}"
      json_attributes_topic: "idrac-fan-curves/state"
      expire_after: 180
    - name: "Server fan command"
      unique_id: idrac_fan_curves_command
      state_topic: "idrac-fan-curves/state"
      value_template: "{{ value_json.heartbeat.command_pct if value_json.heartbeat else none }}"
      unit_of_measurement: "%"
      state_class: measurement
      expire_after: 180

automation:
  - id: idrac_fan_curves_alarm
    alias: "Server fan alarm"
    triggers:
      - trigger: state
        entity_id: binary_sensor.server_fan_alarm
        to: "on"
    actions:
      - action: persistent_notification.create
        data:
          title: "Server fan alarm"
          message: "{{ state_attr('binary_sensor.server_fan_alarm', 'message') }}"
  - id: idrac_fan_curves_bridge_silent
    alias: "Server fan bridge silent"
    triggers:
      - trigger: state
        entity_id: binary_sensor.server_fan_alarm
        to: "unavailable"
        for: "00:05:00"
    actions:
      - action: persistent_notification.create
        data:
          title: "Server fan bridge silent"
          message: "No update from the fan watchdog. It may not be protecting the server."
```

If you already have `mqtt:` or `automation:` sections, merge these into them. If your entity IDs differ, change
them in the automations. Swap `persistent_notification.create` for your phone's notify action to get an alert.
Keep `expire_after` at several times `poll_s`. Temperatures and fan speeds are in the bridge sensor's
`heartbeat` attribute.

## Limits

- **Not a thermal protection device.** It needs its own machine, the network, the iDRAC and IPMI over LAN all to work.
  If the network between them fails, it can't change the fans.
- **It doesn't judge temperatures.** It reacts to a lost heartbeat. Plugin alarms are passed on, and don't trigger
  Dell auto here.
- **It can't tell a stopped server from a broken network.** Rebooting, stopping the plugin or losing SSH for longer
  than `max_age_s` all count as a lost heartbeat. If the plugin is in fact still running, it takes control back
  the next time it re-sends its speed.
- **It also acts if the plugin was only monitoring.** The heartbeat's `monitor` flag is published but doesn't stop
  Dell auto. Don't arm the bridge if another program controls the fans.
- **"Sent" means the iDRAC accepted the command**, not that fan speeds were checked. iDRAC 9 firmware 3.34.34.34 and
  later rejects Dell's fan commands.
- **Clocks matter.** Both machines need NTP. A wrong clock looks like a stale or future heartbeat.
- **Set `max_age_s` above six times the plugin's check interval**, and leave time for the plugin's own watchdog (about
  4 minutes) to act first. The default suits intervals up to 40 seconds.
- The iDRAC user name is visible in the process list while `ipmitool` runs; it has no other way to take one.
  Passwords are never on a command line.
- The bridge is for Linux. On Windows `mosquitto_pub` ignores `config_dir`, and file permissions aren't checked.

## Tests

`python3 tests/test_bridge.py` from the repository root. They need no network, server or broker.
