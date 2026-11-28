<?php

namespace App\Services\Inmopro;

use App\Models\Inmopro\Advisor;
use App\Models\Inmopro\AdvisorReminder;
use App\Models\Inmopro\Client;
use App\Models\Inmopro\ClientAdvisorAssignment;
use App\Models\Inmopro\ClientStatus;
use App\Models\Inmopro\ClientTag;
use App\Models\Inmopro\LotStatus;
use App\Models\Meta\MetaConversation;
use App\Models\User;
use App\Services\Crm\AdvisorCrmCatalogService;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ClientReleaseService
{
    /**
     * @var list<int>
     */
    public const THRESHOLDS = [30, 60, 90];

    /**
     * @var list<string>
     */
    public const BLOCKING_LOT_CODES = [
        LotStatus::CODE_PRERESERVA,
        LotStatus::CODE_RESERVADO,
        LotStatus::CODE_CUOTAS,
        LotStatus::CODE_TRANSFERIDO,
    ];

    /**
     * @var list<string>
     */
    public const CLAIMABLE_TYPE_CODES = ['PROPIO', 'DATERO'];

    public const REASON_BLOCKING_LOT = 'Tiene un lote en proceso comercial.';

    public const REASON_OPEN_PRE_RESERVATION = 'Tiene una pre-reserva vigente.';

    public const REASON_RECENT = 'Tuvo una interacción dentro del plazo.';

    public const REASON_ALREADY_POOLED = 'El cliente ya está en la bolsa.';

    public function __construct(
        private ClientCrmService $crm,
        private InmoproAuditLogger $audit,
        private AdvisorCrmCatalogService $catalog,
    ) {}

    public static function inactiveDays(CarbonInterface $last): int
    {
        return max(0, (int) floor(abs(now()->diffInSeconds($last)) / 86400));
    }

    public function blockReason(Client $client): ?string
    {
        $hasBlockingLot = $client->lots()->whereHas('status', function (Builder $query): void {
            $query->whereIn('code', self::BLOCKING_LOT_CODES);
        })->exists();

        if ($hasBlockingLot) {
            return self::REASON_BLOCKING_LOT;
        }

        if ($client->preReservations()->vigente()->exists()) {
            return self::REASON_OPEN_PRE_RESERVATION;
        }

        return null;
    }

    /**
     * @return string|null Skip reason. Null when the client was released.
     */
    public function release(Client $client, User $actor, int $thresholdDays): ?string
    {
        $this->assertThreshold($thresholdDays);

        try {
            $this->transfer(
                $client,
                null,
                ClientAdvisorAssignment::ACTION_RELEASED,
                ClientCrmService::SOURCE_INMOPRO,
                $actor,
                null,
                $thresholdDays,
            );

            return null;
        } catch (ClientReleaseSkipped $exception) {
            return $exception->getMessage();
        }
    }

    /**
     * @param  list<int>  $clientIds
     * @return array{released: int, skipped: list<array{id: int, reason: string}>}
     */
    public function releaseMany(array $clientIds, User $actor, int $thresholdDays): array
    {
        $this->assertThreshold($thresholdDays);

        $released = 0;
        $skipped = [];

        foreach (array_values(array_unique(array_map(intval(...), $clientIds))) as $clientId) {
            $client = Client::query()->find($clientId);

            if (! $client) {
                $skipped[] = ['id' => $clientId, 'reason' => 'Cliente no encontrado.'];

                continue;
            }

            $reason = $this->release($client, $actor, $thresholdDays);

            if ($reason === null) {
                $released++;

                continue;
            }

            $skipped[] = ['id' => $clientId, 'reason' => $reason];
        }

        return ['released' => $released, 'skipped' => $skipped];
    }

    public function claim(Client $client, Advisor $advisor, string $source): Client
    {
        return $this->transfer(
            $client,
            $advisor,
            ClientAdvisorAssignment::ACTION_CLAIMED,
            $source,
            null,
            $advisor,
            null,
        );
    }

    public function reassign(Client $client, Advisor $target, ?User $actor, string $source = ClientCrmService::SOURCE_INMOPRO): Client
    {
        return $this->transfer(
            $client,
            $target,
            ClientAdvisorAssignment::ACTION_REASSIGNED,
            $source,
            $actor,
            null,
            null,
        );
    }

    private function assertThreshold(int $thresholdDays): void
    {
        if (! in_array($thresholdDays, self::THRESHOLDS, true)) {
            throw ValidationException::withMessages([
                'threshold' => 'El plazo debe ser 30, 60 o 90 días.',
            ]);
        }
    }

    private function transfer(
        Client $client,
        ?Advisor $target,
        string $action,
        string $source,
        ?User $actorUser,
        ?Advisor $actorAdvisor,
        ?int $thresholdDays,
    ): Client {
        return DB::transaction(function () use ($client, $target, $action, $source, $actorUser, $actorAdvisor, $thresholdDays): Client {
            /** @var Client $locked */
            $locked = Client::query()->lockForUpdate()->findOrFail($client->id);
            $locked->loadMissing(['status', 'tags', 'type']);

            $fromAdvisor = $locked->advisor_id
                ? Advisor::query()->find($locked->advisor_id)
                : null;

            if ($action === ClientAdvisorAssignment::ACTION_RELEASED) {
                $this->assertReleasable($locked, $thresholdDays ?? 30);
            }

            if ($action === ClientAdvisorAssignment::ACTION_CLAIMED) {
                $this->assertClaimable($locked, $target);
            }

            if ($action === ClientAdvisorAssignment::ACTION_REASSIGNED) {
                if (! $target) {
                    throw ValidationException::withMessages([
                        'advisor_id' => 'Selecciona el asesor que recibirá el cliente.',
                    ]);
                }

                if ((int) $locked->advisor_id === (int) $target->id) {
                    return $locked;
                }
            }

            $lastInteraction = $locked->last_interaction_at ?? $locked->created_at;
            $inactiveDays = $lastInteraction ? self::inactiveDays($lastInteraction) : null;

            if ($fromAdvisor) {
                $this->closePendingReminders($locked->id, $fromAdvisor->id);
            }

            if ($target) {
                $this->remapCatalog($locked, $target);
                $locked->advisor_id = $target->id;
            } else {
                $locked->advisor_id = null;
            }

            $locked->save();

            if ($target) {
                MetaConversation::query()
                    ->where('client_id', $locked->id)
                    ->update(['advisor_id' => $target->id]);
            }

            ClientAdvisorAssignment::query()->create([
                'client_id' => $locked->id,
                'from_advisor_id' => $fromAdvisor?->id,
                'to_advisor_id' => $target?->id,
                'action' => $action,
                'actor_user_id' => $actorUser?->id,
                'actor_advisor_id' => $actorAdvisor?->id,
                'source' => $source,
                'last_interaction_at' => $lastInteraction,
                'inactive_days' => $inactiveDays,
            ]);

            $eventAction = match ($action) {
                ClientAdvisorAssignment::ACTION_RELEASED => 'client.released',
                ClientAdvisorAssignment::ACTION_CLAIMED => 'client.claimed',
                default => 'client.reassigned',
            };

            $this->crm->logEvent(
                $locked,
                $eventAction,
                $source,
                $target ?? $fromAdvisor,
                $actorUser,
                [
                    'from_advisor_id' => $fromAdvisor?->id,
                    'from_advisor_name' => $fromAdvisor?->name,
                    'to_advisor_id' => $target?->id,
                    'to_advisor_name' => $target?->name,
                    'last_interaction_at' => $lastInteraction?->toIso8601String(),
                    'inactive_days' => $inactiveDays,
                ],
            );

            $this->audit->recordEvent('clients.'.$action, $locked, [
                'from_advisor_id' => $fromAdvisor?->id,
                'to_advisor_id' => $target?->id,
                'inactive_days' => $inactiveDays,
                'source' => $source,
            ]);

            return $locked->fresh() ?? $locked;
        });
    }

    private function assertReleasable(Client $client, int $thresholdDays): void
    {
        if ($client->advisor_id === null) {
            throw new ClientReleaseSkipped(self::REASON_ALREADY_POOLED);
        }

        $blockReason = $this->blockReason($client);

        if ($blockReason !== null) {
            throw new ClientReleaseSkipped($blockReason);
        }

        $lastInteraction = $client->last_interaction_at ?? $client->created_at;
        $cutoff = now()->subDays($thresholdDays);

        if ($lastInteraction && $lastInteraction->greaterThan($cutoff)) {
            throw new ClientReleaseSkipped(self::REASON_RECENT);
        }
    }

    private function assertClaimable(Client $client, ?Advisor $advisor): void
    {
        if (! $advisor || ! $advisor->is_active) {
            throw ValidationException::withMessages([
                'client' => 'El asesor no está activo.',
            ]);
        }

        if ($client->advisor_id !== null) {
            throw ValidationException::withMessages([
                'client' => 'Otro asesor ya tomó este cliente.',
            ]);
        }

        if (! in_array($client->type?->code, self::CLAIMABLE_TYPE_CODES, true)) {
            throw ValidationException::withMessages([
                'client' => 'Este cliente solo puede reasignarlo un administrador.',
            ]);
        }
    }

    private function closePendingReminders(int $clientId, int $advisorId): void
    {
        AdvisorReminder::query()
            ->where('client_id', $clientId)
            ->where('advisor_id', $advisorId)
            ->whereNull('completed_at')
            ->orderBy('id')
            ->each(function (AdvisorReminder $reminder): void {
                $notes = trim((string) $reminder->notes);
                $reminder->forceFill([
                    'completed_at' => now(),
                    'notes' => $notes === '' ? 'cliente liberado' : $notes.' · cliente liberado',
                ])->save();
            });
    }

    private function remapCatalog(Client $client, Advisor $target): void
    {
        $this->catalog->ensureDefaults($target);

        $code = $client->status?->code ?? 'NUEVO';
        $statusId = ClientStatus::query()
            ->where('advisor_id', $target->id)
            ->where('code', $code)
            ->value('id');

        if ($statusId === null && $code !== 'NUEVO') {
            $statusId = ClientStatus::query()
                ->where('advisor_id', $target->id)
                ->where('code', 'NUEVO')
                ->value('id');
        }

        $client->client_status_id = $statusId;

        $codes = $client->tags->pluck('code')->filter()->values()->all();
        $newTagIds = $codes === []
            ? []
            : ClientTag::query()
                ->where('advisor_id', $target->id)
                ->whereIn('code', $codes)
                ->pluck('id')
                ->all();

        $client->tags()->sync($newTagIds);
    }
}
