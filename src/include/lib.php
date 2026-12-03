<?php
/*
 * BitLocker USB for Unraid - shared helpers.
 * Unlocks BitLocker volumes with cryptsetup (type bitlk) and mounts the
 * inner file system below /mnt/disks so containers (e.g. Krusader) can use it.
 */

const BLU_NAME       = 'bitlocker-usb';
const BLU_PREFIX     = 'bitlk_';
const BLU_MOUNT_ROOT = '/mnt/disks';
const BLU_UID        = 99;   // nobody
const BLU_GID        = 100;  // users
const BLU_LOCKFILE   = '/var/run/bitlocker-usb.lock';
const BLU_NOTIFY     = '/usr/local/emhttp/webGui/scripts/notify';

/** Run a command, optionally feeding stdin. Returns [exitCode, stdout, stderr]. */
function blu_run(string $cmd, ?string $stdin = null): array
{
    $spec = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $proc = proc_open($cmd, $spec, $pipes);
    if (!is_resource($proc)) {
        return [127, '', 'proc_open failed'];
    }
    if ($stdin !== null) {
        fwrite($pipes[0], $stdin);
    }
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[2]);
    $rc = proc_close($proc);
    return [$rc, trim((string)$out), trim((string)$err)];
}

function blu_log(string $msg): void
{
    openlog(BLU_NAME, LOG_PID, LOG_USER);
    syslog(LOG_INFO, $msg);
    closelog();
}

function blu_notify(string $subject, string $text, string $level = 'normal'): void
{
    if (!is_executable(BLU_NOTIFY)) {
        return;
    }
    blu_run(BLU_NOTIFY . ' -e ' . escapeshellarg('BitLocker USB')
        . ' -s ' . escapeshellarg($subject)
        . ' -d ' . escapeshellarg($text)
        . ' -i ' . escapeshellarg($level)
        . ' -l /Main');
}

/** Only kernel block device names are accepted (sdb1, nvme0n1p2, mmcblk0p1 ...). */
function blu_valid_dev(string $dev): bool
{
    return (bool)preg_match('/^(sd[a-z]{1,3}[0-9]{0,3}|nvme[0-9]{1,2}n[0-9]{1,2}(p[0-9]{1,3})?|mmcblk[0-9]{1,2}(p[0-9]{1,3})?)$/', $dev);
}

function blu_need_dev(string $dev): void
{
    if (!blu_valid_dev($dev)) {
        throw new RuntimeException('Ungültiger Gerätename.');
    }
}

function blu_mapper(string $dev): string
{
    return BLU_PREFIX . $dev;
}

function blu_mapper_path(string $dev): string
{
    return '/dev/mapper/' . blu_mapper($dev);
}

function blu_is_open(string $dev): bool
{
    return file_exists(blu_mapper_path($dev));
}

function blu_probe(string $path, string $tag): string
{
    [, $out] = blu_run('blkid -p -o value -s ' . escapeshellarg($tag) . ' ' . escapeshellarg($path));
    return $out;
}

/** Mount point of the unlocked volume, '' if not mounted. */
function blu_mountpoint(string $dev): string
{
    [, $out] = blu_run('findmnt -n -o TARGET --source ' . escapeshellarg(blu_mapper_path($dev)));
    $lines = preg_split('/\R/', $out);
    return $lines ? trim($lines[0]) : '';
}

function blu_cryptsetup_version(): string
{
    [, $out] = blu_run('cryptsetup --version');
    return preg_match('/(\d+\.\d+(\.\d+)?)/', $out, $m) ? $m[1] : '';
}

function blu_meta(): array
{
    $ver = blu_cryptsetup_version();
    return [
        'cryptsetup' => $ver,
        'supported'  => $ver !== '' && version_compare($ver, '2.3.0', '>='),
        'mountRoot'  => BLU_MOUNT_ROOT,
    ];
}

/** Serialize all state-changing actions. */
function blu_with_lock(callable $fn)
{
    $fh = fopen(BLU_LOCKFILE, 'c');
    if ($fh === false) {
        return $fn();
    }
    flock($fh, LOCK_EX);
    try {
        return $fn();
    } finally {
        flock($fh, LOCK_UN);
        fclose($fh);
    }
}

/**
 * Make sure /mnt/disks exists and is a shared mount, so containers that map it
 * with access mode "RW/Slave" see volumes mounted later.
 */
