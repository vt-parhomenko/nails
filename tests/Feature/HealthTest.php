<?php

it('returns 200 on the liveness endpoint', function () {
    $this->get('/up')->assertOk();
});
