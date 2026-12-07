<?php

return [
    // Example: {"42":[5,9],"78":"all"}. Empty configuration grants no access.
    'grants' => json_decode((string) env('EXECUTIVE_ANALYTICS_GRANTS', '{}'), true),
];
