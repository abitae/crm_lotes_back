import { Head, router } from '@inertiajs/react';
import { useState } from 'react';
import { CrmPage, CrmPageHeader } from '@/components/crm/crm-page';
import Pagination, { type PaginationLink } from '@/components/pagination';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import CrmLayout from '@/layouts/crm/crm-layout';
import type { BreadcrumbItem } from '@/types';

type PoolClient = {
    id: number;
    name: string;
    phone: string | null;
    dni: string | null;
    type: string | null;
    status: string | null;
    city: string | null;
    last_interaction_at: string | null;
    inactive_days: number | null;
};

type Props = {
    clients: {
        data: PoolClient[];
        links: PaginationLink[];
        total: number;
    };
    filters: { search: string };
};

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Clientes', href: '/crm/clients' },
    { title: 'Bolsa', href: '/crm/clients/pool' },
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

export default function CrmClientPool({ clients, filters }: Props) {
    const [claimingId, setClaimingId] = useState<number | null>(null);

    const claim = (client: PoolClient) => {
        if (!window.confirm(`¿Tomar a ${client.name}? El historial del cliente se conserva.`)) {
            return;
        }

        setClaimingId(client.id);
        router.post(
            `/crm/clients/${client.id}/claim`,
            {},
            {
                onFinish: () => setClaimingId(null),
            },
        );
    };

    return (
        <CrmLayout breadcrumbs={breadcrumbs}>
            <Head title="Bolsa de clientes" />
            <CrmPage>
                <CrmPageHeader
                    title="Bolsa de clientes"
                    description="Clientes liberados sin vendedor. Al tomar uno, el historial de seguimiento se conserva y el plazo vuelve a empezar."
                />

                <form method="get" className="flex max-w-md gap-2">
                    <Input name="search" defaultValue={filters.search} placeholder="Nombre, DNI o teléfono" />
                    <Button type="submit" variant="outline">
                        Buscar
                    </Button>
                </form>

                <div className="overflow-x-auto rounded-xl border">
                    <table className="min-w-full text-left text-sm">
                        <thead className="border-b text-xs uppercase tracking-wide text-muted-foreground">
                            <tr>
                                <th className="px-3 py-3">Cliente</th>
                                <th className="px-3 py-3">Última interacción</th>
                                <th className="px-3 py-3">Días</th>
                                <th className="px-3 py-3">Estado</th>
                                <th className="px-3 py-3" />
                            </tr>
                        </thead>
                        <tbody>
                            {clients.data.length === 0 ? (
                                <tr>
                                    <td className="px-3 py-8 text-muted-foreground" colSpan={5}>
                                        No hay clientes en la bolsa.
                                    </td>
                                </tr>
                            ) : (
                                clients.data.map((client) => (
                                    <tr key={client.id} className="border-b last:border-0">
                                        <td className="px-3 py-3">
                                            <div className="font-medium">{client.name}</div>
                                            <div className="text-xs text-muted-foreground">
                                                {client.type ?? 'Sin tipo'}
                                                {client.city ? ` · ${client.city}` : ''}
                                                {client.phone ? ` · ${client.phone}` : ''}
                                            </div>
                                        </td>
                                        <td className="px-3 py-3">{formatWhen(client.last_interaction_at)}</td>
                                        <td className="px-3 py-3">{client.inactive_days ?? '—'}</td>
                                        <td className="px-3 py-3">{client.status ?? 'Sin estado'}</td>
                                        <td className="px-3 py-3 text-right">
                                            <Button
                                                type="button"
                                                size="sm"
                                                disabled={claimingId === client.id}
                                                onClick={() => claim(client)}
                                            >
                                                Tomar
                                            </Button>
                                        </td>
                                    </tr>
                                ))
                            )}
                        </tbody>
                    </table>
                </div>

                <Pagination links={clients.links} />
                <p className="text-xs text-muted-foreground">{clients.total} clientes en la bolsa.</p>
            </CrmPage>
        </CrmLayout>
    );
}
