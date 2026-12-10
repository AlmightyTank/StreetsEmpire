<?php
declare(strict_types=1);

// Create a fresh development environment only; never overwrite existing keys.
$root = dirname(__DIR__);
$path = $root.'/.env';
$template = file_get_contents($root.'/.env.example');
// Git checkouts may use Windows CRLF; normalize only the template, not secrets.
if ($template !== false) {
    $template = str_replace("\r\n", "\n", $template);
}
if ($template === false || substr_count($template, "APP_KEY=\n") !== 1 || substr_count($template, "DB_PASSWORD=\n") !== 1) {
    fwrite(STDERR, "Invalid development environment template.\n");
    exit(1);
}
$content = str_replace(["APP_KEY=\n", "DB_PASSWORD=\n"], [
    'APP_KEY=base64:'.base64_encode(random_bytes(32))."\n",
    'DB_PASSWORD='.bin2hex(random_bytes(24))."\n",
], $template);
$oldMask = umask(0077);
$handle = @fopen($path, 'x');
umask($oldMask);
if ($handle === false) {
    fwrite(STDERR, "Refusing to overwrite .env (or unable to create it).\n");
    exit(1);
}
$written = fwrite($handle, $content);
fclose($handle);
if ($written !== strlen($content)) {
    @unlink($path);
    fwrite(STDERR, "Could not write complete local environment.\n");
    exit(1);
}
echo "Created private local .env; secrets are not printed.\n";
