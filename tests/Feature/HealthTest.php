<?php

use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('the health check answers that the application is up', function () {
    $this->get('/up')->assertOk()->assertSee('Application up');
});
