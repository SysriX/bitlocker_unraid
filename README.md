# BitLocker USB for Unraid

<img src="images/bitlocker-usb.png" width="96" align="right" alt="">

Plug in a BitLocker-encrypted USB disk, unlock it with one click in the **BitLocker Devices** section of the **Main** page (right below Unassigned Devices) and copy files off it with Krusader (or any other container).

- Detects BitLocker volumes automatically (udev) and sends an Unraid notification
- Unlock with the password **or** the 48-digit recovery key
- Mounts the inner NTFS / exFAT / FAT volume below `/mnt/disks/<label>` as `nobody:users`
- **Read-only by default** (untick "read-only" for write access)
- Lock, or lock & eject, before unplugging; disks pulled without locking are cleaned up
- All volumes are locked when the array stops or the server shuts down

Uses `cryptsetup` (type `bitlk`, version 2.3 or newer), which ships with Unraid. No extra packages.

## Install

Unraid → **Plugins → Install Plugin**, paste:

```
https://raw.githubusercontent.com/SysriX/bitlocker_unraid/main/bitlocker-usb.plg
```

Or copy `bitlocker-usb.plg` to the flash drive and install `/boot/bitlocker-usb.plg` from the same dialog.

If the field empties but no install window opens, Unraid is still checking the installed plugins for updates (it starts no install while a `plugin` process runs). Wait until the *Installed Plugins* list has finished loading, then try again.

Tested on Unraid 7.2.4 (cryptsetup 2.8.1). The Unraid kernel has no `dm-zero`, which `cryptsetup open --type bitlk` needs; the plugin then builds the same device-mapper table itself and serves the BitLocker metadata areas from a small zero file in RAM.

## Krusader access

Mounts happen after the container has started, so the container has to see them through mount propagation:

| Container path | Host path | Access mode |
|---|---|---|
| `/disks` | `/mnt/disks/` | **RW/Slave** (or **Read Only/Slave**) |

Without *Slave* the folder stays empty inside the container until it is restarted. If Unassigned Devices is installed, an existing `/mnt/disks` mapping with RW/Slave already works.

## Limitations

- BitLocker volumes cannot be created or re-keyed on Linux; use Windows for that.
- Startup-key (`.BEK`) and TPM protectors are not supported, only password and recovery key.
- If Windows left the disk "dirty" (Fast Startup / hibernation), NTFS only mounts read-only.

## Build

`src/` holds the sources; `node build.mjs [version]` embeds them into `bitlocker-usb.plg`.

## Support

Questions and bug reports: [GitHub issues](https://github.com/SysriX/bitlocker_unraid/issues).
