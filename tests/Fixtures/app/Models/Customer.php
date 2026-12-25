<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphOne;

class Customer extends Model
{
    protected $guarded = [];

    public $timestamps = false;

    protected $casts = [
        'active' => 'boolean',
        'amount' => 'float',
    ];

    public function country(): BelongsTo
    {
        return $this->belongsTo(Country::class);
    }

    public function mainProfile(): BelongsTo
    {
        return $this->belongsTo(Profile::class, 'profile_id');
    }

    public function profile(): HasOne
    {
        return $this->hasOne(Profile::class);
    }

    public function activeProfile(): HasOne
    {
        return $this->hasOne(Profile::class)->where('kind', 'active');
    }

    public function latestProfile(): HasOne
    {
        return $this->hasOne(Profile::class)->latestOfMany();
    }

    public function note(): MorphOne
    {
        return $this->morphOne(Note::class, 'notable');
    }

    public function referrer(): BelongsTo
    {
        return $this->belongsTo(self::class, 'referrer_id');
    }
}
