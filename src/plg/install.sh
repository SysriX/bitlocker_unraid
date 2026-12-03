plugin=bitlocker-usb
emhttp=/usr/local/emhttp/plugins/$plugin

udevadm control --reload-rules 2>/dev/null
/usr/bin/php "$emhttp/scripts/cli.php" prepare

ver=$(cryptsetup --version 2>/dev/null | grep -oE '[0-9]+\.[0-9]+(\.[0-9]+)?' | head -1)
echo ""
echo "-----------------------------------------------------------"
if [ -z "$ver" ]; then
  echo " WARNUNG: cryptsetup nicht gefunden - BitLocker geht nicht."
elif [ "$(printf '%s\n2.3.0\n' "$ver" | sort -V | head -1)" != "2.3.0" ]; then
  echo " WARNUNG: cryptsetup $ver ist zu alt (BitLocker ab 2.3)."
else
  echo " cryptsetup $ver - BitLocker wird unterstuetzt."
fi
echo " $plugin ist installiert. Laufwerke erscheinen unter Main."
echo "-----------------------------------------------------------"
echo ""
