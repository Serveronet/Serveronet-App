<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AuditLog extends Model
{
    public $timestamps = false;

    protected $table = 'audit_log';

    public $fillable = [
        'site_id',
        'event',
        'visitor_id',
        'client_address',
        'success',
        'details_json',
        'created_at',
    ];

}