function blu_ensure_mount_root(): void
{
    if (!is_dir(BLU_MOUNT_ROOT)) {
        mkdir(BLU_MOUNT_ROOT, 0755, true);
    }
    [$rc] = blu_run('mountpoint -q ' . escapeshellarg(BLU_MOUNT_ROOT));
    if ($rc !== 0 && count(scandir(BLU_MOUNT_ROOT)) <= 2) {
        blu_run('mount -t tmpfs -o size=1M,mode=0755 tmpfs ' . escapeshellarg(BLU_MOUNT_ROOT));
    }
    blu_run('mount --make-rshared ' . escapeshellarg(BLU_MOUNT_ROOT));
}

function blu_bool($v): bool
{
    return $v === true || $v === 1 || $v === '1' || $v === 'true';
}

/** All BitLocker volumes known to the system plus orphaned mappings. */
function blu_list(): array
{
    [, $json] = blu_run('lsblk -J -b -o NAME,TYPE,FSTYPE,SIZE,MODEL,SERIAL,TRAN,VENDOR');
    $tree = json_decode($json, true)['blockdevices'] ?? [];
    $result = [];
    $seen = [];

    $walk = function (array $node, array $disk) use (&$walk, &$result, &$seen) {
        $name = (string)($node['name'] ?? '');
        if (strcasecmp((string)($node['fstype'] ?? ''), 'BitLocker') === 0 && blu_valid_dev($name)) {
            $seen[$name] = true;
            $result[] = blu_describe($name, $node, $disk);
        }
        foreach ($node['children'] ?? [] as $child) {
            $walk($child, $disk);
        }
    };
    foreach ($tree as $disk) {
        if (($disk['type'] ?? '') === 'disk') {
            $walk($disk, $disk);
        }
    }

    // Mappings whose USB disk vanished without being locked.
    foreach (glob('/dev/mapper/' . BLU_PREFIX . '*') ?: [] as $path) {
        $dev = substr(basename($path), strlen(BLU_PREFIX));
        if (!blu_valid_dev($dev) || isset($seen[$dev])) {
            continue;
        }
        $mp = blu_mountpoint($dev);
        $result[] = [
            'dev' => $dev, 'model' => 'Getrenntes Laufwerk', 'serial' => '', 'tran' => '',
            'size' => 0, 'state' => 'orphan', 'mountpoint' => $mp, 'fstype' => '',
            'label' => '', 'readonly' => false, 'used' => null, 'total' => null,
        ];
    }

    usort($result, fn($a, $b) => strcmp($a['dev'], $b['dev']));
    return $result;
}

function blu_describe(string $dev, array $node, array $disk): array
{
    $model = trim(trim((string)($disk['vendor'] ?? '')) . ' ' . trim((string)($disk['model'] ?? '')));
    $entry = [
        'dev'        => $dev,
        'model'      => $model !== '' ? $model : 'Unbekanntes Laufwerk',
        'serial'     => trim((string)($disk['serial'] ?? '')),
        'tran'       => strtolower((string)($disk['tran'] ?? '')),
        'size'       => (int)($node['size'] ?? 0),
        'state'      => 'locked',
        'mountpoint' => '',
        'fstype'     => '',
        'label'      => '',
        'readonly'   => false,
        'used'       => null,
        'total'      => null,
    ];
    if (!blu_is_open($dev)) {
        return $entry;
    }
    $mapper = blu_mapper_path($dev);
    $entry['state'] = 'unlocked';
    $entry['fstype'] = blu_probe($mapper, 'TYPE');
    $entry['label'] = blu_probe($mapper, 'LABEL');
    [, $ro] = blu_run('blockdev --getro ' . escapeshellarg($mapper));
    $mp = blu_mountpoint($dev);
    if ($mp !== '') {
        $entry['state'] = 'mounted';
        $entry['mountpoint'] = $mp;
        [, $opts] = blu_run('findmnt -n -o OPTIONS --target ' . escapeshellarg($mp));
        $entry['readonly'] = $ro === '1' || preg_match('/(^|,)ro(,|$)/', $opts) === 1;
        $total = @disk_total_space($mp);
        $free = @disk_free_space($mp);
        if ($total !== false && $free !== false) {
            $entry['total'] = (int)$total;
            $entry['used'] = (int)($total - $free);
        }
    } else {
        $entry['readonly'] = $ro === '1';
    }
    return $entry;
}

