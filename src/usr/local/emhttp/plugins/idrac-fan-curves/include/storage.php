<?php
/*
 * iDRAC Fan Curves for Unraid - storage temperatures (PERC controller, disks behind it, NVMe).
 * See docs/storage.md for the IDs and failure rules.
 */

const IFC_STORAGE_TIMEOUT_S = 20;                    // for one whole read, both perccli queries together
const IFC_STORAGE_MAX_OUTPUT = 16 * 1024 * 1024;
const IFC_PERCCLI_PATHS = ['/usr/local/sbin/perccli64', '/usr/local/bin/perccli64', '/usr/sbin/perccli64', '/usr/bin/perccli64',
                           '/opt/MegaRAID/perccli/perccli64'];

/** Temperature in C as a float, or null when it is zero, missing or not believable. */
function ifc_storage_temp($v): ?float
{
    if (!is_int($v) && !is_float($v) && !is_string($v)) return null;
    if (!preg_match('/^\s*(\d+(?:\.\d+)?)\s*(?:c\b|$)/i', (string)$v, $m)) return null;     // 41, "41", " 32C (89.60 F)"
    $t = (float)$m[1];
    return $t > 0 && $t <= 150 ? $t : null;
}

/**
 * Run a program directly (no shell) and return its output. Throws if it fails or is still going at $deadline
 * (hrtime seconds).
 */
function ifc_storage_run(array $argv, float $deadline): string
{
    static $stuck = [];      // killed but not gone: in an uninterruptible driver call, where even SIGKILL has to wait
    $name = basename($argv[0]);
    $stuck = array_filter($stuck, fn($p) => proc_get_status($p)['running']);
    if ($stuck) throw new RuntimeException("$name is still stuck from an earlier read");

    $p = @proc_open($argv, [['file', '/dev/null', 'r'], ['pipe', 'w'], ['file', '/dev/null', 'w']], $pipes, '/');
    if (!is_resource($p)) throw new RuntimeException("could not run $name");
    stream_set_blocking($pipes[1], false);
    $out = '';
    $error = null;
    while (true) {
        $chunk = (string)fread($pipes[1], 65536);
        $out .= $chunk;
        if (strlen($out) > IFC_STORAGE_MAX_OUTPUT) { $error = "$name sent too much output"; break; }
        if (hrtime(true) / 1e9 >= $deadline) { $error = "$name timed out"; break; }
        if ($chunk !== '') continue;
        if (feof($pipes[1])) {
            $st = proc_get_status($p);
            if (!$st['running']) break;
        }
        usleep(10000);
    }
    fclose($pipes[1]);
    if ($error !== null) {
        proc_terminate($p, 9);
        for ($i = 0; $i < 50 && proc_get_status($p)['running']; $i++) usleep(10000);
        if (proc_get_status($p)['running']) $stuck[] = $p;      // keep the handle: closing it would block until it exits
        else proc_close($p);
        throw new RuntimeException($error);
    }
    proc_close($p);
    if ($st['signaled']) throw new RuntimeException("$name was killed by signal {$st['termsig']}");
    if ($st['exitcode'] !== 0) throw new RuntimeException("$name exit {$st['exitcode']}");
    return $out;
}

function ifc_storage_perccli_path(): string
{
    $set = getenv('IFC_PERCCLI');
    foreach ($set ? [$set] : IFC_PERCCLI_PATHS as $f) if (is_file($f) && is_executable($f)) return $f;
    throw new RuntimeException('perccli64 not found');
}

/** Run a perccli query and return [controller number => response data]. */
function ifc_storage_perccli(string $bin, string $target, float $deadline): array
{
    $d = json_decode(ifc_storage_run([$bin, $target, 'show', 'all', 'J', 'nolog'], $deadline), true, 512, JSON_INVALID_UTF8_SUBSTITUTE);
    if (!is_array($d['Controllers'] ?? null)) throw new RuntimeException("perccli $target: unreadable answer");
    $out = [];
    foreach ($d['Controllers'] as $c) {
        $st = $c['Command Status'] ?? null;
        if (!is_array($st)) throw new RuntimeException("perccli $target: unreadable answer");
        if (($st['Status'] ?? '') !== 'Success') throw new RuntimeException("perccli $target failed");
        if (!is_int($st['Controller'] ?? null) || !is_array($c['Response Data'] ?? null)) throw new RuntimeException("perccli $target: unreadable answer");
        $out[$st['Controller']] = $c['Response Data'];
    }
    if (!$out) throw new RuntimeException("perccli $target: no controller found");
    return $out;
}

