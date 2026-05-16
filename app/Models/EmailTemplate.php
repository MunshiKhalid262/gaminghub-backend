<?php

// app/Models/EmailTemplate.php
namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Models\Traits\HasUuid;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Models\Traits\Translatable;

class EmailTemplate extends Model
{
    use SoftDeletes, HasUuid, Translatable;

    protected $fillable = ['name', 'subject', 'body', 'is_active', 'updated_by'];
    protected $translatable = ['name', 'subject', 'body'];
}
