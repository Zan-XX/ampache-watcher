<?php
// Used by install.sh: fills in the [...] parts of a launchd plist and prints it.
// Usage: php fill-plist.php template.plist watch.ini app-folder home-folder php-binary
[, $template, $iniFile, $app, $home, $php] = $argv;
$x = fn(string $s): string => htmlspecialchars($s, ENT_XML1);
$music = parse_ini_file($iniFile, true, INI_SCANNER_TYPED)['music']['path'];
echo strtr(file_get_contents($template), [
    '[folder]' => $x($app), '[home]' => $x($home), '[mount point of the S3 bucket]' => $x($music),
    '/opt/homebrew/bin/php' => $x($php),
]);
