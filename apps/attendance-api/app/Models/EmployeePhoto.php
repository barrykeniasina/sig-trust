<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A photo of an employee for the face check at the kiosk. The image is encrypted (see PhotoStore). */
class EmployeePhoto extends Model
{
    public $timestamps = false;

    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected $fillable = ['employee_id', 'registration_request_id', 'status', 'source', 'image', 'sha256',
        'captured_by', 'captured_at', 'reviewed_by', 'reviewed_at', 'review_note'];

    protected $hidden = ['image'];

    protected function casts(): array
    {
        return ['registration_request_id' => 'integer', 'captured_at' => 'datetime', 'reviewed_at' => 'datetime'];
    }
}
