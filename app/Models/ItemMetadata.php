<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ItemMetadata extends Model
{
    protected $table = 'item_metadata';

    protected $primaryKey = 'item_id';

    public $incrementing = false;

    public $timestamps = false;
}
