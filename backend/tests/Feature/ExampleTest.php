<?php

test('visiting the api server root redirects to the react frontend', function () {
    $response = $this->get('/');

    $response->assertRedirect(config('app.frontend_url'));
});
