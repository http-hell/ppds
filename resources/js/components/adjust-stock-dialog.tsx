import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { useForm } from '@inertiajs/react';
import { useEffect } from 'react';

const MAX_ADJUSTMENT_QUANTITY = 999999;
const MAX_STOCK_BALANCE = 4294967295;

const stockInReasons = [
    { value: 'new_purchase', label: 'New purchase' },
    { value: 'supplier_delivery', label: 'Supplier delivery' },
    { value: 'returned_stock', label: 'Returned stock' },
    { value: 'other', label: 'Other' },
] as const;

const stockOutReasons = [
    { value: 'damaged', label: 'Damaged' },
    { value: 'expired', label: 'Expired' },
    { value: 'inventory_correction', label: 'Inventory correction' },
    { value: 'other', label: 'Other' },
] as const;

interface MedicineStock {
    id: number;
    medicine_brand: string;
    generic_name: string;
    medicine_sku: string;
    stock_quantity: number;
}

interface AdjustmentData extends Record<string, string> {
    direction: 'in' | 'out';
    quantity: string;
    reason: string;
    remarks: string;
    request_key: string;
}

interface AdjustStockDialogProps {
    medicine: MedicineStock | null;
    lowStockThreshold: number;
    requestKey: string;
    onOpenChange: (open: boolean) => void;
}

