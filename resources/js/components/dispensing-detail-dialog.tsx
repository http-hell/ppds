import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { useEffect, useMemo, useState } from 'react';

export interface DispenseHistoryRecord {
    id: number;
    dispense_date: string;
    patient?: { id: number; patient_name: string } | null;
    doctor?: { id: number; doctor_name: string; doctor_license_no: string } | null;
    items: {
        id: number;
        quantity_dispensed: number;
        unit_price: string | null;
        total_price: string | null;
        medicine?: {
            id: number;
            medicine_brand: string;
            generic_name: string;
            dosage_mg: number;
            dosage_form?: string | null;
        } | null;
    }[];
}

function formatTransactionTotal(record: DispenseHistoryRecord): string {
    const total = transactionTotal(record);

    return total === null ? '—' : numberFormat.format(total);
}

export interface PatientDetail {
    id: number;
    patient_name: string;
    created_at: string;
    dispense_records: DispenseHistoryRecord[];
}

export interface DoctorDetail {
    id: number;
    doctor_name: string;
    doctor_license_no: string;
    created_at: string;
    dispense_records: DispenseHistoryRecord[];
}

export interface MedicineHistoryItem {
    id: number;
    quantity_dispensed: number;
    unit_price: string | null;
    total_price: string | null;
    dispense_record?: {
        id: number;
        dispense_date: string;
        patient?: { id: number; patient_name: string } | null;
        doctor?: { id: number; doctor_name: string; doctor_license_no: string } | null;
    } | null;
}

export interface StockMovementDetail {
    id: number;
    created_at: string;
    movement_type: string;
    quantity: number;
    previous_balance: number;
    new_balance: number;
    reason: string;
    remarks: string | null;
    dispense_record_id: number | null;
    user?: { id: number; name: string } | null;
}

export interface MedicineDetail {
    id: number;
    medicine_sku: string;
    medicine_brand: string;
    generic_name: string;
    dosage_mg: number;
    dosage_form: string | null;
    stock_quantity: number;
    unit_price: string;
    dispense_items: MedicineHistoryItem[];
    stock_movements: StockMovementDetail[];
}

export type DispensingDetail =
    | { type: 'patient'; data: PatientDetail }
    | { type: 'doctor'; data: DoctorDetail }
    | { type: 'medicine'; data: MedicineDetail }
    | { type: 'record'; data: DispenseHistoryRecord }
    | null;

interface DispensingDetailDialogProps {
    detail: DispensingDetail;
    onOpenChange: (open: boolean) => void;
}

const numberFormat = new Intl.NumberFormat(undefined, {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
});

function formatAmount(value: string | null | undefined): string {
    return value === null || value === undefined ? '—' : numberFormat.format(Number(value));
}

function transactionTotal(record: DispenseHistoryRecord): number | null {
    if (record.items.some((item) => item.total_price === null || item.total_price === undefined)) {
        return null;
    }

    return record.items.reduce((total, item) => total + Number(item.total_price), 0);
}

function medicineHistoryRecords(medicine: MedicineDetail): DispenseHistoryRecord[] {
    return medicine.dispense_items.flatMap((item) => {
        const record = item.dispense_record;
        if (!record) return [];

        return [
            {
                id: record.id,
                dispense_date: record.dispense_date,
                patient: record.patient,
                doctor: record.doctor,
                items: [
                    {
                        id: item.id,
                        quantity_dispensed: item.quantity_dispensed,
                        unit_price: item.unit_price,
                        total_price: item.total_price,
                        medicine: {
                            id: medicine.id,
                            medicine_brand: medicine.medicine_brand,
                            generic_name: medicine.generic_name,
                            dosage_mg: medicine.dosage_mg,
                            dosage_form: medicine.dosage_form,
                        },
                    },
                ],
            },
        ];
    });
}

