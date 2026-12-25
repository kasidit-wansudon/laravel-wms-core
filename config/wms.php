<?php

return [

    // Set to false to register your own routes on top of the services.
    'routes' => true,

    'prefix' => 'api/wms',

    // Put your own guard here, for example 'auth:sanctum'. On top of this, reading needs the
    // Gate ability "wms.view" and every change needs "wms.operate". Both are denied until the
    // application defines them.
    'middleware' => ['api', 'auth'],

];
