<?php

namespace App\Http\Controllers\Crm;

use App\Http\Controllers\Controller;
use App\Models\Inmopro\Advisor;
use App\Models\Inmopro\Client;
use App\Models\Inmopro\ClientType;
use App\Services\Inmopro\ClientCrmService;
use App\Services\Inmopro\ClientReleaseService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class ClientPoolController extends Controller
{
    public function __construct(private ClientReleaseService $releaseService) {}

    public function index(Request $request): Response
    {
        $search = trim((string) $request->input('search', ''));

        $clients = $this->poolQuery()
            ->with(['type:id,name,code', 'city:id,name', 'status:id,name'])
            ->when($search !== '', function (Builder $query) use ($search): void {
                $this->applySearch($query, $search);
            })
            ->orderBy('last_interaction_at')
            ->orderBy('name')
            ->paginate(20)
            ->withQueryString()
            ->through(fn (Client $client): array => [
                'id' => $client->id,
                'name' => $client->name,
                'phone' => $client->phone,
                'dni' => $client->dni,
                'type' => $client->type?->name,
                'status' => $client->status?->name,
                'city' => $client->city?->name,
                'last_interaction_at' => ($client->last_interaction_at ?? $client->created_at)?->toIso8601String(),
                'inactive_days' => ($client->last_interaction_at ?? $client->created_at)
                    ? ClientReleaseService::inactiveDays($client->last_interaction_at ?? $client->created_at)
                    : null,
            ]);

        return Inertia::render('crm/clients/pool', [
            'clients' => $clients,
            'filters' => ['search' => $search],
        ]);
    }

    public function claim(Request $request, Client $client): RedirectResponse
    {
        /** @var Advisor $advisor */
        $advisor = $request->user('advisor');

        $this->releaseService->claim($client, $advisor, ClientCrmService::SOURCE_CRM);

        return redirect()
            ->route('crm.clients.show', $client)
            ->with('success', 'Cliente tomado. Su historial se conservó.');
    }

    /**
     * @return Builder<Client>
     */
    private function poolQuery(): Builder
    {
        return Client::query()
            ->whereNull('advisor_id')
            ->whereIn('client_type_id', ClientType::query()->whereIn('code', ClientReleaseService::CLAIMABLE_TYPE_CODES)->select('id'));
    }

    /**
     * @param  Builder<Client>  $query
     */
    private function applySearch(Builder $query, string $term): void
    {
        $numeric = preg_replace('/\D+/', '', $term) ?? '';
        $isNumericSearch = $numeric !== '' && preg_match('/[a-záéíóúñ]/iu', $term) !== 1;

        $query->where(function (Builder $nested) use ($isNumericSearch, $numeric, $term): void {
            if ($isNumericSearch) {
                $nested->where('phone_normalized', 'like', $numeric.'%')
                    ->orWhere('dni_normalized', 'like', $numeric.'%');

                return;
            }

            $nested->where('name', 'like', '%'.$term.'%');
        });
    }
}
