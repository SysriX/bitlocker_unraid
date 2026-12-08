###2026.12.08
- Lock no longer fails with "Device or resource busy" without explanation: the plugin names the program or container that still uses the volume (e.g. Krusader with its folder still open)
- "Unmount and lock" anyway detaches the volume inside containers too; if a program still holds it, locking completes automatically once it lets go

###2026.12.07a
- The user interface is now in English
- The BitLocker Devices section sits directly below Unassigned Devices on the Main page
- Plugin icon and support link

###2026.12.07
- Unlock also works on kernels without dm-zero (e.g. Unraid 7.2): the BitLocker mapping is built directly with dmsetup, metadata areas read from a zero file in RAM

###2026.12.03
- First release: detect BitLocker USB disks, unlock with password or recovery key, mount below /mnt/disks (read-only by default), lock and eject from the Main page
- Notification when a BitLocker disk is plugged in, automatic clean-up when it is pulled without locking
- All volumes are locked when the array stops or the server shuts down
