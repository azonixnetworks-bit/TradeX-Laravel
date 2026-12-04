<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SecurityIncident extends Model
{
    protected $fillable = [
        'audit_log_id', 'event_type', 'severity', 'status', 'ip_address',
        'summary', 'occurred_at', 'resolved_at', 'resolved_by_admin_id',
        'alert_sent_at', 'alert_error',
    ];

    protected function casts(): array
    {
        return ['occurred_at' => 'datetime', 'resolved_at' => 'datetime', 'alert_sent_at' => 'datetime'];
    }
}
