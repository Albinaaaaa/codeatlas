<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property list<array{path:string,size:int,sha256:string}> $manifest
 * @property list<int> $received
 * @property Carbon $expires_at
 */
class RepositoryUpload extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['manifest' => 'array', 'received' => 'array', 'expires_at' => 'datetime'];
    }
}
