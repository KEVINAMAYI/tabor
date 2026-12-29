<?php

return [
    // Days before the current trimester ends. Billing keeps its own 21-day lead.
    'prepare_days' => (int) env('FEE_SCHEDULE_PREPARE_DAYS', 45),
    'review_days' => (int) env('FEE_SCHEDULE_REVIEW_DAYS', 30),
];
