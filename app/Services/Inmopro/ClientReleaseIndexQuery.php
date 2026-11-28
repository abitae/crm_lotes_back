<?php

namespace App\Services\Inmopro;

use App\Models\Inmopro\Client;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

class ClientReleaseIndexQuery
{
    /**
     * @return Builder<Client>
     */
    public function assigned(Request $request): Builder
    {
        $cutoff = now()->subDays($this->threshold($request));

        return $this->filtered($request, true)
            ->whereNotNull('advisor_id')
            ->where(function (Builder $query) use ($cutoff): void {
                $query->where('last_interaction_at', '<=', $cutoff)
                    ->orWhere(function (Builder $inner) use ($cutoff): void {
                        $inner->whereNull('last_interaction_at')
                            ->where('created_at', '<=', $cutoff);
                    });
            });
    }

    /**
     * @return Builder<Client>
     */
    public function releasable(Request $request): Builder
    {
        return $this->assigned($request)
            ->whereDoesntHave('lots', function (Builder $query): void {
                $query->whereHas('status', function (Builder $status): void {
                    $status->whereIn('code', ClientReleaseService::BLOCKING_LOT_CODES);
                });
            })
            ->whereDoesntHave('preReservations', fn (Builder $query) => $query->vigente());
    }

    /**
     * @return list<int>
     */
    public function releasableIds(Request $request): array
    {
        return $this->releasable($request)
            ->orderBy('id')
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();
    }

    /**
     * @return Builder<Client>
     */
    public function pool(Request $request): Builder
    {
        return $this->filtered($request, false)->whereNull('advisor_id');
    }

    public function threshold(Request $request): int
    {
        $value = (int) $request->input('threshold', 30);

        return in_array($value, ClientReleaseService::THRESHOLDS, true) ? $value : 30;
    }

    /**
     * @return Builder<Client>
     */
    private function filtered(Request $request, bool $includeAdvisorFilters): Builder
    {
        $search = trim((string) $request->input('search', ''));
        $numeric = preg_replace('/\D+/', '', $search) ?? '';

        return Client::query()
            ->when($includeAdvisorFilters && $request->filled('advisor_id'), function (Builder $query) use ($request): void {
                $query->where('advisor_id', $request->integer('advisor_id'));
            })
            ->when($includeAdvisorFilters && $request->filled('team_id'), function (Builder $query) use ($request): void {
                $query->whereHas('advisor', fn (Builder $advisor) => $advisor->where('team_id', $request->integer('team_id')));
            })
            ->when($request->filled('city_id'), fn (Builder $query) => $query->where('city_id', $request->integer('city_id')))
            ->when($request->filled('client_type_id'), fn (Builder $query) => $query->where('client_type_id', $request->integer('client_type_id')))
            ->when($search !== '', function (Builder $query) use ($numeric, $search): void {
                $query->where(function (Builder $nested) use ($numeric, $search): void {
                    $nested->where('name', 'like', '%'.$search.'%');

                    if ($numeric !== '') {
                        $nested->orWhere('phone_normalized', 'like', $numeric.'%')
                            ->orWhere('dni_normalized', 'like', $numeric.'%');
                    }
                });
            });
    }
}
