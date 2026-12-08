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
        throw new RuntimeException('Invalid device name.');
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
            'dev' => $dev, 'model' => 'Disconnected device', 'serial' => '', 'tran' => '',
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
        'model'      => $model !== '' ? $model : 'Unknown device',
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

/*
 * Unlocking without the kernel target "zero".
 *
 * cryptsetup maps the BitLocker metadata areas with dm-zero, which the Unraid
 * kernel does not include. In that case the plugin builds the same
 * device-mapper table as cryptsetup 2.8 (lib/bitlk/bitlk.c, _activate) itself
 * and maps the metadata areas linearly onto a sparse zero file in RAM.
 */
const BLU_STATE_DIR      = '/var/run/bitlocker-usb';
const BLU_SECTOR         = 512;
const BLU_FVE_META_BYTES = 65536;

function blu_has_dm_zero(): bool
{
    $check = function (): bool {
        [, $out] = blu_run('dmsetup targets');
        return preg_match('/^zero\s/m', $out) === 1;
    };
    if ($check()) {
        return true;
    }
    blu_run('modprobe dm-zero');
    return $check();
}

/** Parse "cryptsetup bitlkDump" into the values the table needs. */
function blu_bitlk_layout(string $dev): array
{
    [$rc, $out, $err] = blu_run('cryptsetup bitlkDump ' . escapeshellarg('/dev/' . $dev));
    if ($rc !== 0) {
        throw new RuntimeException('Cannot read the BitLocker header: ' . ($err !== '' ? $err : "exit code $rc"));
    }
    preg_match_all('/FVE metadata area\s+Offset:\s*(\d+)/', $out, $meta);
    if (count($meta[1]) !== 3
        || !preg_match('/Volume header\s+Offset:\s*(\d+)[^\n]*\n\s*Size:\s*(\d+)/', $out, $vh)
        || !preg_match('/Sector size:\s*(\d+)/', $out, $ss)) {
        throw new RuntimeException('Unexpected BitLocker header format.');
    }
    $sector = (int)$ss[1];
    if ($sector !== 512 && $sector !== 4096) {
        throw new RuntimeException("Unsupported sector size $sector.");
    }
    return [
        'meta'       => array_map('intval', $meta[1]),
        'headerOff'  => (int)$vh[1],
        'headerSize' => (int)$vh[2],
        'sector'     => $sector,
    ];
}

/**
 * Segment list in 512-byte sectors, as cryptsetup computes it:
 * 3 metadata areas + the original header location read as zeros, the header
 * moved back to offset 0, and dm-crypt for every gap in between.
 */
function blu_bitlk_segments(array $layout, int $size): array
{
    $s = BLU_SECTOR;
    $segs = [];
    foreach ($layout['meta'] as $off) {
        $segs[] = ['off' => intdiv($off, $s), 'len' => intdiv(BLU_FVE_META_BYTES, $s), 'iv' => 0, 'zero' => true];
    }
    $hOff = intdiv($layout['headerOff'], $s);
    $hLen = intdiv($layout['headerSize'], $s);
    $segs[] = ['off' => $hOff, 'len' => $hLen, 'iv' => 0, 'zero' => true];
    $segs[] = ['off' => 0, 'len' => $hLen, 'iv' => $hOff, 'zero' => false];

    $last = $hLen;
    for ($guard = 0; ; $guard++) {
        if ($guard > 64 || count($segs) >= 16) {
            throw new RuntimeException('Cannot calculate the BitLocker segment layout.');
        }
        $start = $size;
        $end = $size;
        foreach ($segs as $g) {
            $e = $g['off'] + $g['len'];
            if ($e < $start && $e >= $last) {
                $start = $e;
            }
        }
        foreach ($segs as $g) {
            if ($g['off'] < $end && $g['off'] >= $start) {
                $end = $g['off'];
            }
        }
        if ($end - $start === 0) {
            $last = $end + 1;
            continue;
        }
        $segs[] = ['off' => $start, 'len' => $end - $start, 'iv' => $start, 'zero' => false];
        $last = $end;
        if ($end === $size) {
            break;
        }
    }

    $segs = array_values(array_filter($segs, fn($g) => $g['len'] > 0));
    usort($segs, fn($a, $b) => $a['off'] <=> $b['off']);
    $pos = 0;
    foreach ($segs as $g) {
        if ($g['off'] !== $pos) {
            throw new RuntimeException('BitLocker segments overlap or leave gaps.');
        }
        $pos += $g['len'];
    }
    if ($pos !== $size) {
        throw new RuntimeException('BitLocker segments do not cover the device.');
    }
    return $segs;
}

