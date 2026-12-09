<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A self-registration awaiting HR or administrator approval. */
class RegistrationRequest extends Model
{
    public const UPDATED_AT = null;

    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected $fillable = ['employee_id', 'display_name', 'email', 'username', 'password_hash', 'department_id',
        'organisation', 'division', 'status', 'decided_by', 'decided_at', 'decision_note', 'ip_address'];

    protected $hidden = ['password_hash'];

    protected function casts(): array
    {
        return ['department_id' => 'integer', 'decided_at' => 'datetime'];
    }

    public function department()
    {
        return $this->belongsTo(Department::class);
    }
}
