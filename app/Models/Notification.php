<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;

class Notification extends Model
{
    use BelongsToBusiness;

    protected $table = 'notifications';

    protected $fillable = ['business_id', 'branch_id', 'user_id', 'type', 'title', 'message', 'link', 'read_at'];

    protected $casts = ['read_at' => 'datetime'];
}
