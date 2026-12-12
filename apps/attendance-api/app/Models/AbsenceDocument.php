<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A doctor's report or other document for an absence reason: a shrunk JPEG, encrypted. */
class AbsenceDocument extends Model
{
    public const UPDATED_AT = null;

    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected $fillable = ['absence_reason_id', 'original_name', 'bytes', 'width', 'height', 'sha256', 'content', 'uploaded_by'];

    protected $hidden = ['content'];

    protected function casts(): array
    {
        return ['absence_reason_id' => 'integer', 'bytes' => 'integer', 'width' => 'integer', 'height' => 'integer', 'uploaded_by' => 'integer'];
    }
}
