<?php

namespace App\Models;

use Database\Factories\GithubConnectionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class GithubConnection extends Model
{
    /** @use HasFactory<GithubConnectionFactory> */
    use HasFactory;

    protected $fillable = ['name', 'label', 'token', 'is_default'];

    protected function casts(): array
    {
        return [
            'token' => 'encrypted',
            'is_default' => 'boolean',
        ];
    }
}