/** Returns [exitCode, error] like cryptsetup open (2 = wrong key). */
function blu_open_without_dm_zero(string $dev, string $secret, bool $readonly): array
{
    $path = '/dev/' . $dev;
    try {
        $layout = blu_bitlk_layout($dev);
    } catch (Throwable $e) {
        return [1, $e->getMessage()];
    }

    [$rc, $out, $err] = blu_run('cryptsetup bitlkDump --dump-volume-key --batch-mode --key-file=- '
        . escapeshellarg($path), $secret);
    if ($rc !== 0) {
        return [$rc, $err];
    }
    if (!preg_match('/Cipher name:\s*(\S+)/', $out, $cn)
        || !preg_match('/Cipher mode:\s*(\S+)/', $out, $cm)
        || !preg_match('/MK dump:\s*((?:[0-9a-fA-F]{2}\s*)+)/', $out, $mk)) {
        return [1, 'Could not read the volume key.'];
    }
    $hexkey = strtolower((string)preg_replace('/\s+/', '', $mk[1]));
    $cipher = $cn[1] . '-' . $cm[1];
    $uuid = preg_match('/UUID:\s*(\S+)/', $out, $u) ? str_replace('-', '', $u[1]) : $dev;
    unset($out, $mk);

    [, $sz] = blu_run('blockdev --getsz ' . escapeshellarg($path));
    $size = (int)$sz;
    try {
        $segs = blu_bitlk_segments($layout, $size);
    } catch (Throwable $e) {
        return [1, $e->getMessage()];
    }

    $zeroLen = 0;
    foreach ($segs as $g) {
        if ($g['zero']) {
            $zeroLen = max($zeroLen, $g['len']);
        }
    }
    try {
        $loop = blu_attach_zero($dev, $zeroLen * BLU_SECTOR);
    } catch (Throwable $e) {
        return [1, $e->getMessage()];
    }

    $features = $layout['sector'] !== BLU_SECTOR ? ' 2 iv_large_sectors sector_size:' . $layout['sector'] : '';
    $table = '';
    foreach ($segs as $g) {
        $table .= $g['off'] . ' ' . $g['len'] . ' ' . ($g['zero']
            ? "linear $loop 0"
            : "crypt $cipher $hexkey {$g['iv']} $path {$g['iv']}$features") . "\n";
    }
    unset($hexkey);

    $mapper = blu_mapper($dev);
    [$rc, , $err] = blu_run('dmsetup create ' . escapeshellarg($mapper)
        . ' --uuid ' . escapeshellarg("CRYPT-BITLK-$uuid-$mapper")
        . ($readonly ? ' --readonly' : ''), $table);
    unset($table);
    if ($rc !== 0) {
        blu_release_zero($dev);
        return [1, $err !== '' ? $err : "dmsetup exit code $rc"];
    }
    blu_run('udevadm settle --timeout=5');
    blu_log("unlocked /dev/$dev without dm-zero ($cipher, " . count($segs) . ' segments)');
    return [0, ''];
}

/** Sparse zero file in RAM, attached as loop device, for the metadata areas. */
function blu_attach_zero(string $dev, int $bytes): string
{
    blu_release_zero($dev);
    if (!is_dir(BLU_STATE_DIR)) {
        mkdir(BLU_STATE_DIR, 0700, true);
    }
    $img = BLU_STATE_DIR . "/zero-$dev.img";
    $fh = fopen($img, 'c');
    if ($fh === false || !ftruncate($fh, max($bytes, 1 << 20))) {
        throw new RuntimeException('Could not create the zero file for BitLocker.');
    }
    fclose($fh);
    [$rc, $loop, $err] = blu_run('losetup -f --show ' . escapeshellarg($img));
    if ($rc !== 0 || strpos($loop, '/dev/loop') !== 0) {
        @unlink($img);
        throw new RuntimeException('No loop device available: ' . $err);
    }
    file_put_contents(BLU_STATE_DIR . "/$dev.loop", $loop);
    return $loop;
}

function blu_release_zero(string $dev): void
{
    $state = BLU_STATE_DIR . "/$dev.loop";
    if (is_file($state)) {
        $loop = trim((string)file_get_contents($state));
        if (preg_match('#^/dev/loop\d+$#', $loop)) {
            blu_run('losetup -d ' . escapeshellarg($loop));
        }
        @unlink($state);
    }
    @unlink(BLU_STATE_DIR . "/zero-$dev.img");
}

/**
 * Processes that still use the unlocked volume, in any mount namespace
 * (a container keeps its own copy of the mount while e.g. Krusader's working
 * folder is on it). Returns [pid => "name (container X)"].
 */
