<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Item extends Model
{
    public function collection(): BelongsTo
    {
        return $this->belongsTo(Collection::class);
    }

    public function metadata(): HasOne
    {
        return $this->hasOne(ItemMetadata::class);
    }
}
