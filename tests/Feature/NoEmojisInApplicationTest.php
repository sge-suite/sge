<?php

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

test('application source, views, translations, and scripts contain no Unicode emojis', function () {
    $directories = [
        app_path(),
        resource_path('views'),
        resource_path('js'),
        lang_path(),
    ];

    $emojiPattern = '/[\x{1F300}-\x{1F9FF}\x{1FA00}-\x{1FAFF}\x{2600}-\x{26FF}\x{2700}-\x{27BF}\x{FE0F}]/u';
    $offenders = [];

    foreach ($directories as $directory) {
        if (! is_dir($directory)) {
            continue;
        }

        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory));
        foreach ($iterator as $file) {
            if (! $file->isFile()) {
                continue;
            }

            $contents = file_get_contents($file->getPathname());
            if ($contents === false) {
                continue;
            }

            if (preg_match($emojiPattern, $contents, $matches) === 1) {
                $offenders[] = str_replace(base_path().'/', '', $file->getPathname()).' ('.$matches[0].')';
            }
        }
    }

    expect($offenders)->toBe([]);
});