export function AdjustStockDialog({ medicine, lowStockThreshold, requestKey, onOpenChange }: AdjustStockDialogProps) {
    const { data, setData, post, processing, errors, clearErrors } = useForm<AdjustmentData>({
        direction: 'in',
        quantity: '',
        reason: 'new_purchase',
        remarks: '',
        request_key: requestKey,
    });

    const medicineId = medicine?.id;

    useEffect(() => {
        if (medicineId !== undefined) {
            setData({
                direction: 'in',
                quantity: '',
                reason: 'new_purchase',
                remarks: '',
                request_key: requestKey,
            });
            clearErrors();
        }
    }, [medicineId, requestKey, setData, clearErrors]);

    const quantity = Number(data.quantity);
    const maxStockOut = medicine ? medicine.stock_quantity : 0;
    const hasWholeQuantity = /^\d{1,10}$/.test(data.quantity) && Number.isSafeInteger(quantity) && quantity > 0;
    const isWithinQuantityLimit = hasWholeQuantity && (data.direction === 'in' ? quantity <= MAX_ADJUSTMENT_QUANTITY : quantity <= maxStockOut);
    const resultingStock = medicine ? medicine.stock_quantity + (data.direction === 'in' ? quantity : -quantity) : 0;
    const allowedReasons = data.direction === 'in' ? stockInReasons : stockOutReasons;

    function changeDirection(direction: 'in' | 'out') {
        setData({
            ...data,
            direction,
            reason: direction === 'in' ? 'new_purchase' : 'damaged',
        });
    }

    function submit(event: React.FormEvent<HTMLFormElement>) {
        event.preventDefault();
        if (!medicine) return;

        post(route('medicines.stock-movements.store', medicine.id), {
            preserveScroll: true,
            onSuccess: () => onOpenChange(false),
        });
    }

    return (
        <Dialog
            open={medicine !== null}
            onOpenChange={(open) => {
                if (!open && processing) return;
                onOpenChange(open);
            }}
        >
            <DialogContent>
                <DialogHeader className="pr-8">
                    <DialogTitle>Adjust stock</DialogTitle>
                    <DialogDescription>
                        {medicine?.medicine_brand} · {medicine?.medicine_sku}
                    </DialogDescription>
                </DialogHeader>
                {medicine && (
                    <form onSubmit={submit} className="space-y-4">
                        <div className="grid grid-cols-2 gap-2 rounded-lg border p-1" role="group" aria-label="Stock movement direction">
                            <Button
                                type="button"
                                variant={data.direction === 'in' ? 'default' : 'ghost'}
                                aria-pressed={data.direction === 'in'}
                                onClick={() => changeDirection('in')}
                            >
                                Stock In (+)
                            </Button>
                            <Button
                                type="button"
                                variant={data.direction === 'out' ? 'default' : 'ghost'}
                                aria-pressed={data.direction === 'out'}
                                onClick={() => changeDirection('out')}
                            >
                                Stock Out (−)
                            </Button>
                        </div>

                        <div className="bg-muted/40 grid grid-cols-2 gap-3 rounded-md p-3 text-sm">
                            <div>
                                <p className="text-muted-foreground">Current stock</p>
                                <p className="mt-1 text-lg font-semibold tabular-nums">{medicine.stock_quantity.toLocaleString()}</p>
                            </div>
                            <div>
                                <p className="text-muted-foreground">Resulting stock</p>
                                <p
                                    className={`mt-1 text-lg font-semibold tabular-nums ${resultingStock < 0 || resultingStock > MAX_STOCK_BALANCE ? 'text-destructive' : ''}`}
                                >
                                    {hasWholeQuantity ? resultingStock.toLocaleString() : '—'}
                                </p>
                            </div>
                        </div>
                        {data.direction === 'in' && hasWholeQuantity && quantity > MAX_ADJUSTMENT_QUANTITY && (
                            <p className="text-destructive text-sm">Stock In quantity cannot exceed 999,999 units.</p>
                        )}
                        {data.direction === 'out' && hasWholeQuantity && quantity > maxStockOut && (
                            <p className="text-destructive text-sm">
                                Insufficient stock. Only {medicine.stock_quantity.toLocaleString()} units are available.
                            </p>
                        )}
                        {hasWholeQuantity && resultingStock === 0 && (
                            <p className="text-destructive text-sm">This adjustment will leave this medicine out of stock.</p>
                        )}
                        {hasWholeQuantity && resultingStock > 0 && resultingStock <= lowStockThreshold && (
                            <p className="text-sm text-amber-700">This adjustment will leave this medicine at low stock.</p>
                        )}
                        {resultingStock > MAX_STOCK_BALANCE && (
                            <p className="text-destructive text-sm">The resulting stock exceeds the maximum supported balance.</p>
                        )}

                        <div className="space-y-2">
                            <Label htmlFor="stock-adjustment-quantity">Quantity</Label>
                            <Input
                                id="stock-adjustment-quantity"
                                type="text"
                                inputMode="numeric"
                                pattern="[0-9]*"
                                maxLength={data.direction === 'in' ? 6 : 10}
                                autoComplete="off"
                                required
                                value={data.quantity}
                                onChange={(event) => setData('quantity', event.target.value)}
                                autoFocus
                            />
                            <p className="text-muted-foreground text-xs">
                                {data.direction === 'out'
                                    ? `Maximum Stock Out: ${maxStockOut.toLocaleString()} units (current stock: ${medicine.stock_quantity.toLocaleString()}).`
                                    : `Enter a whole number from 1 to ${MAX_ADJUSTMENT_QUANTITY.toLocaleString()}.`}
                            </p>
                            <InputError message={errors.quantity} />
                        </div>

                        <div className="space-y-2">
                            <Label htmlFor="stock-adjustment-reason">Reason</Label>
                            <Select value={data.reason} onValueChange={(reason) => setData('reason', reason)}>
                                <SelectTrigger id="stock-adjustment-reason">
                                    <SelectValue placeholder="Select a reason" />
                                </SelectTrigger>
                                <SelectContent>
                                    {allowedReasons.map((reason) => (
                                        <SelectItem key={reason.value} value={reason.value}>
                                            {reason.label}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                            <InputError message={errors.reason} />
                        </div>

                        <div className="space-y-2">
                            <Label htmlFor="stock-adjustment-remarks">Remarks (optional)</Label>
                            <Input
                                id="stock-adjustment-remarks"
                                maxLength={1000}
                                placeholder="Add any useful details"
                                value={data.remarks}
                                onChange={(event) => setData('remarks', event.target.value)}
                            />
                            <InputError message={errors.remarks} />
                        </div>
                        <InputError message={errors.request_key} />

                        <DialogFooter>
                            <Button type="button" variant="outline" onClick={() => onOpenChange(false)} disabled={processing}>
                                Cancel
                            </Button>
                            <Button
                                type="submit"
                                disabled={
                                    processing ||
                                    !isWithinQuantityLimit ||
                                    resultingStock < 0 ||
                                    resultingStock > MAX_STOCK_BALANCE ||
                                    !allowedReasons.some((reason) => reason.value === data.reason)
                                }
                            >
                                {processing ? 'Saving…' : 'Save adjustment'}
                            </Button>
                        </DialogFooter>
                    </form>
                )}
            </DialogContent>
        </Dialog>
    );
}
