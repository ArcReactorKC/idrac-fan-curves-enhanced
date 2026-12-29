"""Exercise the packaged daemon without an IPMI device or server credentials."""
import json, os, pathlib, subprocess, tempfile, time

script = 'src/usr/local/emhttp/plugins/idrac-fan-curves/scripts/idracfand'
with tempfile.TemporaryDirectory() as folder:
    d = pathlib.Path(folder)
    env = dict(os.environ, IFC_SIM='1', IFC_BOOT=folder, IFC_RAM=folder,
               IFC_PIDFILE=str(d/'pid'), IFC_LOGFILE=str(d/'log'))
    for armed in [False, True]:
        (d/'guard.json').write_text(json.dumps(dict(armed=armed, cpu_count=2,
            fans=['Fan'+str(i) for i in range(1,7)], rpm_floor=[[30,1000],[100,5000]])))
        hb=d/'heartbeat.json'
        hb.unlink(missing_ok=True)
        p=subprocess.Popen(['php',script],env=env)
        try:
            for _ in range(50):
                if hb.exists() or p.poll() is not None: break
                time.sleep(.1)
            data=json.loads(hb.read_text())
            assert data['alarm'] is None and len(data['rpm'])==6, data
            assert data['monitor'] is not armed
            assert (data['command_pct']>=30 if armed else data['command_pct'] is None)
            print('Simulated controller OK:',data['mode'],data['command_pct'])
        finally:
            (d/'stop').touch()
            try: p.wait(timeout=5)
            except subprocess.TimeoutExpired: p.kill();p.wait();raise
        assert p.returncode==0
