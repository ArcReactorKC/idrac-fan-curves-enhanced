<?php
/* Tests for the storage temperature reader, using fixtures only.  Run: php tests/test_storage.php */
$tmp = sys_get_temp_dir() . '/ifcstorage' . getmypid();
mkdir($tmp, 0755, true);
register_shutdown_function(fn() => exec('rm -rf ' . escapeshellarg($tmp)));
@include __DIR__ . '/../src/usr/local/emhttp/plugins/idrac-fan-curves/include/storage.php';

$fails = 0; $n = 0;
function check($name, $cond) { global $fails, $n; $n++; if (!$cond) { $fails++; echo "FAIL $name\n"; } }

/** Reader result, or "Class: message" when it throws. */
function read_storage(array $config) {
    try { return ifc_storage($config); } catch (Throwable $e) { return get_class($e) . ': ' . $e->getMessage(); }
}
function refused($r, string $why): bool { return is_string($r) && str_starts_with($r, 'RuntimeException: ') && str_contains($r, $why); }

/** Install a fake perccli64 that logs its arguments and answers with these two payloads. */
function perccli($ctl, $disks, string $extra = ''): void {
    global $tmp;
    file_put_contents("$tmp/ctl", is_string($ctl) ? $ctl : json_encode(['Controllers' => $ctl]));
    file_put_contents("$tmp/disks", is_string($disks) ? $disks : json_encode(['Controllers' => $disks]));
    @unlink("$tmp/args");
    file_put_contents("$tmp/perccli64", "#!/bin/sh\necho \"\$*\" >> '$tmp/args'\n$extra\ncase \"\$1\" in */sALL) cat '$tmp/disks';; *) cat '$tmp/ctl';; esac\n");
    chmod("$tmp/perccli64", 0755);
    putenv("IFC_PERCCLI=$tmp/perccli64");
}
function answer(array $data, int $c = 0, string $status = 'Success'): array {
    return ['Command Status' => ['Controller' => $c, 'Status' => $status, 'Description' => 'None'], 'Response Data' => $data];
}
function hw($roc, $ctrl, int $c = 0): array {
    return answer(['HwCfg' => ['ROC temperature(Degree Celsius)' => $roc, 'Ctrl temperature(Degree Celsius)' => $ctrl]], $c);
}
function disk(string $path, $temp): array {
    return ["Drive $path" => [['EID:Slt' => '32:0', 'Intf' => 'SAS']],
            "Drive $path - Detailed Information" => ["Drive $path State" => ['Shield Counter' => 0, 'Drive Temperature' => $temp],
                                                     "Drive $path Device attributes" => ['SN' => 'X']]];
}

// nothing configured: nothing read
putenv('IFC_PERCCLI=/nonexistent'); putenv('IFC_NVME_SYSFS=/nonexistent');
check('both sources default to off', read_storage([]) === []);

// PERC
perccli([hw(58, 51)], [answer(disk('/c0/e32/s0', ' 32C (89.60 F)') + disk('/c0/e32/s11', '43c <109.40F>'))]);
check('controller, ROC and disks by bay', read_storage(['perc' => true]) ===
    ['perc:c0:controller' => 51.0, 'perc:c0:roc' => 58.0, 'sas:c0:e32:s0' => 32.0, 'sas:c0:e32:s11' => 43.0]);
check('read-only perccli commands', @file("$tmp/args", FILE_IGNORE_NEW_LINES) === ['/cALL show all J nolog', '/cALL/eALL/sALL show all J nolog']);

perccli([hw(0, 'N/A')], [answer(disk('/c0/e32/s0', '0C (32.00 F)') + disk('/c0/e32/s1', 'N/A') + disk('/c0/e32/s2', '255C (491.00 F)')
    + ['Drive /c0/e32/s3' => [['EID:Slt' => '32:3']]] + disk('/c0/s4', '30C (86.00 F)'))]);
check('zero, N/A, absurd and missing temps are null', read_storage(['perc' => true]) ===
    ['perc:c0:controller' => null, 'perc:c0:roc' => null, 'sas:c0:e32:s0' => null, 'sas:c0:e32:s1' => null,
     'sas:c0:e32:s2' => null, 'sas:c0:e32:s3' => null, 'sas:c0:s4' => 30.0]);

perccli([answer(['HwCfg' => ['ROC temperature(Degree Celcius)' => '61']]), hw(44, 40, 1)],
    [answer(disk('/c0/e32/s0', '31C')), answer(disk('/c1/e32/s0', '35C'), 1)]);
check('two controllers, old key spelling, absent sensor', read_storage(['perc' => true]) ===
    ['perc:c0:controller' => null, 'perc:c0:roc' => 61.0, 'perc:c1:controller' => 40.0, 'perc:c1:roc' => 44.0,
     'sas:c0:e32:s0' => 31.0, 'sas:c1:e32:s0' => 35.0]);

