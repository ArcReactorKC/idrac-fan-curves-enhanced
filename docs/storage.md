# Storage temperatures

`include/storage.php` provides `ifc_storage(array $config): array`, which returns `[ID => °C as float, or null]`.
It only reads temperatures; it never changes a controller or drive setting.

| Config key | Default | Source |
|---|---|---|
| `perc` | `false` | PERC controllers and the disks behind them, through `perccli64` |
| `nvme` | `false` | NVMe drives, through `/sys/class/nvme` |

```php
ifc_storage(['perc' => true, 'nvme' => true]);
// ['perc:c0:controller' => 51.0, 'perc:c0:roc' => 58.0, 'sas:c0:e32:s0' => 32.0,
//  'sas:c0:e32:s1' => null, 'nvme:S4EWNX0R123456' => 41.85]
```

## IDs

| Sample ID | Meaning |
|---|---|
| `perc:c0:controller` | Controller 0, controller sensor |
| `perc:c0:roc` | Controller 0, RAID-on-chip (ROC) sensor |
| `sas:c0:e32:s4` | Controller 0, enclosure 32, bay (slot) 4. SATA disks behind the PERC use the same form |
| `sas:c0:s4` | Same, for a disk perccli lists without an enclosure |
| `nvme:S4EWNX0R123456` | NVMe drive by serial number; characters outside `A-Z a-z 0-9 . _ -` become `_` |
| `nvme:nvme0` | NVMe drive with no serial number. This name can change between boots |

A `sas:` ID belongs to the bay, so it stays the same when the disk is replaced. An `nvme:` ID follows the drive.
If two NVMe devices share a serial, the ID gets the hotter reading, or `null` if either can't be read.

## No reading or failure

`null` means the item exists but has no valid temperature: zero, negative, above 150 °C, `N/A` or missing.
Both `perc:` IDs are always returned, so a controller without one of the sensors always shows `null` for it.
Treat `null` as unknown, never as cool.

`RuntimeException` means a switched-on source could not be read. Nothing partial is returned, even if the other source worked:

- `perccli64` is missing, can't be run, exits with an error, times out or sends more than 16 MB
- its answer isn't usable JSON, reports a failure, or lists no controller
- a controller has no disks listed (an empty PERC therefore fails)
- there are no NVMe devices

The reader keeps no history, so a disk that vanishes from the list simply loses its ID. Callers need to watch for that.

## How it reads

- Commands: `perccli64 /cALL show all J nolog` and `perccli64 /cALL/eALL/sALL show all J nolog`. They run directly
  without a shell, and no setting is passed to them.
- Both share one 20-second limit, after which perccli is killed. If it is stuck in the driver and can't be killed,
  later reads in the same process fail at once instead of starting more copies.
- `perccli64` is looked for in `/usr/local/sbin`, `/usr/local/bin`, `/usr/sbin`, `/usr/bin` and `/opt/MegaRAID/perccli`.
- NVMe uses the drive's composite temperature (`temp1_input`). The time limit does not cover these sysfs reads.

For testing, `IFC_PERCCLI` (program path), `IFC_NVME_SYSFS` (folder) and `IFC_STORAGE_TIMEOUT` (seconds) override the defaults.

## Tests

`php tests/test_storage.php` uses a fake `perccli64` and a fake sysfs folder. The fixtures follow published perccli/storcli
output. The reader has not been run against a real PERC or NVMe drive.
