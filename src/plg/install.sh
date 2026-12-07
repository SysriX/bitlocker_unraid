plugin=bitlocker-usb
emhttp=/usr/local/emhttp/plugins/$plugin

udevadm control --reload-rules 2>/dev/null
/usr/bin/php "$emhttp/scripts/cli.php" prepare

ver=$(cryptsetup --version 2>/dev/null | grep -oE '[0-9]+\.[0-9]+(\.[0-9]+)?' | head -1)
echo ""
echo "-----------------------------------------------------------"
if [ -z "$ver" ]; then
  echo " WARNING: cryptsetup not found - BitLocker cannot be opened."
elif [ "$(printf '%s\n2.3.0\n' "$ver" | sort -V | head -1)" != "2.3.0" ]; then
  echo " WARNING: cryptsetup $ver is too old (BitLocker needs 2.3 or newer)."
else
  echo " cryptsetup $ver - BitLocker is supported."
fi
echo " $plugin is installed. BitLocker devices appear on the Main page."
echo "-----------------------------------------------------------"
echo ""
