<?php
if (PHP_SAPI!=='cli' || $argc!==3) exit(1);
require __DIR__.'/storage.php';
try {
    putenv('IFC_STORAGE_TIMEOUT='.($argv[1]==='disks'?42:9));
    $values=match($argv[1]) {
        'nvme'=>ifc_storage_nvme(),
        'controller'=>ifc_storage_perc('controller'),
        'disks'=>ifc_storage_perc('disks'),
    };
    $result=['values'=>$values];
} catch (Throwable $e) { $result=['error'=>$e->getMessage()]; }
file_put_contents($argv[2],json_encode($result,JSON_THROW_ON_ERROR));
