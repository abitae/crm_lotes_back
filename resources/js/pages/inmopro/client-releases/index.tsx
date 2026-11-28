import { Head, Link, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import Pagination, { type PaginationLink } from '@/components/pagination';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/app-layout';
import type { BreadcrumbItem } from '@/types';

type Option = { id: number; name: string; team_id?: number | null; code?: string };

type ReleaseClient = {
    id: number;
    name: string;
    dni: string | null;
    phone: string | null;
    advisor: { id: number; name: string; team: string | null } | null;
    type: { name: string; code: string } | null;
    status: string | null;
    city: string | null;
    last_interaction_at: string | null;
    inactive_days: number | null;
    last_event: { action: string; source: string; label: string } | null;
    block_reason: string | null;
};

type Paginator = {
    data: ReleaseClient[];
    links: PaginationLink[];
    total: number;
};

type Filters = {
    search: string;
    advisor_id: string | number;
    team_id: string | number;
    city_id: string | number;
    client_type_id: string | number;
};

type Props = {
    tab: 'assigned' | 'pool';
    threshold: number;
    clients: Paginator;
    releasableCount: number;
    filters: Filters;
    advisors: Option[];
    teams: Option[];
    cities: Option[];
    clientTypes: Option[];
    thresholds: number[];
};

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Inmopro', href: '/inmopro/dashboard' },
    { title: 'Liberación', href: '/inmopro/client-releases' },
];

function formatWhen(value: string | null): string {
    if (!value) {
        return '—';
    }

    const date = new Date(value);

    if (Number.isNaN(date.getTime())) {
        return value;
    }

    return date.toLocaleString('es-PE', { dateStyle: 'short', timeStyle: 'short' });
}

function errorText(errors: Record<string, string | string[]> | undefined, key: string): string | null {
    const value = errors?.[key];

    if (!value) {
        return null;
    }

    return Array.isArray(value) ? value[0] : value;
}