/** Unlock with password or 48-digit recovery key, then mount. */
function blu_open(string $dev, string $secret, bool $readonly): array
{
    blu_need_dev($dev);
    if ($secret === '') {
        throw new RuntimeException('Bitte Passwort oder Wiederherstellungsschlüssel eingeben.');
    }
    if (!blu_meta()['supported']) {
        throw new RuntimeException('cryptsetup ist zu alt (BitLocker wird ab Version 2.3 unterstützt).');
    }
    if (!blu_is_open($dev)) {
        if (strcasecmp(blu_probe('/dev/' . $dev, 'TYPE'), 'BitLocker') !== 0) {
            throw new RuntimeException("/dev/$dev ist kein BitLocker-Laufwerk.");
        }
        $cmd = 'cryptsetup open --type bitlk --key-file=-'
            . ($readonly ? ' --readonly' : '')
            . ' ' . escapeshellarg('/dev/' . $dev) . ' ' . escapeshellarg(blu_mapper($dev));
        [$rc, , $err] = blu_run($cmd, $secret);
        if ($rc !== 0) {
            blu_log("unlock of /dev/$dev failed (rc=$rc)");
            if (stripos($err, 'No key available') !== false || $rc === 2) {
                throw new RuntimeException('Passwort oder Wiederherstellungsschlüssel ist falsch.');
            }
            if (stripos($err, 'not supported') !== false || stripos($err, 'Unsupported') !== false) {
                throw new RuntimeException('Diese BitLocker-Variante unterstützt cryptsetup nicht: ' . $err);
            }
            throw new RuntimeException('Entsperren fehlgeschlagen: ' . ($err !== '' ? $err : "Fehlercode $rc"));
        }
        blu_log("unlocked /dev/$dev" . ($readonly ? ' (read-only)' : ''));
    }
    try {
        $mp = blu_mount($dev, $readonly);
    } catch (Throwable $e) {
        blu_run('cryptsetup close ' . escapeshellarg(blu_mapper($dev)));
        throw $e;
    }
    return ['ok' => true, 'message' => "Eingehängt unter $mp", 'mountpoint' => $mp];
}

function blu_mount_dir(string $dev, string $label): string
{
    $base = trim((string)preg_replace('/[^A-Za-z0-9._-]+/', '_', $label), '_.');
    if ($base === '') {
        $base = 'BitLocker_' . $dev;
    }
    foreach ([$base, $base . '_' . $dev] as $name) {
        $dir = BLU_MOUNT_ROOT . '/' . $name;
        if (!file_exists($dir)) {
            return $dir;
        }
        [$rc] = blu_run('mountpoint -q ' . escapeshellarg($dir));
        if ($rc !== 0 && is_dir($dir) && count(scandir($dir)) <= 2) {
            return $dir;
        }
    }
    throw new RuntimeException("Kein freier Mount-Ordner für $base gefunden.");
}

function blu_mount(string $dev, bool $readonly): string
{
    blu_need_dev($dev);
    $current = blu_mountpoint($dev);
    if ($current !== '') {
        return $current;
    }
    $mapper = blu_mapper_path($dev);
    if (!file_exists($mapper)) {
        throw new RuntimeException('Laufwerk ist nicht entsperrt.');
    }
    [, $ro] = blu_run('blockdev --getro ' . escapeshellarg($mapper));
    $readonly = $readonly || $ro === '1';

    $fstype = strtolower(blu_probe($mapper, 'TYPE'));
    $owner = 'uid=' . BLU_UID . ',gid=' . BLU_GID . ',umask=000';
    switch ($fstype) {
        case 'ntfs':
            $variants = [['ntfs3', $owner . ',noatime'], ['ntfs-3g', $owner . ',noatime']];
            break;
        case 'exfat':
            $variants = [['exfat', $owner . ',noatime']];
            break;
        case 'vfat':
            $variants = [['vfat', $owner . ',noatime,utf8']];
            break;
        default:
            throw new RuntimeException('Unbekanntes Dateisystem im BitLocker-Container: ' . ($fstype ?: 'keins erkannt'));
    }

    blu_ensure_mount_root();
    $dir = blu_mount_dir($dev, blu_probe($mapper, 'LABEL'));
    if (!is_dir($dir) && !mkdir($dir, 0777, true)) {
        throw new RuntimeException("Ordner $dir konnte nicht angelegt werden.");
    }
    @chmod($dir, 0777);

    $errors = [];
    foreach ($variants as [$type, $opts]) {
        if ($readonly) {
            $opts .= ',ro';
        }
        [$rc, , $err] = blu_run('mount -t ' . escapeshellarg($type) . ' -o ' . escapeshellarg($opts)
            . ' ' . escapeshellarg($mapper) . ' ' . escapeshellarg($dir));
        if ($rc === 0) {
            blu_log("mounted $mapper on $dir ($type" . ($readonly ? ', ro' : '') . ')');
            return $dir;
        }
        $errors[] = "$type: " . ($err !== '' ? $err : "Fehlercode $rc");
    }
    @rmdir($dir);
    $msg = 'Einhängen fehlgeschlagen. ' . implode(' | ', $errors);
    if (!$readonly && preg_match('/dirty|hiberfil|unclean|hibernat|read-only/i', implode(' ', $errors))) {
        $msg .= ' – Das Laufwerk wurde unter Windows nicht sauber getrennt (Schnellstart/Ruhezustand). Mit „nur lesen“ geht es trotzdem.';
    }
    throw new RuntimeException($msg);
}

