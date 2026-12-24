<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A choice that applies to the whole site (spec 0023), such as the theme of the guest pages.
 */
class SiteSetting extends Model
{
    public const GUEST_THEME = 'guest_theme';

    protected $primaryKey = 'key';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = ['key', 'value'];
}
