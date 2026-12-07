<?php

// Autoloader for installs without Composer: require __DIR__ . '/smsvar-php/autoload.php';
spl_autoload_register(static function (string $class): void {
    if (strpos($class, 'Smsvar\\') === 0) {
        $file = __DIR__ . '/src/' . str_replace('\\', '/', substr($class, 7)) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});
