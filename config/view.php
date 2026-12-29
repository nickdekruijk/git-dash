<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Compiled View Path
    |--------------------------------------------------------------------------
    |
    | Inside the release, not in storage. Forge shares storage between the
    | releases of a zero downtime deploy, so a new release would overwrite
    | the views the live release is still rendering from. No realpath():
    | it answers false until the folder exists, and the compilers create
    | it on first use.
    |
    */

    'compiled' => env(
        'VIEW_COMPILED_PATH',
        base_path('bootstrap/cache/views')
    ),

];
