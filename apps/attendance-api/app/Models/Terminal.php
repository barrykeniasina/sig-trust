<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class Terminal extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected $fillable = ['site_id', 'name', 'token_hash', 'status', 'last_seen_at'];

    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return ['last_seen_at' => 'datetime', 'site_id' => 'integer'];
    }

    public function site()
    {
        return $this->belongsTo(Site::class)->withTrashed();
    }

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }
}
