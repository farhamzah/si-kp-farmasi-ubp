<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class KpPostExamReportLog extends Model
{
    protected $fillable = ['user_id', 'action', 'from_status', 'to_status', 'note'];

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
