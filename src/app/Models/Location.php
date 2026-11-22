<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Location extends Model
{
    protected $fillable = ['name', 'variable_symbol_code', 'payment_iban', 'payment_account', 'payment_bank_code'];

    // Layout data is fetched through its own endpoint, not with every location list
    protected $hidden = ['layout_svg', 'layout_image_path'];

    public function owners(): BelongsToMany
    {
        return $this->belongsToMany(User::class);
    }

    public function units(): HasMany
    {
        return $this->hasMany(Unit::class);
    }
}
