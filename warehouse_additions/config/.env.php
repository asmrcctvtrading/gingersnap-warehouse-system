<?php
/**
 * Gingersnaps Warehouse - Environment Variable Loader
 *
 * Loads .env file and makes variables available via $_ENV
 *
 * This file should be included at the top of config files:
 *   require_once __DIR__ . '/.env.php';
 *
 * Then access variables as:
 *   $_ENV['DB_HOST']
 *   $_ENV['DB_NAME']
 *   etc.
 */

// Load .env file if it exists
if (file_exists(__DIR__ . '/.env')) {
    $env_file = file_get_contents(__DIR__ . '/.env');
    foreach (explode("\n", $env_file) as $line) {
        // Skip empty lines and comments
        $line = trim($line);
        if (!$line || strpos($line, '#') === 0) {
            continue;
        }

        // Parse KEY=VALUE
        if (strpos($line, '=') !== false) {
            list($key, $value) = explode('=', $line, 2);
            $key = trim($key);
            $value = trim($value, '\'" ');

            if ($key && $value) {
                $_ENV[$key] = $value;
            }
        }
    }
}

// Verify all required environment variables are set
$required_vars = [
    'DB_HOST',
    'DB_NAME',
    'DB_USER',
    'DB_PASS',
];

$missing = [];
foreach ($required_vars as $var) {
    if (!isset($_ENV[$var]) || $_ENV[$var] === '') {
        $missing[] = $var;
    }
}

if (!empty($missing)) {
    error_log("WARNING: Missing environment variables: " . implode(', ', $missing) .
              ". Please check your .env file at " . __DIR__ . '/.env');
}
?>
