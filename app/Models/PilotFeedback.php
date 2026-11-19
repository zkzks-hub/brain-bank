<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One person's answers about a pilot they took part in (S12 part 2;
 * App\Pilot\Feedback::QUESTIONS, docs/PILOT.md "Feedback").
 */
class PilotFeedback extends Model
{
    protected $table = 'pilot_feedback';

    protected $guarded = ['id'];
}
