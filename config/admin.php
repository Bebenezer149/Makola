<?php

return [
    'bootstrap_email' => strtolower(trim((string) env('ADMIN_BOOTSTRAP_EMAIL', ''))),
    'bootstrap_phone' => preg_replace('/\D+/', '', (string) env('ADMIN_BOOTSTRAP_PHONE', '')),
];
