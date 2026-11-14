<?php

/*
| The AI request contract (App\Ai\TaskRunner, system plan 8.1).
| run_budget: seconds one run may take, retries and fallback included. A queued
|   job passes a smaller budget so it ends inside the worker's time limit.
| retries: further tries on the same model after an error that can pass
|   (rate limit, overload, time-out, server error). backoff: seconds before each.
| cap_alert: percent of a monthly cap at which the AI screens warn (App\Ai\Caps).
*/
return [
    'run_budget' => (int) env('AI_RUN_BUDGET', 120),
    'retries' => 2,
    'backoff' => [2, 6],
    'cap_alert' => 80,
];
