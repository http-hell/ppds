import { DispensingDetailDialog, type DoctorDetail } from '@/components/dispensing-detail-dialog';
import {
    AlertDialog,
    AlertDialogAction,
    AlertDialogCancel,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogFooter,
    AlertDialogHeader,
    AlertDialogTitle,
} from '@/components/ui/alert-dialog';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/app-layout';
import type { SharedData } from '@/types';
import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { Pencil, Search, Trash2, UserPlus } from 'lucide-react';
import { useState, type FormEvent } from 'react';

type Doctor = DoctorDetail;

interface PaginationLink {
    url: string | null;
    label: string;
    active: boolean;
}

interface DoctorPage {
    data: Doctor[];
    current_page: number;
    last_page: number;
    total: number;
    from: number | null;
    links: PaginationLink[];
}

interface DoctorIndexProps {
    doctors: DoctorPage;
    search: string;
}

export default function DoctorIndex({ doctors, search }: DoctorIndexProps) {
    const [query, setQuery] = useState(search);
    const [deleteTarget, setDeleteTarget] = useState<Doctor | null>(null);
    const [detailTarget, setDetailTarget] = useState<Doctor | null>(null);
    const { flash } = usePage<SharedData>().props;
    const { delete: destroy, processing: deleting } = useForm();

    function submitSearch(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        router.get(route('doctors.index'), { search: query }, { preserveState: true, replace: true });
    }

    function confirmDelete(doctor: Doctor) {
        setDeleteTarget(doctor);
    }

    function handleDelete() {
        if (!deleteTarget) return;
        destroy(route('doctors.destroy', deleteTarget.id), {
            onSuccess: () => setDeleteTarget(null),
            onError: () => setDeleteTarget(null),
        });
    }

    return (
        <AppLayout breadcrumbs={[{ title: 'Doctor Management', href: route('doctors.index') }]}>
            <Head title="Doctor Management" />

            <AlertDialog
                open={deleteTarget !== null}
                onOpenChange={(open) => {
                    if (!open) setDeleteTarget(null);
                }}
            >
                <AlertDialogContent>
                    <AlertDialogHeader>
                        <AlertDialogTitle>Delete doctor?</AlertDialogTitle>
                        <AlertDialogDescription>
                            <strong>{deleteTarget?.doctor_name}</strong> (License: {deleteTarget?.doctor_license_no}) will be removed from active
                            lists. Their dispensing history will be preserved. This action can be undone by an administrator from the database.
                        </AlertDialogDescription>
                    </AlertDialogHeader>
                    <AlertDialogFooter>
                        <AlertDialogCancel disabled={deleting}>Cancel</AlertDialogCancel>
                        <AlertDialogAction
                            onClick={handleDelete}
                            disabled={deleting}
                            className="bg-destructive text-destructive-foreground hover:bg-destructive/90"
                        >
                            {deleting ? 'Deleting…' : 'Delete doctor'}
                        </AlertDialogAction>
                    </AlertDialogFooter>
                </AlertDialogContent>
            </AlertDialog>
            <DispensingDetailDialog
                detail={detailTarget ? { type: 'doctor', data: detailTarget } : null}
                onOpenChange={(open) => {
                    if (!open) setDetailTarget(null);
                }}
            />

            <main className="ppds-page">
                <div className="ppds-page-heading">
                    <div>
                        <p className="text-primary text-sm font-medium">Prescribers</p>
                        <h1 className="mt-1 text-2xl font-semibold tracking-tight">Doctor Management</h1>
                        <p className="text-muted-foreground mt-1 text-sm">Add, update, or remove prescribing doctors from the system.</p>
                    </div>
                    <Button asChild>
                        <Link href={route('doctors.create')}>
                            <UserPlus /> Add doctor
                        </Link>
                    </Button>
                </div>

                <Card>
                    <CardContent className="px-4 pt-4 pb-4 sm:px-5 sm:pb-5">
                        {flash.success && (
                            <div
                                role="status"
                                className="mb-5 rounded-md border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm font-medium text-emerald-900"
                            >
                                {flash.success}
                            </div>
                        )}

                        <form onSubmit={submitSearch} className="mb-4 flex flex-col gap-3 sm:flex-row">
                            <div className="relative min-w-0 flex-1">
                                <Search className="text-muted-foreground absolute top-1/2 left-3 size-4 -translate-y-1/2" aria-hidden="true" />
                                <Input
                                    aria-label="Search doctors"
                                    className="pl-9"
                                    placeholder="Search by name or license number"
                                    value={query}
                                    onChange={(e) => setQuery(e.target.value)}
                                />
                            </div>
                            <Button type="submit" variant="outline">
                                Search
                            </Button>
                            {search && (
                                <Button
                                    type="button"
                                    variant="ghost"
                                    onClick={() => {
                                        setQuery('');
                                        router.get(route('doctors.index'), {}, { preserveState: true, replace: true });
                                    }}
                                >
                                    Clear
                                </Button>
                            )}
                        </form>

                        {doctors.data.length === 0 ? (
                            <div className="ppds-empty-state">
                                <h2 className="font-medium">{search ? 'No matching doctors' : 'No doctors yet'}</h2>
                                <p className="text-muted-foreground mx-auto mt-1 max-w-md text-sm">
                                    {search
                                        ? 'Try a different name or license number.'
                                        : 'Add your first prescribing doctor to include them in dispensing records.'}
                                </p>
                                {!search && (
                                    <Button className="mt-5" asChild>
                                        <Link href={route('doctors.create')}>
                                            <UserPlus /> Add first doctor
                                        </Link>
                                    </Button>
                                )}
                            </div>
                        ) : (
                            <>
                                <div className="overflow-x-auto">
                                    <table className="w-full min-w-[760px] text-left text-sm">
                                        <thead>
                                            <tr className="bg-muted/50 text-muted-foreground border-b text-[11px] font-semibold">
                                                <th className="px-3 py-3">#</th>
                                                <th className="px-3 py-3">Doctor name</th>
                                                <th className="px-3 py-3">License no.</th>
                                                <th className="px-3 py-3">Date added</th>
                                                <th className="px-3 py-3 text-right">Actions</th>
                                            </tr>
                                        </thead>
                                        <tbody className="divide-y">
                                            {doctors.data.map((doctor, index) => {
                                                const rowNumber = (doctors.from ?? 1) + index;
                                                return (
                                                    <tr
                                                        key={doctor.id}
                                                        className="cursor-pointer hover:bg-muted/30 focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary"
                                                        tabIndex={0}
                                                        aria-label={`View details for doctor ${doctor.doctor_name}`}
                                                        onClick={() => setDetailTarget(doctor)}
                                                        onKeyDown={(event) => {
                                                            if (
                                                                event.target === event.currentTarget &&
                                                                (event.key === 'Enter' || event.key === ' ')
                                                            ) {
                                                                event.preventDefault();
                                                                setDetailTarget(doctor);
                                                            }
                                                        }}
                                                    >
                                                        <td className="text-muted-foreground px-3 py-3.5 tabular-nums">{rowNumber}</td>
                                                        <td className="px-3 py-3.5 font-medium">
                                                            <button
                                                                type="button"
                                                                className="hover:text-primary text-left hover:underline"
                                                            >
                                                                {doctor.doctor_name}
                                                            </button>
                                                        </td>
                                                        <td className="text-muted-foreground px-3 py-3.5 font-mono text-xs">
                                                            {doctor.doctor_license_no}
                                                        </td>
                                                        <td className="text-muted-foreground px-3 py-3.5 text-sm">
                                                            {new Date(doctor.created_at).toLocaleDateString(undefined, {
                                                                year: 'numeric',
                                                                month: 'short',
                                                                day: 'numeric',
                                                            })}
                                                        </td>
                                                        <td
                                                            className="px-3 py-3.5"
                                                            onClick={(event) => event.stopPropagation()}
                                                        >
                                                            <div className="flex items-center justify-end gap-2">
                                                                <Button variant="outline" size="sm" asChild>
                                                                    <Link href={route('doctors.edit', doctor.id)}>
                                                                        <Pencil className="size-3.5" />
                                                                        Edit
                                                                    </Link>
                                                                </Button>
                                                                <Button
                                                                    variant="outline"
                                                                    size="sm"
                                                                    className="border-destructive/40 text-destructive hover:bg-destructive/10 hover:border-destructive"
                                                                    onClick={() => confirmDelete(doctor)}
                                                                >
                                                                    <Trash2 className="size-3.5" />
                                                                    Delete
                                                                </Button>
                                                            </div>
                                                        </td>
                                                    </tr>
                                                );
                                            })}
                                        </tbody>
                                    </table>
                                </div>

                                <div className="mt-5 flex flex-col gap-3 border-t pt-4 sm:flex-row sm:items-center sm:justify-between">
                                    <p className="text-muted-foreground text-sm">
                                        Showing {doctors.data.length} of {doctors.total} doctor{doctors.total !== 1 ? 's' : ''}
                                    </p>
                                    {doctors.last_page > 1 && (
                                        <nav className="flex flex-wrap gap-1" aria-label="Doctor pages">
                                            {doctors.links.map((link, i) =>
                                                link.url ? (
                                                    <Link
                                                        key={i}
                                                        href={link.url}
                                                        preserveScroll
                                                        className={`rounded-md border px-3 py-1.5 text-sm ${
                                                            link.active
                                                                ? 'border-primary bg-primary text-primary-foreground'
                                                                : 'bg-background text-foreground hover:bg-muted'
                                                        }`}
                                                        dangerouslySetInnerHTML={{ __html: link.label }}
                                                    />
                                                ) : (
                                                    <span
                                                        key={i}
                                                        className="text-muted-foreground rounded-md border px-3 py-1.5 text-sm opacity-50"
                                                        dangerouslySetInnerHTML={{ __html: link.label }}
                                                    />
                                                ),
                                            )}
                                        </nav>
                                    )}
                                </div>
                            </>
                        )}
                    </CardContent>
                </Card>
            </main>
        </AppLayout>
    );
}
