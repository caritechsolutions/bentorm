<?php

namespace App\Models;

use App\Enums\GatewayType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Gateway extends Model
{
    protected $fillable = [
        'type', 'plugin', 'name', 'config', 'service_area_id', 'priority', 'is_active', 'last_tested_at', 'last_test_result',
    ];

    protected $hidden = ['config'];

    protected function casts(): array
    {
        return [
            'type' => GatewayType::class,
            'config' => 'encrypted:array',
            'priority' => 'integer',
            'is_active' => 'boolean',
            'last_tested_at' => 'datetime',
        ];
    }

    /**
     * {gateway} in a URL is the id, or — for fixed webhook addresses such as /webhooks/payments/stripe — the plugin
     * key, which picks the active gateway of that plugin (highest priority first).
     */
    public function resolveRouteBinding($value, $field = null)
    {
        if ($field === null && is_string($value) && ! ctype_digit($value)) {
            return static::query()->where('plugin', $value)->where('is_active', true)
                ->orderByDesc('priority')->orderBy('id')->first();
        }

        return parent::resolveRouteBinding($value, $field);
    }

    public function serviceArea(): BelongsTo
    {
        return $this->belongsTo(ServiceArea::class);
    }
}
