# unraid-hardware-fixtures

Storage hardware of Unraid (and other Linux) hosts as test fixtures: the sysfs tree of every drive and its controllers, the output of `lsblk`, `blkid`, `smartctl`, `lspci`, and Unraid's own state files, each with a small manifest. A loader builds a directory that looks like the host's `/` (`sys/`, `dev/`, `var/local/emhttp/`), so code that takes a root prefix can be tested against hosts nobody has on their desk.

Written: 2026-12-05.

## Why this format

Each file is the output of a tool in the tool's own format, so a host can be captured on a real server, read by people who know the tools, and replaced piece by piece when a tool changes.

| File | What | Format |
|---|---|---|
| `manifest.json` | id, description, source (`example` or `captured`), OS and tool versions, what was anonymised, the file list with the command that made each file, free-form `labels` (for example the bay a drive sits in) | this repository, `format_version` 1 |
| `sysfs.umockdev` | every block device with all its parents (PCI bridges and functions, ata ports and links, SCSI hosts, targets and devices, NVMe controllers), DMI | the text format of [umockdev](https://github.com/martinpitt/umockdev)'s `umockdev-record` |
| `lsblk.json` | `lsblk --json --output-all --bytes` | util-linux |
| `blkid.export` | `blkid -p -o export <nodes>` | util-linux |
| `lspci.txt` | `lspci -nn -vmm -D` (captured hosts) | pciutils |
| `smartctl/<dev>.json` | `smartctl --json=o -x -n standby` (captured hosts, optional) | smartmontools JSON, `json_format_version` 1.0 |
| `unraid/...` | `/var/local/emhttp/disks.ini`, `devs.ini`, `smart/<slot>` as Unraid writes them | Unraid |
| `cmd/...` | other command output a consumer reads (`btrfs filesystem show`, `zpool status -P`) | the tool's text |

Why umockdev for sysfs: it is the established text format for recording a part of sysfs with its parents, and other projects keep test recordings in it (for example USBGuard, GNOME gvfs and Canonical's Mir have `.umockdev` files in their test trees). Its parser documents the lines: "Each paragraph defines one device. A line starts with a type tag (like 'E'), followed by a colon, followed by either a value or a "key=value" assignment" (`src/umockdev.vala`). The lines used here:

| Line | Meaning |
|---|---|
| `P: /devices/...` | device path under `/sys`, starts a record |
| `E: KEY=value` | udev property; `SUBSYSTEM` decides where the loader links the device (`/sys/block`, `/sys/bus/<bus>/devices`, `/sys/class/<class>`) |
| `A: name=value` | text attribute (also in subdirectories, `queue/rotational`), `\\` and `\n` escaped |
| `H: name=hex` | binary attribute |
| `L: name=target` | symlink in the device directory (`driver`, `device`, `holders/dm-0`) |
| `N: name` | device node under `/dev` |
| `S: link` | symlink to the node under `/dev` (`disk/by-id/...`) |

Why not the alternatives: an Unraid diagnostics zip has `lspci -knn`, `lsscsi`, `vars.txt` and the SMART reports, but no sysfs tree, no `lsblk` and no PCIe link state (diagnostics script, `emhttp/plugins/dynamix/scripts/diagnostics` in unraid/webgui). A [hw-probe](https://github.com/linuxhw/hw-probe) probe is a bundle of text logs without the device tree, and its serials are replaced by hashes; it is a good source of real-world samples, not a replayable host. `udevadm info --export-db` has the properties but not the attributes. umockdev-record itself needs `udevadm` and is not shipped on Unraid, so `tools/capture.php` writes the same text format with PHP, which every Unraid release has.

## Hosts

| Host | What it shows |
|---|---|
| `unraid-16bay-sata-jbod` | a 16-bay SATA JBOD behind a PCIe switch card with four 4-port AHCI controllers (the QNAP QXP-1600eS + TL-D1600S type: ASM2824 switch, four ASM1164), 12 drives of 0.5 to 8 TB, MBR and GPT Unraid partitions, a cleared disk, four empty bays, a second ASM1164 card that is not part of the JBOD; `labels` give each drive's bay |
| `unraid-sata-hba-nvme` | parity and data on chipset SATA, an encrypted SAS data disk behind a SAS3008 HBA, a btrfs pool of two NVMe drives named "nvme", an unassigned NVMe drive whose controller name equals a slot name, a zfs mirror, the USB flash drive, md/dm/loop devices |
| `unraid-as6706t` | an Asustor AS6706T: board DMI, six bays on an ASM1166, two NVMe drives as pool cache/cache2 |
| `unraid-nvme-mini` | an Intel N100-class box with two NVMe drives on CPU root ports at Gen3 x1/x2, no SATA, no array |

All four are **example data**, written by `tools/examples/<host>.php` (run them to rebuild a host; `tests/run.sh` checks the committed files are exactly what the generators write). They follow the layout the kernel uses, but no server was captured for them:

- Drive models are current models from the vendors' datasheets (WD Red Plus WD20EFPX/WD40EFPX/WD80EFPX, Seagate IronWolf ST4000VN006, Toshiba N300 HDWG760/HDWG780 and MG10ACA20TE, Seagate Exos X18 SAS ST18000NM004J, Crucial MX500 CT500MX500SSD1, WD Red SA500 WDS500G1R0A, Samsung 870 EVO, WD_BLACK SN850X, Crucial P3 Plus CT4000P3PSSD8); the factory suffix a hard drive appends to its ATA model is left out. The AS6706T's drives are older example models.
- Sizes follow the IDEMA LBA formula: `97696368 + 1953504 x (GB - 50)` sectors of 512 bytes (Seagate product manuals quote it as "User-addressable LBA count").
- PCI ids are from pci.ids (for example `1000:0097` SAS3008 with subsystem `1000:30e0` SAS9300-8i, `1b21:1164` ASM1164, `1b21:2824` ASM2824, `8086:a70d` Raptor Lake PEG port, `8086:54b8` Alder Lake-N root port, `15b7:5030` SN850X, `c0a9:5421` P3 Plus). Where no verified id was at hand, the device is left out rather than given a made-up id (the chipset root ports of `unraid-sata-hba-nvme`).
- Serials, UUIDs and WWNs are invented; BIOS versions and dates are example values.

## Use

```php
require 'lib/hwfx.php';
$m = hwfx_load('hosts/unraid-16bay-sata-jbod', $root);                         // sys/, dev/ and every file with a "mount"
$m = hwfx_load('hosts/unraid-16bay-sata-jbod', $root, ['layers' => ['hardware']]);   // sys/ and dev/ only
$lsblk = hwfx_json('hosts/unraid-16bay-sata-jbod', 'lsblk');                   // a file by its kind
$blkid = hwfx_blkid('hosts/unraid-16bay-sata-jbod');                           // [node => [KEY => value]]
```

The loader needs PHP 7.2 or later (the PHP of Unraid 6.7) and treats a host as untrusted input, since hosts come from contributors: every path in the manifest and the umockdev file must be relative (a `mount` absolute below the root) without `.` or `..` segments, `SUBSYSTEM` is a single name, link targets are relative (`../` segments, then plain names) and must resolve inside the root, and nothing is written, created or linked through a symlink or outside `realpath($root)`. Anything else throws before it is written (`tests/hostile-test.php` has a case for each). Device nodes are empty files; `/sys/block`, `/sys/class/*` and `/sys/bus/*/devices` links and each device's `subsystem` link are made the way the kernel lays them out.

To carry a copy in another repository (so it builds and tests by itself): `tools/vendor.sh DEST HOST...` copies the loader, `tools/vendor-check.sh` and the named hosts from the last commit (it refuses while they have uncommitted changes), and records the commit in `DEST/HWFX-VERSION` and the sha256 of each file in `DEST/HWFX-SHA256SUMS`. `DEST/tools/vendor-check.sh DEST [UPSTREAM-REPO]` in the consumer's tests finds a changed or added file, and with the upstream repository at hand compares each file with that commit, so the copy cannot drift from upstream.

## Add a host

1. On the server, as root (`smartctl` needs it; nothing is written outside OUT-DIR):

   ```bash
   php tools/capture.php /tmp/myhost --id my-host --smart
   ```

   It records every block device with its parents and every storage controller (PCI class 01), the ports of each AHCI controller, DMI, `lsblk`, `lspci`, and Unraid's `disks.ini`, `devs.ini` and `smart/`. `--smart` adds `smartctl --json=o -x -n standby` per drive; a drive in standby is skipped, never woken. `--probe` adds `blkid -p`, which reads every device and so spins up sleeping drives; leave it out on a server in use.
2. Anonymisation is built in and fails closed. Every identifier is collected from every source: sysfs (`serial`, and `wwid`, `wwn`, `sas_address`, `nguid`, `eui`, `uuid`, `hostid`, `hostnqn`, `subsysnqn`, which are read for this and never recorded), udev (`ID_SERIAL_SHORT`, `ID_SCSI_SERIAL`, `ID_WWN*`, SAS addresses in `ID_PATH`, file system, partition and table UUIDs, labels, partition names), `lsblk`, `blkid`, `smartctl` (`serial_number`, `wwn`, `logical_unit_id`, `eui64`, `nguid`, SAS addresses, and the same values in its text lines), Unraid's drive ids and SMART files, and the host name (Unraid's default "Tower" is kept). A WWN-like value is replaced in each form it is printed in (bare, `0x`, `naa.`, `eui.`, the `3` of `scsi-3` links, colon/space/dash separated, smartctl's `5 000c50 0bbbbbbb2` and its number objects) by the same form of one stand-in; a serial, label or name is decoded first (udev `\xNN`, blkid backslash escapes) and then replaced as a substring in each of its encodings (raw, udev `\xNN`, blanks as `_`, blkid backslash, JSON, hex for `H:` lines); MAC and IPv4 addresses are replaced; DMI serials, UUID and asset tags are never read. Then every collected value is searched for again in every file, as a case-insensitive substring of the content decoded every way (JSON strings, udev `\xNN`, backslash escapes, `H:` hex) with separators removed; if one is left, nothing is written and the exit code is 3. Values shorter than 6 characters, generic words (`cache`, `tank`, ...) and values that are part of a hardware model name (a host named after its laptop model) are replaced and checked only as whole tokens; the manifest lists them under `token_only`, with how many of each kind were replaced. `--from DIR` anonymises command output made earlier (`lsblk.json`, `blkid.export`, `smartctl/*.json`) the same way.
3. Read the result before sharing it. Model names, sizes, the PCI tree and the BIOS version stay, and together they can still point to one machine; change what you do not want to publish, and say so in the manifest.
4. Fill in `description` in `manifest.json`, move the directory to `hosts/<id>/`, and run `tests/run.sh`.

## Tests

`tests/run.sh`: PHP lint, every manifest, the example hosts against their generators, a round trip (load each host, capture the loaded tree with `tools/capture.php --root`, compare the records; a control changes one value and must fail), the loader against hostile hosts (`tests/hostile-test.php`), and the anonymisation of `tools/capture.php` (`tests/capture-test.php`, `tests/anonymise-test.php`: every form above planted into a host, none may be left; controls: `--keep-ids` must leave them, and with one kind of redaction switched off, `HWFX_CAPTURE_SKIP_REDACT=<kind>`, the capture must refuse).

## Licence

CC0-1.0, see [LICENSE](LICENSE): the hosts are data, and anyone should be able to copy them into a test suite under any licence; the FSF lists CC0 as compatible with the GNU GPL, so GPL projects (like the plugin kit this came from) can take them in. The loader and the capture script are small and under the same dedication, so one file can be copied without a second licence. One caveat: the FSF does not recommend CC0 for software because it grants no patent licence, and the OSI has not approved it; CC0 lets anyone redistribute `lib/` and `tools/` under a licence of their own choosing, for example MIT.
