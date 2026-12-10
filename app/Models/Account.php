<?php
declare(strict_types=1);
namespace App\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;

final class Account extends Authenticatable
{
    protected $table = 'accounts';
    protected $guarded = ['*'];
    protected $hidden = ['password', 'credential_version'];
    protected $casts = ['credential_version'=>'integer'];

    // Remember-me and recovery are intentionally unavailable.
    public function getRememberTokenName()
    {
        return '';
    }
}
