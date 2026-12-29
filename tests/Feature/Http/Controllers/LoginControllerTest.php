<?php

beforeEach(function () {
    config(['app.dashboard_password' => 'correct-password']);
});

test('the right password opens the dashboard', function () {
    $response = $this->post('/login', ['password' => 'correct-password']);

    $response->assertRedirect(route('dashboard'))->assertSessionHas('dashboard_authed', true);
});

test('a wrong password returns to the form with an error', function () {
    $response = $this->from('/login')->post('/login', ['password' => 'wrong']);

    $response->assertRedirect('/login')->assertSessionHasErrors(['password' => 'Incorrect password.'])->assertSessionMissing('dashboard_authed');
});

test('signing out closes the dashboard', function () {
    $response = $this->withSession(['dashboard_authed' => true])->post('/logout');

    $response->assertRedirect(route('login'))->assertSessionMissing('dashboard_authed');
});
