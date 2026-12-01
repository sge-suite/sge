<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Enable Blaze
    |--------------------------------------------------------------------------
    |
    | When set to false, Blaze will skip all compilation and optimization.
    | Templates will be rendered using standard Blade without any Blaze
    | processing.
    |
    */

    'enabled' => (bool) env('BLAZE_ENABLED', true),

    /*
    |--------------------------------------------------------------------------
    | Debug Mode
    |--------------------------------------------------------------------------
    |
    | Always disabled in production so profiler routes and the debug bar
    | cannot be exposed accidentally when APP_ENV=production.
    |
    */

    'debug' => env('APP_ENV') === 'production' ? false : (bool) env('BLAZE_DEBUG', false),

];
