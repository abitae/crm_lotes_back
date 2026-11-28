<?php

namespace App\Http\Controllers\Api\v1\Cazador;

use App\Http\Controllers\Controller;
use App\Models\Inmopro\Advisor;
use App\Models\Inmopro\Client;
use App\Models\Inmopro\ClientType;
use App\Services\Inmopro\ClientCrmService;
use App\Services\Inmopro\ClientReleaseService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ClientPoolController extends Controller
{
    public function __construct(private ClientReleaseService $releaseService) {}

    public function index(Request $request): JsonResponse
    {
        $search = trim((string) $request->input('search', ''));
        $perPage = min(100, max(1, (int) $request->integer('per_page', 50)));

        $clients = $this->poolQuery()
            ->select(['id', 'name', 'dni', 'phone', 'client_type_id', 'client_status_id', 'city_id', 'last_interaction_at', 'created_at'])
            ->with(['type:id,code,name', 'status:id,code,name,color', 'city:id,name'])
            ->when($search !== '', function (Builder $query) use ($search): void {
                $numeric = preg_replace('/\D+/', '', $search) ?? '';
                $isNumericSearch = $numeric !== '' && preg_match('/[a-záéíóúñ]/iu', $search) !== 1;

                $query->where(function (Builder $nested) use ($isNumericSearch, $numeric, $search): void {
                    if ($isNumericSearch) {
                        $nested->where('phone_normalized', 'like', $numeric.'%')
                            ->orWhere('dni_normalized', 'like', $numeric.'%');

                        return;
                    }

                    $nested->where('name', 'like', '%'.$search.'%');
                });
            })
            ->orderBy('last_interaction_at')
            ->orderBy('id')
            ->cursorPaginate($perPage);

        return response()->json([
            'data' => $clients->getCollection()->map(function (Client $client): array {
                $last = $client->last_interaction_at ?? $client->created_at;

                return [
                    'id' => $client->id,
                    'name' => $client->name,
                    'dni' => $client->dni,
                    'phone' => $client->phone,
                    'client_type' => $client->type ? [
                        'code' => $client->type->code,
                        'name' => $client->type->name,
                    ] : null,
                    'client_status' => $client->status ? [
                        'code' => $client->status->code,
                        'name' => $client->status->name,
                        'color' => $client->status->color,
                    ] : null,
                    'city' => $client->city?->name,
                    'last_interaction_at' => $last?->toIso8601String(),
                    'inactive_days' => $last ? ClientReleaseService::inactiveDays($last) : null,
                ];
            })->all(),
            'meta' => [
                'next_cursor' => $clients->nextCursor()?->encode(),
                'has_more' => $clients->hasMorePages(),
                'per_page' => $clients->perPage(),
            ],
        ]);
    }

    public function claim(Request $request, Client $client): JsonResponse
    {
        /** @var Advisor $advisor */
        $advisor = $request->attributes->get('advisor');
        $claimed = $this->releaseService->claim($client, $advisor, ClientCrmService::SOURCE_CAZADOR);

        return response()->json([
            'message' => 'Cliente tomado. Su historial se conservó.',
            'data' => [
                'id' => $claimed->id,
                'name' => $claimed->name,
                'advisor_id' => $claimed->advisor_id,
            ],
        ]);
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
}
