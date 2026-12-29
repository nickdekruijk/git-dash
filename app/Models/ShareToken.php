<?php

namespace App\Models;

use Database\Factories\ShareTokenFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class ShareToken extends Model
{
    /** @use HasFactory<ShareTokenFactory> */
    use HasFactory;

    protected $fillable = ['token', 'connection', 'repository', 'label'];
}