function blu_holders(string $dev): array
{
    $mapper = blu_mapper_path($dev);
    if (!file_exists($mapper)) {
        return [];
    }
    [, $out] = blu_run('fuser -m ' . escapeshellarg($mapper));
    preg_match_all('/\b(\d+)[a-zA-Z]*\b/', preg_replace('/^[^:]*:/', '', $out), $m);
    $containers = null;
    $holders = [];
    foreach (array_unique($m[1]) as $pid) {
        $pid = (int)$pid;
        if ($pid <= 1 || $pid === getmypid()) {
            continue;
        }
        $name = trim((string)@file_get_contents("/proc/$pid/comm")) ?: "PID $pid";
        $cgroup = (string)@file_get_contents("/proc/$pid/cgroup");
        if (preg_match('/(?:docker[-\/])([0-9a-f]{64})/', $cgroup, $c)) {
            if ($containers === null) {
                [, $ps] = blu_run("docker ps --no-trunc --format '{{.ID}} {{.Names}}'");
                $containers = [];
                foreach (preg_split('/\R/', $ps) as $line) {
                    if (preg_match('/^([0-9a-f]{64}) (\S+)/', $line, $p)) {
                        $containers[$p[1]] = $p[2];
                    }
                }
            }
            $name .= ' (container ' . ($containers[$c[1]] ?? substr($c[1], 0, 12)) . ')';
        }
        $holders[$pid] = $name;
    }
    return $holders;
}

function blu_busy_message(array $holders): string
{
    return 'BUSY:The volume is still in use by ' . implode(', ', array_unique($holders))
        . '. Close the folder there (e.g. navigate away from /disks in Krusader) and try again.';
}

/** Detach the volume from other mount namespaces (containers) as well. */
function blu_unmount_everywhere(string $dev): void
{
    $st = @stat(blu_mapper_path($dev));
    if ($st === false) {
        return;
    }
    $rdev = (int)$st['rdev'];
    $majmin = (($rdev >> 8) & 0xfff) . ':' . (($rdev & 0xff) | (($rdev >> 12) & 0xfff00));
    foreach (array_keys(blu_holders($dev)) as $pid) {
        // mountinfo: id parent major:minor root mountpoint ...
        foreach (@file("/proc/$pid/mountinfo") ?: [] as $line) {
            $f = explode(' ', $line);
            if (($f[2] ?? '') !== $majmin) {
                continue;
            }
            $target = preg_replace_callback('/\\\\([0-7]{3})/', fn($o) => chr(octdec($o[1])), $f[4]);
            blu_run("nsenter -t $pid -m umount -l " . escapeshellarg($target));
        }
    }
}

function blu_close_mapper(string $dev, bool $force): void
{
    $mapper = blu_mapper($dev);
    [$rc, , $err] = blu_run('dmsetup remove ' . escapeshellarg($mapper));
    if ($rc !== 0) {
        if (!$force) {
            $holders = blu_holders($dev);
            if ($holders || stripos($err, 'busy') !== false) {
                throw new RuntimeException($holders ? blu_busy_message($holders)
                    : 'BUSY:The volume is still in use by another program.');
            }
            throw new RuntimeException('Locking failed: ' . $err);
        }
        blu_unmount_everywhere($dev);
        blu_run('udevadm settle --timeout=5');
        [$rc] = blu_run('dmsetup remove --retry ' . escapeshellarg($mapper));
        if ($rc !== 0) {
            // Still open somewhere: the kernel removes it as soon as the last user lets go.
            blu_run('dmsetup remove --deferred ' . escapeshellarg($mapper));
            blu_log("lock of $mapper deferred until it is no longer in use");
        }
    }
    blu_release_zero($dev);
}

