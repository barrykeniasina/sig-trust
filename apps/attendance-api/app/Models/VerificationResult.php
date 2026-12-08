<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class VerificationResult extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected $dateFormat = 'Y-m-d H:i:s.v';

    protected $fillable = ['session_id', 'employee_id', 'verified_at', 'policy_version', 'outcome', 'failure_code', 'credential_ref'];

    protected function casts(): array
    {
        return ['verified_at' => 'datetime'];
    }
}
