<?php

namespace App\Models\Inmopro;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ClientAdvisorAssignment extends Model
{
    public const ACTION_RELEASED = 'released';

    public const ACTION_CLAIMED = 'claimed';

    public const ACTION_REASSIGNED = 'reassigned';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'client_id',
        'from_advisor_id',
        'to_advisor_id',
        'action',
        'actor_user_id',
        'actor_advisor_id',
        'source',
        'last_interaction_at',
        'inactive_days',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'last_interaction_at' => 'datetime',
            'inactive_days' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Client, $this>
     */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /**
     * @return BelongsTo<Advisor, $this>
     */
    public function fromAdvisor(): BelongsTo
    {
        return $this->belongsTo(Advisor::class, 'from_advisor_id');
    }

    /**
     * @return BelongsTo<Advisor, $this>
     */
    public function toAdvisor(): BelongsTo
    {
        return $this->belongsTo(Advisor::class, 'to_advisor_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function actorUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }

    /**
     * @return BelongsTo<Advisor, $this>
     */
    public function actorAdvisor(): BelongsTo
    {
        return $this->belongsTo(Advisor::class, 'actor_advisor_id');
    }
}
