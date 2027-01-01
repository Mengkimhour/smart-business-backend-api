<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One email that the system wants to send. Holds no address, link or text. */
class EmailDelivery extends Model
{
    protected $guarded = ['id'];

    protected $casts = ['started_at' => 'datetime', 'sent_at' => 'datetime'];
}
