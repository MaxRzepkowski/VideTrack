<?php

use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

test('every page carries the version and the source for the footer', function () {
    config(['tracker.version' => '1.2.3', 'tracker.source_url' => 'https://github.com/example/fork']);

    $this->actingAs(User::factory()->create())
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('version', '1.2.3')->where('sourceUrl', 'https://github.com/example/fork'));
});
