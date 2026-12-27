<?php

return [
    'frontend_telemetry_enabled' => (bool) env('FRONTEND_TELEMETRY_ENABLED', false),
    'channel' => (string) env('FRONTEND_TELEMETRY_CHANNEL', 'frontend_vitals'),
];