// PERC failures: never a partial or empty map
$ok = [answer(disk('/c0/e32/s0', '32C'))];
$cfg = ['perc' => true];
putenv('IFC_PERCCLI=/nonexistent/perccli64');
check('perccli missing', refused(read_storage($cfg), 'perccli64 not found'));
perccli([hw(58, 51)], $ok, 'exit 3');
check('perccli exit code', refused(read_storage($cfg), 'exit 3'));
perccli('Segmentation fault', $ok);
check('not JSON', refused(read_storage($cfg), 'unreadable'));
perccli('{"Controllers":[7]}', $ok);
check('JSON of the wrong shape', refused(read_storage($cfg), 'unreadable'));
perccli([], $ok);
check('no controllers', refused(read_storage($cfg), 'no controller'));
perccli([answer(['HwCfg' => []], 0, 'Failure')], $ok);
check('controller query failed', refused(read_storage($cfg), 'failed'));
perccli([hw(58, 51)], [answer([], 0, 'Failure')]);
check('disk query failed', refused(read_storage($cfg), 'failed'));
perccli([hw(58, 51)], [answer([])]);
check('no disks', refused(read_storage($cfg), 'no disks'));
perccli([hw(58, 51), hw(50, 45, 1)], $ok);
check('one controller missing from the disk list', refused(read_storage($cfg), 'no disks'));
perccli([hw(58, 51)], str_replace('"X"', "\"X\xff\"", json_encode(['Controllers' => $ok])));
check('bad bytes in a serial number are tolerated', (read_storage($cfg)['sas:c0:e32:s0'] ?? null) === 32.0);

// a hung or runaway perccli can't stall the daemon
putenv('IFC_STORAGE_TIMEOUT=1');
foreach (['hang' => 'exec sleep 20', 'hang with a child holding the pipe' => 'sleep 20', 'hang after closing stdout' => 'exec >&-; exec sleep 20'] as $what => $sh) {
    perccli([hw(58, 51)], $ok, $sh);
    $t0 = microtime(true);
    $r = read_storage($cfg);
    check($what, refused($r, 'timed out') && microtime(true) - $t0 < 4);
}
perccli([hw(58, 51)], $ok, 'sleep 0.7');
check('timeout covers both queries together', refused(read_storage($cfg), 'timed out'));
putenv('IFC_STORAGE_TIMEOUT');
perccli([hw(58, 51)], $ok, 'exec cat /dev/zero');
check('runaway output', refused(read_storage($cfg), 'too much output'));

// NVMe, laid out like /sys/class/nvme (the hwmon folder has moved between kernel versions)
function nvme(string $name, ?string $serial, array $files = []): void {
    global $tmp;
    @mkdir("$tmp/nvme/$name", 0755, true);
    if ($serial !== null) file_put_contents("$tmp/nvme/$name/serial", $serial);
    foreach ($files as $f => $v) { @mkdir(dirname("$tmp/nvme/$name/$f"), 0755, true); file_put_contents("$tmp/nvme/$name/$f", $v); }
}
$cfg = ['nvme' => true];
check('nvme sysfs missing', refused(read_storage($cfg), 'no NVMe'));
putenv("IFC_NVME_SYSFS=$tmp/nvme");
mkdir("$tmp/nvme");
check('no nvme devices', refused(read_storage($cfg), 'no NVMe'));
nvme('nvme0', "S4EWNX0R123456      \n", ['hwmon3/temp1_input' => "41850\n", 'hwmon3/temp2_input' => "60850\n"]);
nvme('nvme1', "PHLN 1/2:3\n", ['hwmon/hwmon4/temp1_input' => "38000\n"]);
nvme('nvme2', "ZERO\n", ['device/hwmon/hwmon5/temp1_input' => "0\n"]);
nvme('nvme3', "NOSENSOR\n");
nvme('nvme4', "\n", ['hwmon6/temp1_input' => "35000\n"]);
nvme('nvme5', "BOGUS\n", ['hwmon7/temp1_input' => "65261850\n"]);
nvme('nvme6', "COLD\n", ['hwmon8/temp1_input' => "-5000\n"]);
nvme('nvme10', "12345\n", ['device/hwmon/hwmon9/temp1_input' => "44000\n"]);
nvme('nvme-fabrics', "NO\n");
check('nvme by serial, zero/missing/absurd null', read_storage($cfg) === ['nvme:S4EWNX0R123456' => 41.85, 'nvme:PHLN_1_2_3' => 38.0,
    'nvme:ZERO' => null, 'nvme:NOSENSOR' => null, 'nvme:nvme4' => 35.0, 'nvme:BOGUS' => null, 'nvme:COLD' => null, 'nvme:12345' => 44.0]);
perccli([hw(58, 51)], $ok);
$r = read_storage(['perc' => true, 'nvme' => true]);
check('both sources together', is_array($r) && count($r) === 11 && $r['perc:c0:roc'] === 58.0 && $r['nvme:12345'] === 44.0);
define('IFC_RAM',$tmp);
require __DIR__.'/../src/usr/local/emhttp/plugins/idrac-fan-curves/include/cache.php';
perccli([hw(58,51)],$ok,'sleep 1');
$cache=new IfcCache(); $start=microtime(true);
[$values,$health,$blocked]=$cache->tick(['perc'=>true,'nvme'=>true]);
check('does not wait on CLI', $blocked && microtime(true)-$start<0.9);
do {
    usleep(100000);
    [$values,$health,$blocked]=$cache->tick(['perc'=>true,'nvme'=>true]);
} while ($blocked && microtime(true)-$start<8);
check('async workers agree with synchronous reference', !$blocked && $values==$r);
putenv('IFC_PERCCLI=/nonexistent');
check('one source missing fails the whole read', refused(read_storage(['perc' => true, 'nvme' => true]), 'perccli64 not found'));
nvme('nvme11', "12345\n", ['hwmon1/temp1_input' => "50000\n"]);
check('shared serial keeps the hottest', (read_storage($cfg)['nvme:12345'] ?? null) === 50.0);
nvme('nvme12', "12345\n");
check('shared serial with an unreadable device is null', array_key_exists('nvme:12345', (array)($r = read_storage($cfg))) && $r['nvme:12345'] === null);

echo ($fails ? "$fails of $n FAILED\n" : "$n passed\n");
exit($fails ? 1 : 0);