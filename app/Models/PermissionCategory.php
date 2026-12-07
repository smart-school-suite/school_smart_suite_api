<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use App\Traits\GeneratesUuid;
class PermissionCategory extends Model
{
    use HasFactory, GeneratesUuid;

    protected $fillable = [
        'key',
        'title',
        'status',
        'description'
    ];

    public $incrementing = false;
    public $table = 'permission_categories';
    public $keyType = 'string';

    public function permission(): HasMany {
        return $this->hasMany(Permission::class);
    }
}
