<?php

/*
| The AI request contract (App\Ai\TaskRunner, system plan 8.1).
| run_budget: seconds one run may take, retries and fallback included. A queued
|   job passes a smaller budget so it ends inside the worker's time limit.
| retries: further tries on the same model after an error that can pass
|   (rate limit, overload, time-out, server error). backoff: seconds before each.
| try_budget: seconds for a Super Admin's "Try" button. It runs inside the page
|   request, so it stays under what a web server or proxy lets a request last
|   (quality review M9); a slower model shows "time ran out" instead of a
|   gateway error while it keeps spending.
| cap_alert: percent of a monthly cap at which the AI screens warn (App\Ai\Caps).
*/
return [
    'run_budget' => (int) env('AI_RUN_BUDGET', 120),
    'try_budget' => 45,
    'retries' => 2,
    'backoff' => [2, 6],
    'cap_alert' => 80,
];
