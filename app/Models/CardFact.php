<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A fact a card rests on: its verified quotes are the card's evidence. */
class CardFact extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];
}
