plugin=bitlocker-usb
emhttp=/usr/local/emhttp/plugins/$plugin

[ -f "$emhttp/scripts/cli.php" ] && /usr/bin/php "$emhttp/scripts/cli.php" lock-all
rm -f /etc/udev/rules.d/99-bitlocker-usb.rules
udevadm control --reload-rules 2>/dev/null
rm -rf "$emhttp"
echo ""
echo " $plugin has been removed."
echo ""
