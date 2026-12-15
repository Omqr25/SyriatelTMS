<?php

return [
    'skew_seconds' => max(1, (int) env('API_CLOCK_SKEW_SECONDS', 120)),
    'ip_per_minute' => max(1, (int) env('API_IP_PER_MINUTE', 600)),
    'account_per_minute' => max(1, (int) env('API_ACCOUNT_PER_MINUTE', 240)),
    'ticket_per_minute' => max(1, (int) env('API_EXPORT_TICKETS_PER_MINUTE', 30)),
];
