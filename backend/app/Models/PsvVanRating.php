<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A rider's rating of a van, given while near it. One per rider per van per day. */
class PsvVanRating extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['score' => 'integer', 'rated_on' => 'date'];
    }

    public function van(): BelongsTo
    {
        return $this->belongsTo(PsvVan::class, 'psv_van_id');
    }

    public function duty(): BelongsTo
    {
        return $this->belongsTo(PsvDuty::class, 'psv_duty_id');
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'driver_id');
    }

    public function rater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rater_id');
    }
}
