<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WebsiteLead extends Model
{
    public const OPEN_STATUSES = ['NEW', 'IN_PROGRESS'];

    public const STATUSES = [...self::OPEN_STATUSES, 'COMPLETED', 'NO_INTEREST'];

    protected $guarded = ['id'];

    protected $hidden = ['mail_payload', 'payload_hash', 'mail_provider_message_id'];

    protected function casts(): array
    {
        return ['is_test' => 'boolean', 'consent' => 'boolean', 'submitted_at' => 'immutable_datetime',
            'revision' => 'integer', 'customer_id' => 'integer',
            'mail_payload' => 'encrypted:array', 'mail_available_at' => 'immutable_datetime',
            'mail_started_at' => 'immutable_datetime', 'mail_accepted_at' => 'immutable_datetime',
            'mail_attempts' => 'integer', 'mail_connection_revision' => 'integer'];
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assignee_user_id');
    }
}