function ifc_storage_perc(string $part='all'): array
{
    $bin = ifc_storage_perccli_path();
    $deadline = hrtime(true) / 1e9 + ((float)getenv('IFC_STORAGE_TIMEOUT') ?: IFC_STORAGE_TIMEOUT_S);
    $controllers = ifc_storage_perccli($bin, '/cALL', $deadline);
    $disks = $part==='controller'?[]:ifc_storage_perccli($bin, '/cALL/eALL/sALL', $deadline);
    $out = [];
    foreach ($controllers as $c => $data) {
        $out += ["perc:c$c:controller" => null, "perc:c$c:roc" => null];
        foreach ((array)($data['HwCfg'] ?? []) as $k => $v) {
            if (preg_match('/^(roc|ctrl|controller) temperature\s*\(/i', $k, $m)) {
                $out["perc:c$c:" . (strtolower($m[1]) === 'roc' ? 'roc' : 'controller')] = ifc_storage_temp($v);
            }
        }
    }
    if ($part==='controller') return $out;
    if ($part==='disks') $out=[];
    foreach ($controllers as $c => $_) {
        $found = false;
        foreach ($disks[$c] ?? [] as $k => $v) {
            if (!preg_match('#^Drive /(c\d+(?:/e\d+)?/s\d+)( - Detailed Information)?$#', $k, $m)) continue;
            $found = true;
            $id = 'sas:' . str_replace('/', ':', $m[1]);
            $out[$id] ??= null;                      // listed without details: known, but no reading
            if (isset($m[2])) $out[$id] = ifc_storage_temp($v["Drive /$m[1] State"]['Drive Temperature'] ?? null);
        }
        if (!$found) throw new RuntimeException("perccli: no disks reported for controller $c");
    }
    return $out;
}

/** NVMe composite temperatures from sysfs, keyed by serial number because nvme0, nvme1... can swap between boots. */
function ifc_storage_nvme(): array
{
    $root = getenv('IFC_NVME_SYSFS') ?: '/sys/class/nvme';
    $devices = array_filter(glob("$root/nvme*") ?: [], fn($d) => preg_match('/^nvme\d+$/', basename($d)));
    if (!$devices) throw new RuntimeException("no NVMe devices found in $root");
    natsort($devices);
    $out = [];
    foreach ($devices as $d) {
        $temp = null;
        foreach (['hwmon*', 'hwmon/hwmon*', 'device/hwmon/hwmon*'] as $where) {      // moved between kernel versions
            $f = glob("$d/$where/temp1_input");
            if (!$f) continue;
            $raw = trim((string)@file_get_contents($f[0]));                          // thousandths of a degree
            if (is_numeric($raw)) $temp = ifc_storage_temp((float)$raw / 1000);
            break;
        }
        $serial = preg_replace('/[^A-Za-z0-9._-]+/', '_', trim((string)@file_get_contents("$d/serial")));
        $id = 'nvme:' . ($serial !== '' ? $serial : basename($d));
        // two devices with one serial: hottest wins, but an unreadable one isn't hidden
        if (array_key_exists($id, $out)) $temp = $temp === null || $out[$id] === null ? null : max($temp, $out[$id]);
        $out[$id] = $temp;
    }
    return $out;
}

/**
 * Temperatures of the switched-on sources: ['perc:c0:roc' => 58.0, 'sas:c0:e32:s0' => null, ...].
 * null = known but no valid reading. Throws RuntimeException if a switched-on source can't be read at all.
 */
function ifc_storage(array $config): array
{
    $out = [];
    if (!empty($config['perc'])) $out += ifc_storage_perc();
    if (!empty($config['nvme'])) $out += ifc_storage_nvme();
    return $out;
}