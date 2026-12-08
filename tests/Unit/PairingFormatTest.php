<?php

use App\Enums\PairingFormat;

test('every format can be chosen for an event', function () {
    expect(PairingFormat::available())
        ->toBe([PairingFormat::Swiss, PairingFormat::RoundRobin, PairingFormat::Knockout, PairingFormat::Random]);
});
