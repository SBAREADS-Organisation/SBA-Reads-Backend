<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** An ISBN bought by SBA Reads, given to one paperback when the author asks for one. */
class PrintIsbn extends Model
{
    protected $fillable = ['isbn', 'print_edition_id', 'assigned_at'];

    protected $casts = ['assigned_at' => 'datetime'];
}
