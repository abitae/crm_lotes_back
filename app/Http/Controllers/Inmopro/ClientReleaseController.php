<?php

namespace App\Http\Controllers\Inmopro;

use App\Http\Controllers\Controller;
use App\Http\Requests\Inmopro\ReassignReleasedClientRequest;
use App\Http\Requests\Inmopro\ReleaseClientsRequest;
use App\Models\Inmopro\Advisor;
use App\Models\Inmopro\City;
use App\Models\Inmopro\Client;
use App\Models\Inmopro\ClientType;
use App\Models\Inmopro\Team;
use App\Models\User;
use App\Services\Inmopro\ClientReleaseIndexQuery;
use App\Services\Inmopro\ClientReleaseService;
use App\Support\ClientPhoneGuard;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ClientReleaseController extends Controller
{
    public function __construct(
        private ClientReleaseIndexQuery $indexQuery,
        private ClientReleaseService $releaseService,
    ) {}

    public function index(Request $request): Response
    {
        $tab = $request->input('tab') === 'pool' ? 'pool' : 'assigned';
        $threshold = $this->indexQuery->threshold($request);
        $perPage = min(50, max(10, (int) $request->integer('per_page', 20)));

        $query = $tab === 'pool'
            ? $this->indexQuery->pool($request)
            : $this->indexQuery->assigned($request);

        $clients = $query
            ->with([
                'advisor:id,name,team_id',
                'advisor.team:id,name',
                'type:id,name,code',
                'status:id,name',
                'city:id,name',
                'latestCrmEvent',
            ])
            ->withExists([
                'lots as has_blocking_lot' => function ($lots): void {
                    $lots->whereHas('status', function ($status): void {
                        $status->whereIn('code', ClientReleaseService::BLOCKING_LOT_CODES);
                    });
                },
                'preReservations as has_open_pre_reservation' => fn ($preReservations) => $preReservations->vigente(),
            ])
            ->orderBy('last_interaction_at')
            ->orderBy('id')
            ->paginate($perPage)
            ->withQueryString()
            ->through(fn (Client $client): array => $this->row($client, $tab));

        return Inertia::render('inmopro/client-releases/index', [
            'tab' => $tab,
            'threshold' => $threshold,
            'clients' => $clients,
            'releasableCount' => $tab === 'assigned' ? $this->indexQuery->releasable($request)->count() : 0,
            'filters' => [
                'search' => (string) $request->input('search', ''),
                'advisor_id' => $request->input('advisor_id', ''),
                'team_id' => $request->input('team_id', ''),
                'city_id' => $request->input('city_id', ''),
                'client_type_id' => $request->input('client_type_id', ''),
            ],
            'advisors' => Advisor::query()->where('is_active', true)->orderBy('name')->get(['id', 'name', 'team_id']),
            'teams' => Team::query()->orderBy('name')->get(['id', 'name']),
            'cities' => City::query()->orderBy('name')->get(['id', 'name']),
            'clientTypes' => ClientType::query()->orderBy('name')->get(['id', 'name', 'code']),
            'thresholds' => ClientReleaseService::THRESHOLDS,
        ]);
    }

    public function store(ReleaseClientsRequest $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        if ($request->boolean('all_matching')) {
            $ids = $this->indexQuery->releasableIds($request);

            if (count($ids) !== $request->integer('expected_count')) {
                throw ValidationException::withMessages([
                    'expected_count' => 'El listado cambió. Actualiza la página y vuelve a confirmar.',
                ]);
            }
        } else {
            $ids = array_map(intval(...), $request->input('client_ids', []));
        }

        $result = $this->releaseService->releaseMany($ids, $user, $request->integer('threshold'));

        return back()->with('success', $this->releaseMessage($result));
    }

    public function reassign(ReassignReleasedClientRequest $request, Client $client): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $target = Advisor::query()->findOrFail($request->integer('advisor_id'));

        $this->releaseService->reassign($client, $target, $user);

        return back()->with('success', 'Cliente asignado a '.$target->name.'.');
    }

    /**
     * @param  array{released: int, skipped: list<array{id: int, reason: string}>}  $result
     */
    private function releaseMessage(array $result): string
    {
        $released = $result['released'];

        if ($released === 0 && $result['skipped'] === []) {
            return 'No había clientes para liberar.';
        }

        $text = $released === 1
            ? 'Se liberó 1 cliente. El historial se conservó.'
            : "Se liberaron {$released} clientes. El historial se conservó.";

        if ($result['skipped'] === []) {
            return $text;
        }

        $reasons = collect($result['skipped'])->pluck('reason')->unique()->take(3)->implode(' ');

        return $text.' Se omitieron '.count($result['skipped']).'. '.$reasons;
    }

    /**
     * @return array<string, mixed>
     */
    private function row(Client $client, string $tab): array
    {
        $lastInteraction = $client->last_interaction_at ?? $client->created_at;
        $blockReason = null;

        if ($tab === 'assigned') {
            if ($client->getAttribute('has_blocking_lot')) {
                $blockReason = ClientReleaseService::REASON_BLOCKING_LOT;
            } elseif ($client->getAttribute('has_open_pre_reservation')) {
                $blockReason = ClientReleaseService::REASON_OPEN_PRE_RESERVATION;
            }
        }

        return [
            'id' => $client->id,
            'name' => $client->name,
            'dni' => $client->dni,
            'phone' => ClientPhoneGuard::visible($client->phone),
            'advisor' => $client->advisor ? [
                'id' => $client->advisor->id,
                'name' => $client->advisor->name,
                'team' => $client->advisor->team?->name,
            ] : null,
            'type' => $client->type ? [
                'name' => $client->type->name,
                'code' => $client->type->code,
            ] : null,
            'status' => $client->status?->name,
            'city' => $client->city?->name,
            'last_interaction_at' => $lastInteraction?->toIso8601String(),
            'inactive_days' => $lastInteraction ? ClientReleaseService::inactiveDays($lastInteraction) : null,
            'last_event' => $client->latestCrmEvent ? [
                'action' => $client->latestCrmEvent->action,
                'source' => $client->latestCrmEvent->source,
                'label' => $client->latestCrmEvent->label,
            ] : null,
            'block_reason' => $blockReason,
        ];
    }
}