function blu_unmount(string $dev, bool $force): void
{
    blu_need_dev($dev);
    $mp = blu_mountpoint($dev);
    if ($mp === '') {
        return;
    }
    blu_run('sync');
    [$rc, , $err] = blu_run('umount ' . escapeshellarg($mp));
    if ($rc !== 0) {
        if (!$force) {
            if (stripos($err, 'busy') !== false) {
                throw new RuntimeException('BUSY:Das Laufwerk wird noch benutzt (z. B. von Krusader oder einer offenen Freigabe).');
            }
            throw new RuntimeException('Aushängen fehlgeschlagen: ' . $err);
        }
        blu_run('umount -l ' . escapeshellarg($mp));
    }
    if (strpos($mp, BLU_MOUNT_ROOT . '/') === 0) {
        @rmdir($mp);
    }
    blu_log("unmounted $mp" . ($force ? ' (forced)' : ''));
}

function blu_lock(string $dev, bool $force): array
{
    blu_unmount($dev, $force);
    if (blu_is_open($dev)) {
        [$rc, , $err] = blu_run('cryptsetup close ' . escapeshellarg(blu_mapper($dev)));
        if ($rc !== 0) {
            if (!$force) {
                throw new RuntimeException('Sperren fehlgeschlagen: ' . $err);
            }
            blu_run('dmsetup remove --force ' . escapeshellarg(blu_mapper($dev)));
        }
        blu_log("locked /dev/$dev");
    }
    return ['ok' => true, 'message' => 'Laufwerk getrennt und gesperrt.'];
}

/** Lock, then detach the USB disk so it can be unplugged safely. */
function blu_eject(string $dev, bool $force): array
{
    blu_lock($dev, $force);
    [, $parent] = blu_run('lsblk -n -d -o PKNAME ' . escapeshellarg('/dev/' . $dev));
    $disk = trim($parent) !== '' ? trim($parent) : $dev;
    if (!blu_valid_dev($disk)) {
        throw new RuntimeException('Übergeordnetes Laufwerk nicht gefunden.');
    }
    [, $tran] = blu_run('lsblk -n -d -o TRAN ' . escapeshellarg('/dev/' . $disk));
    if (trim($tran) !== 'usb') {
        return ['ok' => true, 'message' => 'Gesperrt. Kein USB-Laufwerk – Auswerfen übersprungen.'];
    }
    blu_run('sync');
    $delete = "/sys/block/$disk/device/delete";
    if (is_writable($delete)) {
        file_put_contents($delete, "1\n");
    }
    blu_log("ejected /dev/$disk");
    return ['ok' => true, 'message' => 'Gesperrt und ausgeworfen – das Laufwerk kann jetzt abgezogen werden.'];
}

/** Clean up after a disk was pulled without locking it first. */
function blu_cleanup(string $dev): bool
{
    if (!blu_valid_dev($dev) || !blu_is_open($dev)) {
        return false;
    }
    blu_lock($dev, true);
    return true;
}

function blu_lock_all(): void
{
    foreach (glob('/dev/mapper/' . BLU_PREFIX . '*') ?: [] as $path) {
        $dev = substr(basename($path), strlen(BLU_PREFIX));
        if (blu_valid_dev($dev)) {
            try {
                blu_lock($dev, true);
            } catch (Throwable $e) {
                blu_log("lock-all: $dev: " . $e->getMessage());
            }
        }
    }
}