function movementLabel(type: string): string {
    switch (type) {
        case 'opening':
            return 'Opening balance';
        case 'manual_in':
            return 'Manual stock in';
        case 'manual_out':
            return 'Manual stock out';
        case 'dispense':
            return 'Dispensing deduction';
        case 'reversal':
            return 'Stock reversal';
        default:
            return type.replaceAll('_', ' ');
    }
}

function reasonLabel(reason: string): string {
    const labels: Record<string, string> = {
        new_purchase: 'New purchase',
        supplier_delivery: 'Supplier delivery',
        returned_stock: 'Returned stock',
        damaged: 'Damaged',
        expired: 'Expired',
        inventory_correction: 'Inventory correction',
        other: 'Other',
    };

    return labels[reason] ?? reason.replaceAll('_', ' ');
}

function StockMovementHistory({ movements }: { movements: StockMovementDetail[] }) {
    const [type, setType] = useState('all');
    const [reason, setReason] = useState('');
    const normalizedReason = reason.trim().toLowerCase();
    const hasFilters = type !== 'all' || normalizedReason !== '';
    const filteredMovements = useMemo(
        () =>
            movements.filter((movement) => {
                const reasonText = `${reasonLabel(movement.reason)} ${movement.remarks ?? ''}`.toLowerCase();

                return (
                    (type === 'all' || movement.movement_type === type) &&
                    (!normalizedReason || reasonText.includes(normalizedReason))
                );
            }),
        [movements, type, normalizedReason],
    );

    return (
        <section className="space-y-3">
            <div className="grid gap-3 md:grid-cols-2">
                <div className="space-y-1">
                    <div className="flex items-center justify-between gap-2">
                        <label htmlFor="stock-history-type" className="text-muted-foreground text-xs font-medium">
                            Movement type
                        </label>
                        {hasFilters && (
                            <button
                                type="button"
                                className="text-muted-foreground hover:text-foreground text-xs underline underline-offset-4"
                                onClick={() => {
                                    setType('all');
                                    setReason('');
                                }}
                            >
                                Clear filters
                            </button>
                        )}
                    </div>
                    <select
                        id="stock-history-type"
                        className="h-9 w-full rounded-md border bg-background px-3 text-sm"
                        value={type}
                        onChange={(event) => setType(event.target.value)}
                    >
                        <option value="all">All movement types</option>
                        <option value="opening">Opening balance</option>
                        <option value="manual_in">Stock In</option>
                        <option value="manual_out">Stock Out</option>
                        <option value="dispense">Dispensing</option>
                        <option value="reversal">Reversal</option>
                    </select>
                </div>
                <div className="space-y-1">
                    <label htmlFor="stock-history-reason" className="text-muted-foreground text-xs font-medium">
                        Reason or remarks
                    </label>
                    <Input
                        id="stock-history-reason"
                        placeholder="Search reason or remarks"
                        value={reason}
                        onChange={(event) => setReason(event.target.value)}
                    />
                </div>
            </div>
            <div className="overflow-x-auto rounded-lg border">
                <table className="w-full min-w-[960px] text-left text-sm">
                    <thead>
                        <tr className="bg-muted/50 text-muted-foreground border-b text-xs font-medium">
                            <th className="px-3 py-2.5">Date</th>
                            <th className="px-3 py-2.5">Movement</th>
                            <th className="px-3 py-2.5 text-right">Qty</th>
                            <th className="px-3 py-2.5 text-right">Previous</th>
                            <th className="px-3 py-2.5 text-right">New balance</th>
                            <th className="px-3 py-2.5">Reason</th>
                            <th className="px-3 py-2.5">Remarks</th>
                            <th className="px-3 py-2.5">Responsible user</th>
                        </tr>
                    </thead>
                    <tbody className="divide-y">
                        {filteredMovements.map((movement) => {
                            const deduction = ['manual_out', 'dispense'].includes(movement.movement_type);
                            return (
                                <tr key={movement.id}>
                                    <td className="text-muted-foreground whitespace-nowrap px-3 py-2.5 text-xs">
                                        {new Date(movement.created_at).toLocaleString()}
                                    </td>
                                    <td className="px-3 py-2.5 font-medium">{movementLabel(movement.movement_type)}</td>
                                    <td
                                        className={`px-3 py-2.5 text-right font-medium tabular-nums ${deduction ? 'text-destructive' : 'text-emerald-700'}`}
                                    >
                                        {deduction ? '−' : '+'}
                                        {movement.quantity.toLocaleString()}
                                    </td>
                                    <td className="px-3 py-2.5 text-right tabular-nums">{movement.previous_balance.toLocaleString()}</td>
                                    <td className="px-3 py-2.5 text-right font-medium tabular-nums">{movement.new_balance.toLocaleString()}</td>
                                    <td className="max-w-56 whitespace-normal px-3 py-2.5">{reasonLabel(movement.reason)}</td>
                                    <td className="max-w-56 whitespace-normal px-3 py-2.5">{movement.remarks || '—'}</td>
                                    <td className="px-3 py-2.5">{movement.user?.name ?? '—'}</td>
                                </tr>
                            );
                        })}
                        {filteredMovements.length === 0 && (
                            <tr>
                                <td colSpan={8} className="text-muted-foreground px-3 py-8 text-center">
                                    {movements.length === 0
                                        ? 'No stock movements have been recorded for this medicine.'
                                        : 'No stock movements match these filters.'}
                                </td>
                            </tr>
                        )}
                    </tbody>
                </table>
            </div>
            <p className="text-muted-foreground text-xs">
                Showing {filteredMovements.length} of {movements.length} stock movements.
            </p>
        </section>
    );
}

