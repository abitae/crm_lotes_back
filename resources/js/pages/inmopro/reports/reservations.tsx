import { router } from '@inertiajs/react';
import { projectOptionLabel } from '@/components/inmopro/reports/IncludeInactiveProjectsField';
import { ReportDateFilters } from '@/components/inmopro/reports/ReportDateFilters';
import { ReportPageShell } from '@/components/inmopro/reports/ReportPageShell';
import Pagination, { type PaginationLink } from '@/components/pagination';
import { formatDate } from '@/lib/date';
import { formatPen } from '@/lib/report-utils';

type ReservationRow = {
    client_name?: string | null;
    advance?: number;
    price?: number;
    project_name?: string | null;
    block?: string | null;
    number?: string | number | null;
    status_name?: string | null;
    advisor_name?: string | null;
    team_name?: string | null;
    contract_date?: string | null;
    payment_limit_date?: string | null;
};

type PaginationState = {
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    links: PaginationLink[];
};

const columns = [
    'Cliente',
    'Adelanto',
    'Monto',
    'Proyecto',
    'MZ',
    'Lote',
    'Estado',
    'Asesor',
    'Grupo',
    'F. contrato',
    'F. límite',
];

export default function ReservationsReport({
    title,
    description,
    criteriaNote,
    filters,
    rows,
    pagination,
    generatedAt,
    exportBaseUrl,
    projects,
    teams,
}: {
    title: string;
    description: string;
    criteriaNote?: string;
    filters: Record<string, string | number | boolean | null>;
    rows: ReservationRow[];
    pagination: PaginationState | null;
    generatedAt: string;
    exportBaseUrl: string;
    projects: { id: number; name: string; is_active?: boolean }[];
    teams: { id: number; name: string }[];
}) {
    const rangeStart =
        pagination && pagination.total > 0
            ? (pagination.current_page - 1) * pagination.per_page + 1
            : 0;
    const rangeEnd = pagination
        ? Math.min(pagination.current_page * pagination.per_page, pagination.total)
        : rows.length;

    return (
        <ReportPageShell title={title} description={description} criteriaNote={criteriaNote} generatedAt={generatedAt} exportBaseUrl={exportBaseUrl} exportQuery={filters}>
            <ReportDateFilters
                basePath="/inmopro/reports/reservations"
                filters={filters}
                extraFields={{
                    include_prereserva: filters.include_prereserva ? '1' : '0',
                    per_page: filters.per_page ?? 20,
                }}
            >
                <select name="team_id" defaultValue={String(filters.team_id ?? '')} className="rounded-xl border px-3 py-2 text-sm">
                    <option value="">Todos los equipos</option>
                    {teams.map((t) => (
                        <option key={t.id} value={t.id}>{t.name}</option>
                    ))}
                </select>
                <select name="project_id" defaultValue={String(filters.project_id ?? '')} className="rounded-xl border px-3 py-2 text-sm">
                    <option value="">Todos los proyectos</option>
                    {projects.map((p) => (
                        <option key={p.id} value={p.id}>{projectOptionLabel(p)}</option>
                    ))}
                </select>
                <label className="flex items-center gap-2 text-sm">
                    <input type="checkbox" name="include_prereserva" value="1" defaultChecked={Boolean(filters.include_prereserva)} />
                    Incluir pre-reservas
                </label>
            </ReportDateFilters>

            <div className="overflow-hidden rounded-2xl border bg-card shadow-sm">
                <div className="overflow-x-auto">
                    <table className="w-full min-w-[880px] table-auto text-xs">
                        <thead>
                            <tr className="border-b bg-muted/60 text-left text-[11px] font-semibold tracking-wide text-muted-foreground uppercase">
                                {columns.map((heading) => (
                                    <th key={heading} className="px-2 py-1.5 whitespace-nowrap">
                                        {heading}
                                    </th>
                                ))}
                            </tr>
                        </thead>
                        <tbody>
                            {rows.length === 0 ? (
                                <tr>
                                    <td colSpan={columns.length} className="px-3 py-6 text-center text-muted-foreground">
                                        Sin registros para los filtros aplicados.
                                    </td>
                                </tr>
                            ) : (
                                rows.map((row, i) => (
                                    <tr key={i} className="border-b last:border-0 hover:bg-muted/30">
                                        <td className="max-w-40 truncate px-2 py-1 font-medium" title={row.client_name ?? undefined}>
                                            {row.client_name ?? '—'}
                                        </td>
                                        <td className="px-2 py-1 text-right whitespace-nowrap">{formatPen(row.advance ?? 0)}</td>
                                        <td className="px-2 py-1 text-right font-medium whitespace-nowrap">{formatPen(row.price ?? 0)}</td>
                                        <td className="max-w-36 truncate px-2 py-1" title={row.project_name ?? undefined}>
                                            {row.project_name ?? '—'}
                                        </td>
                                        <td className="px-2 py-1">{row.block ?? '—'}</td>
                                        <td className="px-2 py-1">{row.number ?? '—'}</td>
                                        <td className="px-2 py-1 whitespace-nowrap">{row.status_name ?? '—'}</td>
                                        <td className="max-w-32 truncate px-2 py-1" title={row.advisor_name ?? undefined}>
                                            {row.advisor_name ?? '—'}
                                        </td>
                                        <td className="max-w-28 truncate px-2 py-1" title={row.team_name ?? undefined}>
                                            {row.team_name ?? '—'}
                                        </td>
                                        <td className="px-2 py-1 whitespace-nowrap">
                                            {row.contract_date ? formatDate(row.contract_date) : '—'}
                                        </td>
                                        <td className="px-2 py-1 whitespace-nowrap">
                                            {row.payment_limit_date ? formatDate(row.payment_limit_date) : '—'}
                                        </td>
                                    </tr>
                                ))
                            )}
                        </tbody>
                    </table>
                </div>

                {pagination ? (
                    <div className="flex flex-col gap-2 border-t bg-muted/20 px-3 py-2 text-xs text-muted-foreground sm:flex-row sm:items-center sm:justify-between">
                        <div className="flex items-center gap-3">
                            <span>
                                {rangeStart}–{rangeEnd} de {pagination.total}
                            </span>
                            <label className="flex items-center gap-1.5">
                                Filas
                                <select
                                    value={pagination.per_page}
                                    className="h-7 rounded-md border bg-background px-1.5 text-xs text-foreground"
                                    onChange={(event) =>
                                        router.get(
                                            '/inmopro/reports/reservations',
                                            {
                                                ...filters,
                                                per_page: event.target.value,
                                                page: 1,
                                            },
                                            { preserveScroll: true },
                                        )
                                    }
                                >
                                    {[20, 40, 80].map((size) => (
                                        <option key={size} value={size}>
                                            {size}
                                        </option>
                                    ))}
                                </select>
                            </label>
                        </div>
                        <div className="flex items-center gap-3 self-end sm:self-auto">
                            <span>
                                Página {pagination.current_page} de {pagination.last_page}
                            </span>
                            <Pagination links={pagination.links} className="justify-end" />
                        </div>
                    </div>
                ) : null}
            </div>
        </ReportPageShell>
    );
}