/** Unlock with password or 48-digit recovery key, then mount. */
function blu_open(string $dev, string $secret, bool $readonly): array
{
    blu_need_dev($dev);
    if ($secret === '') {
        throw new RuntimeException('Please enter the password or the recovery key.');
    }
    if (!blu_meta()['supported']) {
        throw new RuntimeException('cryptsetup is too old (BitLocker needs version 2.3 or newer).');
    }
    if (!blu_is_open($dev)) {
        if (strcasecmp(blu_probe('/dev/' . $dev, 'TYPE'), 'BitLocker') !== 0) {
            throw new RuntimeException("/dev/$dev is not a BitLocker device.");
        }
        if (blu_has_dm_zero()) {
            $cmd = 'cryptsetup open --type bitlk --key-file=-'
                . ($readonly ? ' --readonly' : '')
                . ' ' . escapeshellarg('/dev/' . $dev) . ' ' . escapeshellarg(blu_mapper($dev));
            [$rc, , $err] = blu_run($cmd, $secret);
        } else {
            [$rc, $err] = blu_open_without_dm_zero($dev, $secret, $readonly);
        }
        if ($rc !== 0) {
            blu_log("unlock of /dev/$dev failed (rc=$rc)");
            if (stripos($err, 'No key available') !== false || $rc === 2) {
                throw new RuntimeException('Wrong password or recovery key.');
            }
            if (stripos($err, 'not supported') !== false || stripos($err, 'Unsupported') !== false) {
                throw new RuntimeException('cryptsetup does not support this BitLocker variant: ' . $err);
            }
            throw new RuntimeException('Unlocking failed: ' . ($err !== '' ? $err : "exit code $rc"));
        }
        blu_log("unlocked /dev/$dev" . ($readonly ? ' (read-only)' : ''));
    }
    try {
        $mp = blu_mount($dev, $readonly);
    } catch (Throwable $e) {
        blu_close_mapper($dev, true);
        throw $e;
    }
    return ['ok' => true, 'message' => "Mounted at $mp", 'mountpoint' => $mp];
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
    throw new RuntimeException("No free mount folder found for $base.");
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
        throw new RuntimeException('The device is not unlocked.');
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
            throw new RuntimeException('Unknown file system inside the BitLocker volume: ' . ($fstype ?: 'none detected'));
    }

    blu_ensure_mount_root();
    $dir = blu_mount_dir($dev, blu_probe($mapper, 'LABEL'));
    if (!is_dir($dir) && !mkdir($dir, 0777, true)) {
        throw new RuntimeException("Could not create folder $dir.");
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
        $errors[] = "$type: " . ($err !== '' ? $err : "exit code $rc");
    }
    @rmdir($dir);
    $msg = 'Mounting failed. ' . implode(' | ', $errors);
    if (!$readonly && preg_match('/dirty|hiberfil|unclean|hibernat|read-only/i', implode(' ', $errors))) {
        $msg .= ' – Windows did not shut the volume down cleanly (Fast Startup/hibernation). It still mounts with "read-only".';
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
    if (!$force && ($holders = blu_holders($dev))) {
        throw new RuntimeException(blu_busy_message($holders));
    }
    blu_run('sync');
    [$rc, , $err] = blu_run('umount ' . escapeshellarg($mp));
    if ($rc !== 0) {
        if (!$force) {
            if (stripos($err, 'busy') !== false) {
                throw new RuntimeException('BUSY:The volume is still in use (e.g. by Krusader or an open share).');
            }
            throw new RuntimeException('Unmounting failed: ' . $err);
        }
        blu_run('umount -l ' . escapeshellarg($mp));
    }
    if ($force) {
        blu_unmount_everywhere($dev);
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
        blu_close_mapper($dev, $force);
        if (blu_is_open($dev)) {
            return ['ok' => true, 'message' => 'Unmounted. The volume is locked automatically as soon as the last program lets go of it.'];
        }
        blu_log("locked /dev/$dev");
    }
    blu_release_zero($dev);
    return ['ok' => true, 'message' => 'Volume unmounted and locked.'];
}

/** Lock, then detach the USB disk so it can be unplugged safely. */
function blu_eject(string $dev, bool $force): array
{
    blu_lock($dev, $force);
    [, $parent] = blu_run('lsblk -n -d -o PKNAME ' . escapeshellarg('/dev/' . $dev));
    $disk = trim($parent) !== '' ? trim($parent) : $dev;
    if (!blu_valid_dev($disk)) {
        throw new RuntimeException('Parent disk not found.');
    }
    [, $tran] = blu_run('lsblk -n -d -o TRAN ' . escapeshellarg('/dev/' . $disk));
    if (trim($tran) !== 'usb') {
        return ['ok' => true, 'message' => 'Locked. Not a USB disk – eject skipped.'];
    }
    blu_run('sync');
    $delete = "/sys/block/$disk/device/delete";
    if (is_writable($delete)) {
        file_put_contents($delete, "1\n");
    }
    blu_log("ejected /dev/$disk");
    return ['ok' => true, 'message' => 'Locked and ejected – the disk can be unplugged now.'];
}

/** Clean up after a disk was pulled without locking it first. */
function blu_cleanup(string $dev): bool
{
    if (!blu_valid_dev($dev)) {
        return false;
    }
    if (!blu_is_open($dev)) {
        blu_release_zero($dev);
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