function MedicineTable({ record }: { record: DispenseHistoryRecord }) {
    return (
        <div className="overflow-x-auto">
            <table className="w-full min-w-[620px] text-left text-sm">
                <thead>
                    <tr className="bg-muted/50 text-muted-foreground border-b text-xs font-medium">
                        <th className="px-3 py-2">Medicine</th>
                        <th className="px-3 py-2">Strength / form</th>
                        <th className="px-3 py-2 text-right">Qty</th>
                        <th className="px-3 py-2 text-right">Unit price</th>
                        <th className="px-3 py-2 text-right">Line total</th>
                    </tr>
                </thead>
                <tbody className="divide-y">
                    {record.items.map((item) => (
                        <tr key={item.id}>
                            <td className="px-3 py-2.5">
                                <p className="font-medium">{item.medicine?.medicine_brand ?? 'Medicine no longer available'}</p>
                                {item.medicine?.generic_name && <p className="text-muted-foreground text-xs">{item.medicine.generic_name}</p>}
                            </td>
                            <td className="text-muted-foreground px-3 py-2.5">
                                {item.medicine ? `${item.medicine.dosage_mg} mg · ${item.medicine.dosage_form ?? 'Form unavailable'}` : '—'}
                            </td>
                            <td className="px-3 py-2.5 text-right tabular-nums">{item.quantity_dispensed}</td>
                            <td className="px-3 py-2.5 text-right tabular-nums">{formatAmount(item.unit_price)}</td>
                            <td className="px-3 py-2.5 text-right font-medium tabular-nums">{formatAmount(item.total_price)}</td>
                        </tr>
                    ))}
                    {record.items.length === 0 && (
                        <tr>
                            <td colSpan={5} className="text-muted-foreground px-3 py-4 text-center">
                                No medicine line items are available for this transaction.
                            </td>
                        </tr>
                    )}
                </tbody>
            </table>
        </div>
    );
}

