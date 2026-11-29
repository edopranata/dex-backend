<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    // No test reaches a real API (29 Nov 2026: the market snapshot of strategy entries asks Bybit and Fear & Greed);
    // a request without a fake fails, and the clients treat that as no data.
    ->beforeEach(fn () => Http::preventStrayRequests())
    ->in('Feature');
