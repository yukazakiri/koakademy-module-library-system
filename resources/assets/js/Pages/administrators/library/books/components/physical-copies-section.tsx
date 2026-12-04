import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from "@/components/ui/card";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { router } from "@inertiajs/react";
import { Barcode, Plus, Trash2 } from "lucide-react";
import { useState, type FormEvent } from "react";
import { toast } from "sonner";

export interface BookCopyRecord {
    id: number;
    accession_number: string;
    barcode?: string | null;
    call_number?: string | null;
    shelf_location?: string | null;
    material_type: string;
    status: string;
    condition: string;
    replacement_cost?: number | null;
    active_borrow?: {
        id: number;
        borrower_name?: string | null;
        due_date?: string | null;
        is_overdue: boolean;
    } | null;
}

interface PhysicalCopiesSectionProps {
    bookId: number;
    defaultLocation?: string | null;
    copies: BookCopyRecord[];
}

export function PhysicalCopiesSection({ bookId, defaultLocation, copies }: PhysicalCopiesSectionProps) {
    const [batchCount, setBatchCount] = useState("1");
    const [batchLocation, setBatchLocation] = useState(defaultLocation ?? "");
    const [accessionNumber, setAccessionNumber] = useState("");
    const [barcode, setBarcode] = useState("");
    const [busy, setBusy] = useState(false);

    const handleBatchGenerate = () => {
        const count = Math.max(1, Math.min(50, Number.parseInt(batchCount, 10) || 1));
        setBusy(true);
        router.post(
            `/administrators/library/books/${bookId}/copies/generate`,
            {
                count,
                shelf_location: batchLocation.trim() || null,
            },
            {
                preserveScroll: true,
                onFinish: () => setBusy(false),
            },
        );
    };

    const handleAddSingleCopy = (event: FormEvent) => {
        event.preventDefault();
        if (!accessionNumber.trim()) {
            toast.error("Enter an accession number for the copy.");
            return;
        }
        setBusy(true);
        router.post(
            `/administrators/library/books/${bookId}/copies`,
            {
                accession_number: accessionNumber.trim(),
                barcode: barcode.trim() || null,
                shelf_location: batchLocation || defaultLocation || null,
            },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setAccessionNumber("");
                    setBarcode("");
                },
                onFinish: () => setBusy(false),
            },
        );
    };

    const handleDeleteCopy = (copy: BookCopyRecord) => {
        if (copy.status === "borrowed") {
            toast.error("Check in this copy before deleting it.");
            return;
        }
        if (!window.confirm(`Delete physical copy ${copy.accession_number}?`)) {
            return;
        }
        setBusy(true);
        router.delete(`/administrators/library/books/${bookId}/copies/${copy.id}`, {
            preserveScroll: true,
            onFinish: () => setBusy(false),
        });
    };

    return (
        <Card id="physical-copies" className="mt-6 overflow-hidden rounded-2xl pt-0 shadow-xs">
            <CardHeader className="border-b bg-emerald-50/70 pt-5 pb-4 dark:bg-emerald-950/10">
                <div className="flex flex-wrap items-center justify-between gap-4">
                    <div className="flex items-start gap-3">
                        <div className="flex size-11 shrink-0 items-center justify-center rounded-xl bg-emerald-600/10 text-emerald-700 dark:text-emerald-300">
                            <Barcode className="size-5" />
                        </div>
                        <div>
                            <div className="flex flex-wrap items-center gap-2">
                                <CardTitle>Physical Copies &amp; Barcodes</CardTitle>
                                <Badge variant="secondary" className="tabular-nums">
                                    {copies.length} tracked {copies.length === 1 ? "copy" : "copies"}
                                </Badge>
                            </div>
                            <CardDescription className="mt-1">
                                Track individual accession numbers, scannable barcodes, shelf locations, and loan status per copy.
                            </CardDescription>
                        </div>
                    </div>
                    <div className="flex flex-wrap items-center gap-2">
                        <Input
                            type="number"
                            min={1}
                            max={50}
                            value={batchCount}
                            onChange={(event) => setBatchCount(event.target.value)}
                            className="w-20"
                            aria-label="Number of copies to generate"
                        />
                        <Input
                            value={batchLocation}
                            onChange={(event) => setBatchLocation(event.target.value)}
                            placeholder="Shelf location (optional)"
                            className="w-44"
                        />
                        <Button type="button" variant="default" className="gap-1.5" disabled={busy} onClick={handleBatchGenerate}>
                            <Plus className="size-4" />
                            Generate Copies
                        </Button>
                    </div>
                </div>
            </CardHeader>

            <CardContent className="space-y-4 p-5 lg:p-6">
                <form onSubmit={handleAddSingleCopy} className="bg-muted/30 flex flex-col gap-3 rounded-xl border p-3.5 sm:flex-row sm:items-end">
                    <div className="flex-1 space-y-1">
                        <Label htmlFor="new_copy_accession" className="text-xs">
                            Accession number
                        </Label>
                        <Input
                            id="new_copy_accession"
                            value={accessionNumber}
                            onChange={(event) => setAccessionNumber(event.target.value)}
                            placeholder="e.g. ACC-2026-0001"
                        />
                    </div>
                    <div className="flex-1 space-y-1">
                        <Label htmlFor="new_copy_barcode" className="text-xs">
                            Barcode (optional)
                        </Label>
                        <Input
                            id="new_copy_barcode"
                            value={barcode}
                            onChange={(event) => setBarcode(event.target.value)}
                            placeholder="Scan or enter barcode"
                        />
                    </div>
                    <Button type="submit" variant="outline" disabled={busy} className="gap-1.5">
                        <Plus className="size-4" />
                        Add Copy
                    </Button>
                </form>

                {copies.length === 0 ? (
                    <p className="text-muted-foreground rounded-xl border border-dashed py-8 text-center text-sm">
                        No individual physical copies registered yet. Click <strong>Generate Copies</strong> above to create barcoded shelf items.
                    </p>
                ) : (
                    <div className="divide-y rounded-xl border">
                        {copies.map((copy) => (
                            <div key={copy.id} className="flex flex-wrap items-center justify-between gap-3 px-4 py-3 text-sm">
                                <div className="min-w-0 space-y-0.5">
                                    <div className="flex flex-wrap items-center gap-2">
                                        <span className="font-mono font-semibold">{copy.accession_number}</span>
                                        {copy.barcode && (
                                            <Badge variant="outline" className="font-mono text-[11px]">
                                                {copy.barcode}
                                            </Badge>
                                        )}
                                        <Badge
                                            variant={copy.status === "available" ? "default" : copy.status === "borrowed" ? "secondary" : "destructive"}
                                            className="capitalize"
                                        >
                                            {copy.status}
                                        </Badge>
                                        <Badge variant="outline" className="text-[11px] capitalize">
                                            {copy.condition}
                                        </Badge>
                                    </div>
                                    <p className="text-muted-foreground text-xs">
                                        {copy.shelf_location ? `Shelf: ${copy.shelf_location}` : "No shelf location"}
                                        {copy.active_borrow && (
                                            <span className={copy.active_borrow.is_overdue ? " ml-2 font-medium text-rose-600" : " ml-2"}>
                                                • Checked out to {copy.active_borrow.borrower_name ?? "Patron"}
                                                {copy.active_borrow.due_date
                                                    ? ` (Due ${new Date(copy.active_borrow.due_date).toLocaleDateString()})`
                                                    : ""}
                                            </span>
                                        )}
                                    </p>
                                </div>
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="sm"
                                    className="text-destructive"
                                    disabled={busy || copy.status === "borrowed"}
                                    onClick={() => handleDeleteCopy(copy)}
                                    title={copy.status === "borrowed" ? "Check in copy before deleting" : "Delete copy"}
                                >
                                    <Trash2 className="size-4" />
                                </Button>
                            </div>
                        ))}
                    </div>
                )}
            </CardContent>
        </Card>
    );
}