function RecordCard({ record, context }: { record: DispenseHistoryRecord; context: 'patient' | 'doctor' | 'medicine' }) {
    const total = transactionTotal(record);

    return (
        <section className="overflow-hidden rounded-lg border">
            <div className="bg-muted/20 flex flex-col gap-2 border-b px-4 py-3 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <h3 className="font-medium">Transaction #{record.id}</h3>
                    <p className="text-muted-foreground text-sm">Dispensed {record.dispense_date}</p>
                </div>
                <div className="text-sm sm:text-right">
                    {context === 'medicine' ? (
                        <div className="space-y-1">
                            <p>
                                Patient:{' '}
                                <span className="font-medium">
                                    {record.patient?.patient_name ?? 'Patient no longer available'}
                                </span>
                            </p>
                            <p>
                                Doctor:{' '}
                                <span className="font-medium">
                                    {record.doctor?.doctor_name ?? 'Doctor no longer available'}
                                </span>
                            </p>
                            {record.doctor?.doctor_license_no && (
                                <p className="text-muted-foreground font-mono text-xs">
                                    {record.doctor.doctor_license_no}
                                </p>
                            )}
                        </div>
                    ) : context === 'patient' ? (
                        <>
                            <p className="text-muted-foreground">Doctor</p>
                            <p className="font-medium">{record.doctor?.doctor_name ?? 'Doctor no longer available'}</p>
                            {record.doctor?.doctor_license_no && (
                                <p className="text-muted-foreground font-mono text-xs">{record.doctor.doctor_license_no}</p>
                            )}
                        </>
                    ) : (
                        <>
                            <p className="text-muted-foreground">Patient</p>
                            <p className="font-medium">{record.patient?.patient_name ?? 'Patient no longer available'}</p>
                            {record.patient && <p className="text-muted-foreground text-xs">Patient #{record.patient.id}</p>}
                        </>
                    )}
                </div>
            </div>
            <MedicineTable record={record} />
            <div className="flex justify-end border-t px-4 py-3 text-sm">
                <span className="text-muted-foreground mr-3">Transaction total</span>
                <span className="font-semibold tabular-nums">{total === null ? '—' : numberFormat.format(total)}</span>
            </div>
        </section>
    );
}

function DispensingHistory({
    records,
    context,
}: {
    records: DispenseHistoryRecord[];
    context: 'patient' | 'doctor' | 'medicine';
}) {
    const [search, setSearch] = useState('');
    const [date, setDate] = useState('');
    const [page, setPage] = useState(1);
    const pageSize = 5;

    const filteredRecords = useMemo(() => {
        const needle = search.trim().toLocaleLowerCase();

        return records.filter((record) => {
            if (date && record.dispense_date !== date) return false;
            if (!needle) return true;

            const searchable = [
                String(record.id),
                record.dispense_date,
                record.patient?.patient_name,
                record.doctor?.doctor_name,
                ...record.items.flatMap((item) => [item.medicine?.medicine_brand, item.medicine?.generic_name]),
            ]
                .filter(Boolean)
                .join(' ')
                .toLocaleLowerCase();

            return searchable.includes(needle);
        });
    }, [date, records, search]);

    const pageCount = Math.max(1, Math.ceil(filteredRecords.length / pageSize));
    const visibleRecords = filteredRecords.slice((page - 1) * pageSize, page * pageSize);

    useEffect(() => {
        setPage(1);
    }, [date, search]);

    return (
        <section className="space-y-4">
            <div className="flex flex-col gap-3 sm:flex-row">
                <Input
                    aria-label="Search dispensing history"
                    placeholder="Search transaction, medicine, or provider"
                    value={search}
                    onChange={(event) => setSearch(event.target.value)}
                />
                <Input
                    aria-label="Filter dispensing history by date"
                    type="date"
                    className="sm:max-w-48"
                    value={date}
                    onChange={(event) => setDate(event.target.value)}
                />
            </div>

            {records.length === 0 ? (
                <div className="rounded-lg border border-dashed px-4 py-8 text-center">
                    <p className="font-medium">No dispensing history</p>
                    <p className="text-muted-foreground mt-1 text-sm">No dispensing transactions are associated with this record.</p>
                </div>
            ) : filteredRecords.length === 0 ? (
                <div className="text-muted-foreground rounded-lg border border-dashed px-4 py-8 text-center text-sm">
                    No transactions match these history filters.
                </div>
            ) : (
                <>
                    <div className="space-y-4">
                        {visibleRecords.map((record) => (
                            <RecordCard key={record.id} record={record} context={context} />
                        ))}
                    </div>
                    <div className="flex items-center justify-between gap-3 text-sm">
                        <p className="text-muted-foreground">
                            Showing {(page - 1) * pageSize + 1}–{Math.min(page * pageSize, filteredRecords.length)} of {filteredRecords.length}
                        </p>
                        {pageCount > 1 && (
                            <div className="flex gap-2">
                                <button
                                    type="button"
                                    className="hover:bg-muted rounded-md border px-3 py-1.5 disabled:opacity-50"
                                    disabled={page === 1}
                                    onClick={() => setPage((current) => current - 1)}
                                >
                                    Previous
                                </button>
                                <button
                                    type="button"
                                    className="hover:bg-muted rounded-md border px-3 py-1.5 disabled:opacity-50"
                                    disabled={page === pageCount}
                                    onClick={() => setPage((current) => current + 1)}
                                >
                                    Next
                                </button>
                            </div>
                        )}
                    </div>
                </>
            )}
        </section>
    );
}

export function DispensingDetailDialog({ detail, onOpenChange }: DispensingDetailDialogProps) {
    const isOpen = detail !== null;
    const medicineRecords = detail?.type === 'medicine' ? medicineHistoryRecords(detail.data) : [];
    const medicineDetailId = detail?.type === 'medicine' ? detail.data.id : null;
    const [medicineHistoryTab, setMedicineHistoryTab] = useState<'stock' | 'dispensing'>('stock');

    useEffect(() => {
        if (medicineDetailId !== null) setMedicineHistoryTab('stock');
    }, [medicineDetailId]);

    return (
        <Dialog open={isOpen} onOpenChange={onOpenChange}>
            <DialogContent className="max-w-5xl gap-5">
                {detail?.type === 'patient' && (
                    <>
                        <DialogHeader className="pr-8">
                            <DialogTitle>Patient details</DialogTitle>
                            <DialogDescription>Patient #{detail.data.id} · complete dispensing history</DialogDescription>
                        </DialogHeader>
                        <section className="rounded-lg border px-4 py-3">
                            <h2 className="text-sm font-semibold">Patient information</h2>
                            <dl className="mt-2 grid gap-3 text-sm sm:grid-cols-2">
                                <div>
                                    <dt className="text-muted-foreground">Name</dt>
                                    <dd className="font-medium">{detail.data.patient_name}</dd>
                                </div>
                                <div>
                                    <dt className="text-muted-foreground">Patient ID</dt>
                                    <dd className="font-medium">#{detail.data.id}</dd>
                                </div>
                                <div>
                                    <dt className="text-muted-foreground">Date added</dt>
                                    <dd className="font-medium">
                                        {new Date(detail.data.created_at).toLocaleDateString(undefined, {
                                            year: 'numeric',
                                            month: 'short',
                                            day: 'numeric',
                                        })}
                                    </dd>
                                </div>
                            </dl>
                        </section>
                        <section className="space-y-3">
                            <div className="flex items-center justify-between gap-3">
                                <h2 className="font-semibold">Dispensing history</h2>
                                <p className="text-muted-foreground text-sm">
                                    {detail.data.dispense_records.length} transaction
                                    {detail.data.dispense_records.length === 1 ? '' : 's'}
                                </p>
                            </div>
                            <DispensingHistory key={detail.data.id} records={detail.data.dispense_records} context="patient" />
                        </section>
                    </>
                )}

                {detail?.type === 'doctor' && (
                    <>
                        <DialogHeader className="pr-8">
                            <DialogTitle>Doctor details</DialogTitle>
                            <DialogDescription>Doctor #{detail.data.id} · complete dispensing activity</DialogDescription>
                        </DialogHeader>
                        <section className="rounded-lg border px-4 py-3">
                            <h2 className="text-sm font-semibold">Doctor information</h2>
                            <dl className="mt-2 grid gap-3 text-sm sm:grid-cols-3">
                                <div>
                                    <dt className="text-muted-foreground">Name</dt>
                                    <dd className="font-medium">{detail.data.doctor_name}</dd>
                                </div>
                                <div>
                                    <dt className="text-muted-foreground">Doctor ID</dt>
                                    <dd className="font-medium">#{detail.data.id}</dd>
                                </div>
                                <div>
                                    <dt className="text-muted-foreground">License number</dt>
                                    <dd className="font-mono font-medium">{detail.data.doctor_license_no}</dd>
                                </div>
                            </dl>
                        </section>
                        <section className="space-y-3">
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <h2 className="font-semibold">Dispensing history</h2>
                                <div className="text-muted-foreground flex gap-4 text-sm">
                                    <span>
                                        {detail.data.dispense_records.length} transaction
                                        {detail.data.dispense_records.length === 1 ? '' : 's'}
                                    </span>
                                    <span>
                                        {detail.data.dispense_records.reduce(
                                            (total, record) =>
                                                total + record.items.reduce((itemTotal, item) => itemTotal + item.quantity_dispensed, 0),
                                            0,
                                        )}{' '}
                                        units dispensed
                                    </span>
                                </div>
                            </div>
                            <DispensingHistory key={detail.data.id} records={detail.data.dispense_records} context="doctor" />
                        </section>
                    </>
                )}

                {detail?.type === 'medicine' && (
                    <>
                        <DialogHeader className="pr-8">
                            <DialogTitle>{detail.data.medicine_brand}</DialogTitle>
                            <DialogDescription>
                                Medicine #{detail.data.id} · SKU {detail.data.medicine_sku}
                            </DialogDescription>
                        </DialogHeader>
                        <section className="rounded-lg border px-4 py-3">
                            <h2 className="text-sm font-semibold">Medicine information</h2>
                            <dl className="mt-2 grid gap-3 text-sm sm:grid-cols-3">
                                <div>
                                    <dt className="text-muted-foreground">Generic name</dt>
                                    <dd className="font-medium">{detail.data.generic_name}</dd>
                                </div>
                                <div>
                                    <dt className="text-muted-foreground">Strength / form</dt>
                                    <dd className="font-medium">
                                        {detail.data.dosage_mg} mg · {detail.data.dosage_form ?? 'Form unavailable'}
                                    </dd>
                                </div>
                                <div>
                                    <dt className="text-muted-foreground">Current stock</dt>
                                    <dd className="font-medium tabular-nums">{detail.data.stock_quantity}</dd>
                                </div>
                                <div>
                                    <dt className="text-muted-foreground">Current unit price</dt>
                                    <dd className="font-medium tabular-nums">{formatAmount(detail.data.unit_price)}</dd>
                                </div>
                                <div>
                                    <dt className="text-muted-foreground">Medicine ID</dt>
                                    <dd className="font-medium">#{detail.data.id}</dd>
                                </div>
                            </dl>
                        </section>
                        <section className="space-y-3">
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <h2 className="font-semibold">Medicine history</h2>
                                <div className="text-muted-foreground flex gap-4 text-sm">
                                    <span>
                                        {medicineHistoryTab === 'stock'
                                            ? `${detail.data.stock_movements.length} movement${detail.data.stock_movements.length === 1 ? '' : 's'}`
                                            : `${medicineRecords.length} transaction${medicineRecords.length === 1 ? '' : 's'}`}
                                    </span>
                                    {medicineHistoryTab === 'dispensing' && (
                                        <span>
                                            {detail.data.dispense_items.reduce(
                                                (total, item) => total + item.quantity_dispensed,
                                                0,
                                            )}{' '}
                                            units dispensed
                                        </span>
                                    )}
                                </div>
                            </div>
                            <div className="flex w-fit gap-1 rounded-md bg-muted p-1" role="tablist" aria-label="Medicine history type">
                                <button
                                    type="button"
                                    role="tab"
                                    aria-selected={medicineHistoryTab === 'stock'}
                                    className={`rounded px-3 py-1.5 text-sm ${medicineHistoryTab === 'stock' ? 'bg-background font-medium shadow-sm' : 'text-muted-foreground hover:text-foreground'}`}
                                    onClick={() => setMedicineHistoryTab('stock')}
                                >
                                    Stock history
                                </button>
                                <button
                                    type="button"
                                    role="tab"
                                    aria-selected={medicineHistoryTab === 'dispensing'}
                                    className={`rounded px-3 py-1.5 text-sm ${medicineHistoryTab === 'dispensing' ? 'bg-background font-medium shadow-sm' : 'text-muted-foreground hover:text-foreground'}`}
                                    onClick={() => setMedicineHistoryTab('dispensing')}
                                >
                                    Dispensing history
                                </button>
                            </div>
                            <div role="tabpanel">
                                {medicineHistoryTab === 'stock' ? (
                                    <StockMovementHistory key={detail.data.id} movements={detail.data.stock_movements} />
                                ) : (
                                    <DispensingHistory
                                        key={detail.data.id}
                                        records={medicineRecords}
                                        context="medicine"
                                    />
                                )}
                            </div>
                        </section>
                    </>
                )}

                {detail?.type === 'record' && (
                    <>
                        <DialogHeader className="pr-8">
                            <DialogTitle>Dispensing transaction #{detail.data.id}</DialogTitle>
                            <DialogDescription>Transaction details and dispensed medicine line items</DialogDescription>
                        </DialogHeader>
                        <section className="rounded-lg border px-4 py-3">
                            <h2 className="text-sm font-semibold">Transaction information</h2>
                            <dl className="mt-2 grid gap-3 text-sm sm:grid-cols-3">
                                <div>
                                    <dt className="text-muted-foreground">Transaction ID</dt>
                                    <dd className="font-medium">#{detail.data.id}</dd>
                                </div>
                                <div>
                                    <dt className="text-muted-foreground">Dispensing date</dt>
                                    <dd className="font-medium">{detail.data.dispense_date}</dd>
                                </div>
                                <div>
                                    <dt className="text-muted-foreground">Patient</dt>
                                    <dd className="font-medium">{detail.data.patient?.patient_name ?? 'Patient no longer available'}</dd>
                                    {detail.data.patient && <dd className="text-muted-foreground text-xs">Patient #{detail.data.patient.id}</dd>}
                                </div>
                            </dl>
                            <div className="mt-3 border-t pt-3 text-sm">
                                <p className="text-muted-foreground">Doctor</p>
                                <p className="font-medium">{detail.data.doctor?.doctor_name ?? 'Doctor no longer available'}</p>
                                {detail.data.doctor?.doctor_license_no && (
                                    <p className="text-muted-foreground font-mono text-xs">License {detail.data.doctor.doctor_license_no}</p>
                                )}
                            </div>
                        </section>
                        <section className="space-y-3">
                            <h2 className="font-semibold">Dispensed medicines</h2>
                            <div className="overflow-hidden rounded-lg border">
                                <MedicineTable record={detail.data} />
                                <div className="flex justify-end border-t px-4 py-3 text-sm">
                                    <span className="text-muted-foreground mr-3">Transaction total</span>
                                    <span className="font-semibold tabular-nums">{formatTransactionTotal(detail.data)}</span>
                                </div>
                            </div>
                        </section>
                    </>
                )}
            </DialogContent>
        </Dialog>
    );
}
