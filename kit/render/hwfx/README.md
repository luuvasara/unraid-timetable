# unraid-hardware-fixtures

Storage hardware of Unraid (and other Linux) hosts as test fixtures. Each host is the sysfs tree of its drives and controllers, the output of `lsblk`, `blkid`, `lspci` and `smartctl`, and Unraid's state files, with a manifest. The loader builds a directory that looks like the host's `/`, so code that takes a root prefix can be tested against hardware nobody has on their desk.

Written: 2026-12-05.

## Format

One directory per host under `hosts/<id>/`. Each file keeps the format of the tool that made it, so people who know the tool can read it, and a capture on a real server gives the same files.

| File | What | Format |
|---|---|---|
| `manifest.json` | id, description, `source` (`example` or `captured`), OS and tool versions, what was anonymised, the file list with the command behind each file, free-form `labels` (for example the bay of a drive) | this repository, `format_version` 1 |
| `sysfs.umockdev` | every block device with all its parents (PCI bridges and functions, ata ports and links, SCSI hosts, targets and devices, NVMe controllers), and DMI | the text format of [umockdev](https://github.com/martinpitt/umockdev) |
| `lsblk.json` | `lsblk --json --output-all --bytes` | util-linux |
| `blkid.export` | `blkid -p -o export` of the drives and partitions | util-linux |
| `lspci.txt` | `lspci -nn -vmm -D` (captured hosts) | pciutils |
| `smartctl/<dev>.json` | `smartctl --json=o -x -n standby` (captured hosts, optional) | smartmontools |
| `unraid/...` | `/var/local/emhttp/disks.ini`, `devs.ini` and `smart/<slot>` | Unraid |
| `cmd/...` | other command output a consumer reads (`btrfs filesystem show`, `zpool status -P`) | the tool's text |

The lines of `sysfs.umockdev`:

| Line | Meaning |
|---|---|
| `P: /devices/...` | the device path under `/sys`; starts a record |
| `E: KEY=value` | a property; `ID_...` properties are udev's and go into udev's database, the others into `uevent` |
| `A: name=value` | a text attribute, with `\\` and `\n` escaped |
| `H: name=hex` | a binary attribute, written byte for byte (for example `vpd_pg80`) |
| `L: name=target` | a symlink in the device directory (`driver`, `device`, `holders/dm-0`) |
| `N: name` | the device node under `/dev` |
| `S: link` | a symlink to the node under `/dev` (`disk/by-id/...`) |

## Hosts

| Host | What it shows |
|---|---|
| `unraid-16bay-sata-jbod` | a 16-bay SATA JBOD behind a PCIe switch card with four 4-port AHCI controllers, 12 drives, four empty bays, and a second AHCI card that is not part of the JBOD; `labels` give each drive's bay |
| `unraid-sata-hba-nvme` | chipset SATA, an encrypted SAS disk behind a SAS HBA, a btrfs pool of two NVMe drives, an unassigned NVMe drive, a zfs mirror, the USB flash drive |
| `unraid-as6706t` | an Asustor AS6706T: six bays on an ASM1166, two NVMe drives |
| `unraid-nvme-mini` | a small box with two NVMe drives and no SATA |

All four are example data, written by `tools/examples/<host>.php`; no server was captured for them. Their serials, UUIDs and WWNs are invented.

## Use

```php
require 'lib/hwfx.php';
$m = hwfx_load('hosts/unraid-16bay-sata-jbod', $root);
$lsblk = hwfx_json('hosts/unraid-16bay-sata-jbod', 'lsblk');
```

`hwfx_load` builds `sys/` and `dev/` under `$root` (with the `/sys/block`, `/sys/class` and `/sys/bus` links), udev's database under `run/udev/data/`, and every file whose manifest entry has a `mount` path. It needs PHP 7.2 or later. A host is untrusted input: a path with a `..` segment, an absolute link target or a write through a symlink throws before anything is written.

To carry a copy in another repository, `tools/vendor.sh DEST HOST...` copies the loader and the named hosts from the last commit, with `HWFX-VERSION` and a `HWFX-SHA256SUMS` hash list; `tools/vendor-check.sh DEST` in the consumer's tests reports a changed or added file.

## Add a host

Run the capture on the server, as root:

```bash
php tools/capture.php /tmp/my-host --id my-host --smart
```

It reads, and writes only the new directory: every block device with its parents, every storage controller, the ports of each AHCI controller, DMI, `lsblk`, `lspci`, and Unraid's `disks.ini`, `devs.ini` and `smart/`. `--smart` adds `smartctl -n standby` per drive, so a drive in standby is skipped, not woken. `--probe` adds `blkid -p`, which reads every drive; leave it out on a server whose drives are spun down.

What it anonymises, in every file and in every form a value is printed in (raw, udev `\xNN`, blkid escapes, JSON, hex):

- drive serials: sysfs `serial`, `vpd_pg80`, udev, `lsblk`, `smartctl` and the ids in Unraid's files;
- WWNs, SAS addresses and NVMe EUI-64/NGUID values;
- file system, partition and partition table UUIDs, labels and partition names;
- the host name (Unraid's default name `Tower` stays);
- MAC addresses, which become `02:00:00:00:00:00`, and IPv4 addresses, which become `192.0.2.1`.

DMI serials, the DMI UUID and asset tags are not read at all.

What it refuses: after the replacement it searches every file again for each value it collected. If one is left, it writes nothing and exits with code 3. It also stops when the output directory already exists.

Then read the result before you share it. Model names, sizes, the PCI tree and the BIOS version stay, and together they can still point to one machine. Fill in `description` in `manifest.json`, move the directory to `hosts/<id>/`, run `tests/run.sh`, and open a pull request.

## Tests

`tests/run.sh` runs everything: PHP lint, the manifests, the example hosts against their generators, a load-and-capture round trip, the loader against hostile hosts, and the anonymisation. The round trip, the vendoring check and the anonymisation tests each include a control run that must fail.

## Licence

CC0-1.0, see [LICENSE](LICENSE).
