// Assembles bitlocker-usb.plg from src/. Usage: node build.mjs [version]
// All files are embedded inline, so the .plg alone is the complete plugin.
import { readFileSync, writeFileSync } from 'node:fs';
import { join, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = dirname(fileURLToPath(import.meta.url));
const name = 'bitlocker-usb';
const today = new Date().toISOString().slice(0, 10).replace(/-/g, '.');
const version = process.argv[2] || today;
const emhttp = `/usr/local/emhttp/plugins/${name}`;

const files = [
  ['src/BitLockerDrives.page', `${emhttp}/BitLockerDrives.page`, '0644'],
  ['src/include/lib.php', `${emhttp}/include/lib.php`, '0644'],
  ['src/include/action.php', `${emhttp}/include/action.php`, '0644'],
  ['src/scripts/cli.php', `${emhttp}/scripts/cli.php`, '0644'],
  ['src/scripts/udev_event', `${emhttp}/scripts/udev_event`, '0755'],
  ['src/event/unmounting_disks', `${emhttp}/event/unmounting_disks`, '0755'],
  ['src/rules/99-bitlocker-usb.rules', '/etc/udev/rules.d/99-bitlocker-usb.rules', '0644'],
];

// The icon is binary, so it travels as base64 and is decoded on install.
const icon = readFileSync(join(root, 'images', `${name}.png`)).toString('base64').replace(/.{1,76}/g, (l) => l + '\n');
const read = (p) => {
  const text = readFileSync(join(root, p), 'utf8').replace(/\r\n/g, '\n');
  if (text.includes(']]>')) throw new Error(`${p} contains "]]>" and cannot be embedded`);
  return text;
};
const cdata = (text) => `<![CDATA[\n${text.replace(/\n+$/, '')}\n]]>`;

const changes = read('CHANGELOG.md');
const blocks = files.map(([src, dest, mode]) =>
  `<FILE Name="${dest}" Mode="${mode}">\n<INLINE>\n${cdata(read(src))}\n</INLINE>\n</FILE>`);

const plg = `<?xml version='1.0' standalone='yes'?>
<!DOCTYPE PLUGIN [
<!ENTITY name      "${name}">
<!ENTITY author    "SysriX">
<!ENTITY version   "${version}">
<!ENTITY launch    "Main">
<!ENTITY pluginURL "https://raw.githubusercontent.com/SysriX/bitlocker_unraid/main/${name}.plg">
]>
<PLUGIN name="&name;" author="&author;" version="&version;" launch="&launch;" pluginURL="&pluginURL;" icon="lock" min="6.12.0" support="https://github.com/SysriX/bitlocker_unraid/issues">

<CHANGES>
${changes.trim()}
</CHANGES>

<!-- Remove files of an older version first -->
<FILE Run="/bin/bash">
<INLINE>
rm -rf ${emhttp}
</INLINE>
</FILE>

${blocks.join('\n\n')}

<!-- Icon for the Plugins page -->
<FILE Run="/bin/bash">
<INLINE>
${cdata(`mkdir -p ${emhttp}/images\nbase64 -d > ${emhttp}/images/${name}.png <<'ICON'\n${icon}ICON`)}
</INLINE>
</FILE>

<FILE Run="/bin/bash">
<INLINE>
${cdata(read('src/plg/install.sh'))}
</INLINE>
</FILE>

<FILE Run="/bin/bash" Method="remove">
<INLINE>
${cdata(read('src/plg/remove.sh'))}
</INLINE>
</FILE>

</PLUGIN>
`;

writeFileSync(join(root, `${name}.plg`), plg.replace(/\r\n/g, '\n'));
console.log(`${name}.plg ${version} written (${plg.length} bytes)`);
