<?php

namespace App\Models\Inmopro;

use App\Models\Meta\MetaConversation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Client extends Model
{
    protected static function booted(): void
    {
        static::creating(function (Client $client): void {
            if ($client->last_interaction_at === null) {
                $client->last_interaction_at = now();
            }
        });

        static::saving(function (Client $client): void {
            $client->phone_normalized = self::normalizeNumericSearchValue($client->phone);
            $client->dni_normalized = self::normalizeNumericSearchValue($client->dni);
        });
    }

    private static function normalizeNumericSearchValue(?string $value): ?string
    {
        $normalized = preg_replace('/\D+/', '', trim((string) $value)) ?? '';

        return $normalized !== '' ? $normalized : null;
    }

    /**
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'dni',
        'phone',
        'email',
        'referred_by',
        'client_type_id',
        'client_status_id',
        'city_id',
        'advisor_id',
        'registered_by_datero_id',
        'last_interaction_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'last_interaction_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<ClientType, $this>
     */
    public function type(): BelongsTo
    {
        return $this->belongsTo(ClientType::class, 'client_type_id');
    }

    /**
     * @return BelongsTo<ClientStatus, $this>
     */
    public function status(): BelongsTo
    {
        return $this->belongsTo(ClientStatus::class, 'client_status_id');
    }

    /**
     * @return BelongsToMany<ClientTag, $this>
     */
    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(ClientTag::class, 'client_client_tag')
            ->withTimestamps();
    }

    /**
     * @return HasMany<ClientStatusChange, $this>
     */
    public function statusChanges(): HasMany
    {
        return $this->hasMany(ClientStatusChange::class, 'client_id')->orderByDesc('created_at');
    }

    /**
     * @return HasMany<ClientCrmEvent, $this>
     */
    public function crmEvents(): HasMany
    {
        return $this->hasMany(ClientCrmEvent::class, 'client_id')->orderByDesc('created_at');
    }

    /**
     * @return HasOne<ClientCrmEvent, $this>
     */
    public function latestCrmEvent(): HasOne
    {
        return $this->hasOne(ClientCrmEvent::class, 'client_id')->latestOfMany();
    }

    /**
     * @return HasMany<ClientAdvisorAssignment, $this>
     */
    public function advisorAssignments(): HasMany
    {
        return $this->hasMany(ClientAdvisorAssignment::class, 'client_id')->orderByDesc('id');
    }

    /**
     * @return BelongsTo<City, $this>
     */
    public function city(): BelongsTo
    {
        return $this->belongsTo(City::class);
    }

    /**
     * @return BelongsTo<Advisor, $this>
     */
    public function advisor(): BelongsTo
    {
        return $this->belongsTo(Advisor::class);
    }

    /**
     * @return BelongsTo<Datero, $this>
     */
    public function registeredByDatero(): BelongsTo
    {
        return $this->belongsTo(Datero::class, 'registered_by_datero_id');
    }

    /**
     * @return HasMany<Lot, $this>
     */
    public function lots(): HasMany
    {
        return $this->hasMany(Lot::class, 'client_id');
    }

    /**
     * @return HasMany<LotPreReservation, $this>
     */
    public function preReservations(): HasMany
    {
        return $this->hasMany(LotPreReservation::class, 'client_id');
    }

    /**
     * @return HasMany<AttentionTicket, $this>
     */
    public function attentionTickets(): HasMany
    {
        return $this->hasMany(AttentionTicket::class, 'client_id');
    }

    /**
     * @return HasMany<AdvisorAgendaEvent, $this>
     */
    public function agendaEvents(): HasMany
    {
        return $this->hasMany(AdvisorAgendaEvent::class, 'client_id');
    }

    /**
     * @return HasMany<AdvisorReminder, $this>
     */
    public function reminders(): HasMany
    {
        return $this->hasMany(AdvisorReminder::class, 'client_id');
    }

    /**
     * @return HasMany<MetaConversation, $this>
     */
    public function metaConversations(): HasMany
    {
        return $this->hasMany(MetaConversation::class, 'client_id');
    }
}
