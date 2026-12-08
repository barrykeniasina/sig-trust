<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LeaveRecord extends Model
{
    protected $table = 'leave_and_duty';

    public const UPDATED_AT = null;

    protected $dateFormat = 'Y-m-d H:i:s.v';

    public const CATEGORIES = ['annual', 'sick', 'official_duty', 'remote', 'other'];

    protected $fillable = ['employee_id', 'start_date', 'end_date', 'category', 'approval_reference', 'created_by'];

    protected function casts(): array
    {
        return ['start_date' => 'date', 'end_date' => 'date'];
    }

    public function employee()
    {
        return $this->belongsTo(Employee::class, 'employee_id', 'employee_id');
    }
}