export default function ClientReleasesIndex({
    tab,
    threshold,
    clients,
    releasableCount,
    filters,
    advisors,
    teams,
    cities,
    clientTypes,
    thresholds,
}: Props) {
    const pageErrors = usePage().props.errors as Record<string, string | string[]> | undefined;
    const [selected, setSelected] = useState<number[]>([]);
    const [processing, setProcessing] = useState(false);
    const [advisorByClient, setAdvisorByClient] = useState<Record<number, string>>({});

    const selectable = clients.data.filter((client) => !client.block_reason);
    const allSelectableChecked = selectable.length > 0 && selectable.every((client) => selected.includes(client.id));
    const expectedError = errorText(pageErrors, 'expected_count');
    const query = {
        tab,
        threshold: String(threshold),
        search: filters.search ?? '',
        advisor_id: filters.advisor_id ? String(filters.advisor_id) : '',
        team_id: filters.team_id ? String(filters.team_id) : '',
        city_id: filters.city_id ? String(filters.city_id) : '',
        client_type_id: filters.client_type_id ? String(filters.client_type_id) : '',
    };

    const toggleAll = () => {
        setSelected(allSelectableChecked ? [] : selectable.map((client) => client.id));
    };

    const toggleOne = (id: number) => {
        setSelected((current) => (current.includes(id) ? current.filter((item) => item !== id) : [...current, id]));
    };

    const postRelease = (payload: Record<string, unknown>) => {
        setProcessing(true);
        router.post(
            '/inmopro/client-releases',
            { ...query, ...payload },
            {
                preserveScroll: true,
                onFinish: () => {
                    setProcessing(false);
                    setSelected([]);
                },
            },
        );
    };

    const releaseSelected = () => {
        if (selected.length === 0) {
            return;
        }

        if (!window.confirm(`Se liberarán ${selected.length} clientes. El historial se conserva y quedan en la bolsa.`)) {
            return;
        }

        postRelease({ all_matching: false, client_ids: selected });
    };

    const releaseAll = () => {
        if (releasableCount === 0) {
            return;
        }

        if (
            !window.confirm(
                `Se liberarán ${releasableCount} clientes del filtro actual, sin interacción en ${threshold} días. El historial se conserva.`,
            )
        ) {
            return;
        }

        postRelease({ all_matching: true, expected_count: releasableCount });
    };

    const reassign = (clientId: number) => {
        const advisorId = advisorByClient[clientId];

        if (!advisorId) {
            return;
        }

        setProcessing(true);
        router.post(
            `/inmopro/client-releases/${clientId}/reassign`,
            { advisor_id: Number(advisorId) },
            {
                preserveScroll: true,
                onFinish: () => setProcessing(false),
            },
        );
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Liberación de clientes - Inmopro" />
            <div className="space-y-6 p-4 md:p-6">
                <div>
                    <h1 className="text-2xl font-bold tracking-tight text-slate-900">Liberación de clientes</h1>
                    <p className="mt-1 max-w-3xl text-sm text-slate-500">
                        Clientes sin ninguna interacción de CRM, Cazador o WhatsApp en el plazo elegido. Liberarlos los deja en la bolsa
                        y conserva su historial.
                    </p>
                </div>

                <div className="flex gap-2">
                    <Link
                        href={`/inmopro/client-releases?tab=assigned&threshold=${threshold}`}
                        className={`rounded-full px-4 py-2 text-sm font-bold ${tab === 'assigned' ? 'bg-slate-900 text-white' : 'bg-slate-100 text-slate-700'}`}
                    >
                        Por liberar
                    </Link>
                    <Link
                        href="/inmopro/client-releases?tab=pool"
                        className={`rounded-full px-4 py-2 text-sm font-bold ${tab === 'pool' ? 'bg-slate-900 text-white' : 'bg-slate-100 text-slate-700'}`}
                    >
                        Bolsa
                    </Link>
                </div>

                <form method="get" className="grid gap-3 rounded-2xl border border-slate-200 bg-white p-4 md:grid-cols-6">
                    <input type="hidden" name="tab" value={tab} />
                    {tab === 'assigned' ? (
                        <label className="text-sm text-slate-600">
                            Sin interacción
                            <select
                                name="threshold"
                                defaultValue={String(threshold)}
                                className="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2"
                            >
                                {thresholds.map((days) => (
                                    <option key={days} value={days}>
                                        {days} días
                                    </option>
                                ))}
                            </select>
                        </label>
                    ) : null}
                    <label className="text-sm text-slate-600 md:col-span-2">
                        Cliente
                        <input
                            name="search"
                            defaultValue={filters.search}
                            placeholder="Nombre, DNI o teléfono"
                            className="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2"
                        />
                    </label>
                    {tab === 'assigned' ? (
                        <>
                            <label className="text-sm text-slate-600">
                                Vendedor
                                <select
                                    name="advisor_id"
                                    defaultValue={filters.advisor_id ? String(filters.advisor_id) : ''}
                                    className="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2"
                                >
                                    <option value="">Todos</option>
                                    {advisors.map((advisor) => (
                                        <option key={advisor.id} value={advisor.id}>
                                            {advisor.name}
                                        </option>
                                    ))}
                                </select>
                            </label>
                            <label className="text-sm text-slate-600">
                                Equipo
                                <select
                                    name="team_id"
                                    defaultValue={filters.team_id ? String(filters.team_id) : ''}
                                    className="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2"
                                >
                                    <option value="">Todos</option>
                                    {teams.map((team) => (
                                        <option key={team.id} value={team.id}>
                                            {team.name}
                                        </option>
                                    ))}
                                </select>
                            </label>
                        </>
                    ) : null}
                    <label className="text-sm text-slate-600">
                        Ciudad
                        <select
                            name="city_id"
                            defaultValue={filters.city_id ? String(filters.city_id) : ''}
                            className="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2"
                        >
                            <option value="">Todas</option>
                            {cities.map((city) => (
                                <option key={city.id} value={city.id}>
                                    {city.name}
                                </option>
                            ))}
                        </select>
                    </label>
                    <label className="text-sm text-slate-600">
                        Tipo
                        <select
                            name="client_type_id"
                            defaultValue={filters.client_type_id ? String(filters.client_type_id) : ''}
                            className="mt-1 w-full rounded-lg border border-slate-200 px-3 py-2"
                        >
                            <option value="">Todos</option>
                            {clientTypes.map((type) => (
                                <option key={type.id} value={type.id}>
                                    {type.name}
                                </option>
                            ))}
                        </select>
                    </label>
                    <div className="flex items-end">
                        <Button type="submit">Filtrar</Button>
                    </div>
                </form>

                {expectedError ? <p className="text-sm font-medium text-red-600">{expectedError}</p> : null}

                {tab === 'assigned' ? (
                    <div className="flex flex-wrap items-center gap-2">
                        <Button type="button" disabled={processing || selected.length === 0} onClick={releaseSelected}>
                            Liberar seleccionados ({selected.length})
                        </Button>
                        <Button type="button" variant="outline" disabled={processing || releasableCount === 0} onClick={releaseAll}>
                            Liberar todos los filtrados ({releasableCount})
                        </Button>
                    </div>
                ) : null}

                <div className="overflow-x-auto rounded-2xl border border-slate-200 bg-white">
                    <table className="min-w-full text-left text-sm">
                        <thead className="border-b border-slate-100 text-xs uppercase tracking-wide text-slate-500">
                            <tr>
                                {tab === 'assigned' ? (
                                    <th className="px-3 py-3">
                                        <input
                                            type="checkbox"
                                            checked={allSelectableChecked}
                                            onChange={toggleAll}
                                            aria-label="Seleccionar liberables de esta página"
                                        />
                                    </th>
                                ) : null}
                                <th className="px-3 py-3">Cliente</th>
                                <th className="px-3 py-3">Vendedor</th>
                                <th className="px-3 py-3">Última interacción</th>
                                <th className="px-3 py-3">Días</th>
                                <th className="px-3 py-3">Último evento</th>
                                <th className="px-3 py-3">Estado</th>
                                {tab === 'pool' ? <th className="px-3 py-3">Asignar</th> : null}
                            </tr>
                        </thead>
                        <tbody>
                            {clients.data.length === 0 ? (
                                <tr>
                                    <td className="px-3 py-8 text-slate-500" colSpan={tab === 'assigned' ? 7 : 7}>
                                        {tab === 'assigned'
                                            ? 'Ningún cliente cumple el plazo elegido.'
                                            : 'La bolsa no tiene clientes.'}
                                    </td>
                                </tr>
                            ) : (
                                clients.data.map((client) => (
                                    <tr key={client.id} className="border-b border-slate-50 align-top">
                                        {tab === 'assigned' ? (
                                            <td className="px-3 py-3">
                                                <input
                                                    type="checkbox"
                                                    checked={selected.includes(client.id)}
                                                    disabled={Boolean(client.block_reason)}
                                                    onChange={() => toggleOne(client.id)}
                                                    aria-label={`Seleccionar ${client.name}`}
                                                />
                                            </td>
                                        ) : null}
                                        <td className="px-3 py-3">
                                            <Link href={`/inmopro/clients/${client.id}`} className="font-semibold text-slate-900 hover:underline">
                                                {client.name}
                                            </Link>
                                            <div className="text-xs text-slate-500">
                                                {client.type?.name ?? 'Sin tipo'}
                                                {client.city ? ` · ${client.city}` : ''}
                                                {client.phone ? ` · ${client.phone}` : ''}
                                            </div>
                                            {client.block_reason ? (
                                                <div className="mt-1 text-xs font-medium text-amber-700">{client.block_reason}</div>
                                            ) : null}
                                        </td>
                                        <td className="px-3 py-3 text-slate-700">
                                            {client.advisor?.name ?? 'Sin vendedor'}
                                            {client.advisor?.team ? (
                                                <div className="text-xs text-slate-500">{client.advisor.team}</div>
                                            ) : null}
                                        </td>
                                        <td className="px-3 py-3 text-slate-700">{formatWhen(client.last_interaction_at)}</td>
                                        <td className="px-3 py-3 text-slate-700">{client.inactive_days ?? '—'}</td>
                                        <td className="px-3 py-3 text-slate-700">
                                            {client.last_event ? (
                                                <>
                                                    <div>{client.last_event.label}</div>
                                                    <div className="text-xs text-slate-500">
                                                        {client.last_event.action} · {client.last_event.source}
                                                    </div>
                                                </>
                                            ) : (
                                                'Sin eventos'
                                            )}
                                        </td>
                                        <td className="px-3 py-3 text-slate-700">{client.status ?? 'Sin estado'}</td>
                                        {tab === 'pool' ? (
                                            <td className="px-3 py-3">
                                                <div className="flex min-w-56 gap-2">
                                                    <select
                                                        value={advisorByClient[client.id] ?? ''}
                                                        onChange={(event) =>
                                                            setAdvisorByClient((current) => ({
                                                                ...current,
                                                                [client.id]: event.target.value,
                                                            }))
                                                        }
                                                        className="w-full rounded-lg border border-slate-200 px-2 py-1"
                                                        aria-label={`Asesor para ${client.name}`}
                                                    >
                                                        <option value="">Asesor</option>
                                                        {advisors.map((advisor) => (
                                                            <option key={advisor.id} value={advisor.id}>
                                                                {advisor.name}
                                                            </option>
                                                        ))}
                                                    </select>
                                                    <Button
                                                        type="button"
                                                        size="sm"
                                                        disabled={processing || !advisorByClient[client.id]}
                                                        onClick={() => reassign(client.id)}
                                                    >
                                                        Asignar
                                                    </Button>
                                                </div>
                                            </td>
                                        ) : null}
                                    </tr>
                                ))
                            )}
                        </tbody>
                    </table>
                </div>

                <Pagination links={clients.links} />
                <p className="text-xs text-slate-500">{clients.total} clientes en esta vista.</p>
            </div>
        </AppLayout>
    );
}
