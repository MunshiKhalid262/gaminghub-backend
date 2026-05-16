<?php

namespace App\Models;

use Laravel\Sanctum\PersonalAccessToken as SanctumPersonalAccessToken;
use App\Models\Traits\HasUuid;

class PersonalAccessToken extends SanctumPersonalAccessToken
{
    use HasUuid;
}
