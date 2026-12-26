<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A bell notification for one user; see the notifications migration. */
class Notification extends Model
{
    public const UPDATED_AT = null;

    protected $hidden = ["mail_preview", "mail_to", "mail_error"];

    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected $fillable = ['user_id', 'kind', 'title', 'body', 'link', 'group_key', 'count', 'read_at'];

    protected function casts(): array
    {
        return ['user_id' => 'integer', 'count' => 'integer', 'read_at' => 'datetime', 'emailed_at' => 'datetime'];
    }
}
