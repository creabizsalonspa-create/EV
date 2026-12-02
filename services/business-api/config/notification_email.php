<?php

return [
    // Deployment approval and verified user opt-in are independent requirements.
    'enabled' => (bool) env('NOTIFICATION_EMAIL_ENABLED', false),
    // Separate deployment approval; no incident email is activated by migration.
    'incident_enabled' => (bool) env('NOTIFICATION_INCIDENT_EMAIL_ENABLED', false),
];
