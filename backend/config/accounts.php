<?php

return [
    'disable_dormant' => env('DISABLE_DORMANT_ACCOUNTS', true),
    'idle_days' => 60,
    'login_attempts' => 5,
    'window_minutes' => 15,
    'lock_minutes' => 15,
];
