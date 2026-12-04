<?php
// Some PHP builds compile modules statically, even under php -n. Fail closed.
if (!extension_loaded('mbstring') || ini_get('allow_url_fopen') || function_exists('stream_socket_client')) {
    throw new RuntimeException('Unexpected unit PHP configuration.');
}
if (class_exists('PDO', false) && PDO::getAvailableDrivers()) {
    throw new RuntimeException('Unit tests require a PHP process without PDO drivers.');
}
foreach (['sqlite3', 'mysqli', 'pgsql', 'redis', 'memcache', 'memcached', 'mongodb', 'curl', 'sockets', 'ffi', 'odbc', 'sqlsrv'] as $extension) {
    if (extension_loaded($extension)) {
        throw new RuntimeException("External resource extension in unit PHP: $extension");
    }
}
