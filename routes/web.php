<?php

use Illuminate\Support\Facades\Route;
use App\Events\StreamStartedEvent;
use Pusher\Pusher;

Route::get('/test-broadcast', function () {
    event(new StreamStartedEvent([
        'user_id' => 1,
        'username' => 'test_user',
        'stream' => ['id' => '12345']
    ]));

    return 'Event fired!';
});

Route::get('/test-pusher-direct', function () {
    $pusher = new Pusher(
        env('PUSHER_APP_KEY'),
        env('PUSHER_APP_SECRET'),
        env('PUSHER_APP_ID'),
        [
            'cluster' => env('PUSHER_APP_CLUSTER'),
            'useTLS' => true,
        ]
    );

    $pusher->trigger('streams', 'stream.started', [
        'message' => 'Hello from direct test'
    ]);

    return 'Direct test sent.';
});

