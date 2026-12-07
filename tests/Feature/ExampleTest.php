<?php

use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('a guest is sent from the dashboard to the login page', function () {
    $this->get('/')->assertRedirect(route('login'));
    $this->get(route('login'))->assertOk();
});

test('the dashboard opens once the password was given', function () {
    $this->withSession(['dashboard_authed' => true])->get('/')->assertOk();
});
