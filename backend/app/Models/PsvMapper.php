<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A person allowed to use the route learner in the driver app. */
class PsvMapper extends Model
{
    protected $fillable = ['user_id', 'note'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    public static function allows(User $user): bool
    {
        return self::query()->where('user_id', $user->id)->exists();
    }
}
