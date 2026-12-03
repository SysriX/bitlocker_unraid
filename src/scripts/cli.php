<?php
/*
 * BitLocker USB for Unraid - command line helper for udev and array events.
 *   php cli.php added <dev>     notify that a BitLocker disk was plugged in
 *   php cli.php removed <dev>   clean up a disk pulled without locking
 *   php cli.php lock-all        unmount and lock every open BitLocker volume
 *   php cli.php prepare         prepare /mnt/disks as shared mount
 */
require_once dirname(__DIR__) . '/include/lib.php';

$cmd = $argv[1] ?? '';
$dev = $argv[2] ?? '';

switch ($cmd) {
    case 'added':
        if (!blu_valid_dev($dev)) {
            exit(1);
        }
        $label = "/dev/$dev";
        foreach (blu_list() as $d) {
            if ($d['dev'] === $dev) {
                $label = $d['model'] . " (/dev/$dev)";
                break;
            }
        }
        blu_log("BitLocker volume detected: $label");
        blu_notify('BitLocker-Laufwerk erkannt', "$label – unter Main entsperren.");
        break;

    case 'removed':
        if (blu_cleanup($dev)) {
            blu_notify('BitLocker-Laufwerk abgezogen', "/dev/$dev wurde ohne Trennen entfernt und aufgeräumt.", 'warning');
        }
        break;

    case 'lock-all':
        blu_lock_all();
        break;

    case 'prepare':
        blu_ensure_mount_root();
        break;

    default:
        fwrite(STDERR, "usage: cli.php added|removed <dev> | lock-all | prepare\n");
        exit(2);
}
