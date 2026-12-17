<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A short note on the home page, shared by every device. */
class Note extends Model
{
    protected $fillable = ['body'];
}
