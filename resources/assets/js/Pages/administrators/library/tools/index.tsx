import AdminLayout from "@/components/administrators/admin-layout";
import { Badge } from "@/components/reui/badge";
import { Frame, FramePanel } from "@/components/reui/frame";
import { IconTile } from "@/components/reui/icon-tile";
import { Button, buttonVariants } from "@/components/ui/button";
import { Checkbox } from "@/components/ui/checkbox";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { cn } from "@/lib/utils";
import type { User } from "@/types/user";
import { Head, Link, router, useForm } from "@inertiajs/react";
import { Barcode, CheckCircle2, ClipboardCheck, Download, FileSpreadsheet, Printer, ScanLine, Upload } from "lucide-react";
import { useEffect, useRef, useState, type FormEvent } from "react";
import { toast } from "sonner";

interface StocktakingMissingCopy {
    id: number;
    book_id: number;
    book_title: string;
    accession_number: string;
    barcode?: string | null;
    call_number?: string | null;
    shelf_location?: string | null;
}

interface StocktakingScanRow {
    id: number;
    scanned_code: string;
    result: "matched" | "borrowed_on_shelf" | "wrong_location" | "unknown";
    book_title?: string | null;
    accession_number?: string | null;
    scanned_at?: string | null;
}

interface ActiveStocktakingSession {
    id: number;
    name: string;
    shelf_location?: string | null;
    status: string;
    started_at?: string | null;
    stats: {
        expected: number;
        scanned: number;
        matched: number;
        discrepancies: number;
        missing: number;
    };
    missing_copies: StocktakingMissingCopy[];
    recent_scans: StocktakingScanRow[];
}

interface Props {
    user: User;
    stats: {
        total_books: number;
        total_copies: number;
    };
    active_session: ActiveStocktakingSession | null;
    recent_sessions: Array<{
        id: number;
        name: string;
        shelf_location?: string | null;
        status: string;
        scans_count: number;
        started_at?: string | null;
        completed_at?: string | null;
    }>;
    shelf_locations: string[];
    flash?: { type: "success" | "error"; message: string } | null;
}

export default function AdministratorLibraryCatalogTools({ user, stats, active_session, recent_sessions, shelf_locations, flash }: Props) {
    const [session, setSession] = useState<ActiveStocktakingSession | null>(active_session);
    const [scanCode, setScanCode] = useState("");
    const [scanning, setScanning] = useState(false);
    const [sessionName, setSessionName] = useState(`Shelf Audit ${new Date().toLocaleDateString()}`);
    const [shelfScope, setShelfScope] = useState("");
    const [markMissingLost, setMarkMissingLost] = useState(false);
    const [completing, setCompleting] = useState(false);
    const scanInputRef = useRef<HTMLInputElement>(null);

    const importForm = useForm<{ file: File | null; generate_copies: boolean }>({
        file: null,
        generate_copies: true,
    });

    useEffect(() => {
        setSession(active_session);
    }, [active_session]);

    useEffect(() => {
        if (flash?.message) {
            if (flash.type === "error") toast.error(flash.message);
            else toast.success(flash.message);
        }
    }, [flash]);

    const handleImport = (event: FormEvent) => {
        event.preventDefault();
        importForm.post("/administrators/library/tools/import-csv", {
            forceFormData: true,
            onSuccess: () => importForm.reset("file"),
        });
    };

    const handleStartSession = async (event: FormEvent) => {
        event.preventDefault();
        try {
            const response = await window.axios.post<{ message: string; session: ActiveStocktakingSession }>(
                "/administrators/library/tools/stocktaking/start",
                {
                    name: sessionName.trim(),
                    shelf_location: shelfScope.trim() || null,
                },
            );
            setSession(response.data.session);
            toast.success(response.data.message);
            window.setTimeout(() => scanInputRef.current?.focus(), 60);
        } catch (error: any) {
            toast.error(error?.response?.data?.message ?? "Could not start stocktaking session.");
        }
    };

    const handleScan = async (event: FormEvent) => {
        event.preventDefault();
        if (!session || scanCode.trim() === "") return;
        setScanning(true);
        try {
            const response = await window.axios.post<{
                result: string;
                message: string;
                session: ActiveStocktakingSession;
            }>(`/administrators/library/tools/stocktaking/${session.id}/scan`, {
                code: scanCode.trim(),
            });
            setSession(response.data.session);
            if (response.data.result === "matched") {
                toast.success(response.data.message);
            } else {
                toast.warning(response.data.message);
            }
            setScanCode("");
            scanInputRef.current?.focus();
        } catch (error: any) {
            toast.error(error?.response?.data?.message ?? "Scan failed.");
        } finally {
            setScanning(false);
        }
    };

    const handleCompleteSession = async () => {
        if (!session) return;
        setCompleting(true);
        try {
            const response = await window.axios.post<{ message: string }>(
                `/administrators/library/tools/stocktaking/${session.id}/complete`,
                { mark_missing_as_lost: markMissingLost },
            );
            toast.success(response.data.message);
            setSession(null);
            router.reload({ only: ["active_session", "recent_sessions", "stats"] });
        } catch (error: any) {
            toast.error(error?.response?.data?.message ?? "Could not complete stocktaking.");
        } finally {
            setCompleting(false);
        }
    };

    return (
        <AdminLayout user={user} title="Cataloging Tools & Stocktaking">
            <Head title="Administrators • Library Tools & Stocktaking" />

            <div className="flex flex-col gap-6">
                {/* Export, Import & Labels Grid */}
                <div className="grid gap-5 lg:grid-cols-3">
                    <Frame variant="default" spacing="sm" className="border-border/80 bg-card/70 shadow-xs">
                        <FramePanel className="space-y-4 p-5">
                            <div className="flex items-center gap-2.5">
                                <IconTile variant="soft" size="sm" className="text-sky-600 dark:text-sky-400">
                                    <Download />
                                </IconTile>
                                <div>
                                    <h2 className="text-foreground font-serif text-base font-semibold">Catalog Exports</h2>
                                    <p className="text-muted-foreground text-xs">
                                        {stats.total_books} titles · {stats.total_copies} physical copies
                                    </p>
                                </div>
                            </div>
                            <div className="flex flex-col gap-2">
                                <a
                                    href="/administrators/library/tools/export-csv"
                                    className={cn(buttonVariants({ variant: "outline", size: "sm" }), "justify-start gap-2")}
                                >
                                    <FileSpreadsheet className="size-4" />
                                    Export Catalog as CSV
                                </a>
                                <a
                                    href="/administrators/library/tools/export-marc21"
                                    className={cn(buttonVariants({ variant: "outline", size: "sm" }), "justify-start gap-2")}
                                >
                                    <Download className="size-4" />
                                    Export Catalog as MARC21 (.mrc)
                                </a>
                            </div>
                        </FramePanel>
                    </Frame>

                    <Frame variant="default" spacing="sm" className="border-border/80 bg-card/70 shadow-xs">
                        <FramePanel className="space-y-4 p-5">
                            <div className="flex items-center gap-2.5">
                                <IconTile variant="soft" size="sm" className="text-emerald-600 dark:text-emerald-400">
                                    <Upload />
                                </IconTile>
                                <div>
                                    <h2 className="text-foreground font-serif text-base font-semibold">Bulk CSV Import</h2>
                                    <p className="text-muted-foreground text-xs">Import books, authors, categories &amp; copies</p>
                                </div>
                            </div>
                            <form onSubmit={handleImport} className="space-y-3">
                                <Input
                                    type="file"
                                    accept=".csv,text/csv"
                                    className="text-xs"
                                    onChange={(e) => importForm.setData("file", e.target.files?.[0] ?? null)}
                                    required
                                />
                                <label className="flex items-center gap-2 text-xs">
                                    <Checkbox
                                        checked={importForm.data.generate_copies}
                                        onCheckedChange={(v) => importForm.setData("generate_copies", Boolean(v))}
                                    />
                                    Auto-generate tracked physical copies &amp; barcodes
                                </label>
                                <Button type="submit" size="sm" disabled={importForm.processing} className="w-full gap-1.5">
                                    <Upload className="size-3.5" />
                                    {importForm.processing ? "Importing…" : "Import CSV"}
                                </Button>
                            </form>
                        </FramePanel>
                    </Frame>

                    <Frame variant="default" spacing="sm" className="border-border/80 bg-card/70 shadow-xs">
                        <FramePanel className="space-y-4 p-5">
                            <div className="flex items-center gap-2.5">
                                <IconTile variant="soft" size="sm" className="text-indigo-600 dark:text-indigo-400">
                                    <Printer />
                                </IconTile>
                                <div>
                                    <h2 className="text-foreground font-serif text-base font-semibold">Barcode &amp; Spine Labels</h2>
                                    <p className="text-muted-foreground text-xs">Print scannable labels for physical shelves</p>
                                </div>
                            </div>
                            <p className="text-muted-foreground text-xs leading-relaxed">
                                Generate print-ready sheets combining copy barcodes, accession numbers, and call-number spine labels.
                            </p>
                            <Link
                                href="/administrators/library/tools/labels"
                                className={cn(buttonVariants({ size: "sm" }), "w-full gap-1.5")}
                            >
                                <Barcode className="size-4" />
                                Open Printable Labels Sheet
                            </Link>
                        </FramePanel>
                    </Frame>
                </div>

                {/* Shelf Stocktaking Audit Mode */}
                <Frame variant="default" spacing="sm" className="border-border/80 bg-card/70 shadow-xs">
                    <FramePanel className="space-y-5 p-5 md:p-6">
                        <div className="flex flex-wrap items-center justify-between gap-3">
                            <div className="flex items-center gap-2.5">
                                <IconTile variant="soft" size="sm" className="text-amber-600 dark:text-amber-400">
                                    <ClipboardCheck />
                                </IconTile>
                                <div>
                                    <h2 className="text-foreground font-serif text-lg font-semibold">Shelf Stocktaking Audit Mode</h2>
                                    <p className="text-muted-foreground text-xs">
                                        Scan shelf barcodes continuously to detect missing books, misplaced shelves, and unexpected borrowed items.
                                    </p>
                                </div>
                            </div>
                            {session && (
                                <Badge variant="warning-light" radius="full" size="sm">
                                    Active Audit: {session.name}
                                </Badge>
                            )}
                        </div>

                        {!session ? (
                            <form onSubmit={handleStartSession} className="grid gap-3 rounded-xl border p-4 md:grid-cols-12">
                                <div className="space-y-1 md:col-span-5">
                                    <Label className="text-xs">Audit Session Name</Label>
                                    <Input
                                        value={sessionName}
                                        onChange={(e) => setSessionName(e.target.value)}
                                        placeholder="e.g., 2026 Semester Shelf Audit"
                                        required
                                    />
                                </div>
                                <div className="space-y-1 md:col-span-4">
                                    <Label className="text-xs">Shelf Location Scope (optional)</Label>
                                    <Input
                                        list="shelf-locations-list"
                                        value={shelfScope}
                                        onChange={(e) => setShelfScope(e.target.value)}
                                        placeholder="All shelves (or select shelf)"
                                    />
                                    <datalist id="shelf-locations-list">
                                        {shelf_locations.map((loc) => (
                                            <option key={loc} value={loc} />
                                        ))}
                                    </datalist>
                                </div>
                                <div className="flex items-end md:col-span-3">
                                    <Button type="submit" className="w-full gap-1.5">
                                        <ScanLine className="size-4" />
                                        Start Audit Session
                                    </Button>
                                </div>
                            </form>
                        ) : (
                            <div className="space-y-4">
                                <div className="grid grid-cols-2 gap-3 md:grid-cols-5">
                                    <div className="bg-background/80 rounded-xl border p-3 text-xs">
                                        <p className="text-muted-foreground uppercase">Expected</p>
                                        <p className="mt-1 text-xl font-bold tabular-nums">{session.stats.expected}</p>
                                    </div>
                                    <div className="bg-background/80 rounded-xl border p-3 text-xs">
                                        <p className="text-muted-foreground uppercase">Scanned</p>
                                        <p className="mt-1 text-xl font-bold tabular-nums">{session.stats.scanned}</p>
                                    </div>
                                    <div className="bg-background/80 rounded-xl border p-3 text-xs">
                                        <p className="text-muted-foreground uppercase">Matched</p>
                                        <p className="mt-1 text-xl font-bold text-emerald-600 tabular-nums">{session.stats.matched}</p>
                                    </div>
                                    <div className="bg-background/80 rounded-xl border p-3 text-xs">
                                        <p className="text-muted-foreground uppercase">Discrepancies</p>
                                        <p className="mt-1 text-xl font-bold text-amber-600 tabular-nums">{session.stats.discrepancies}</p>
                                    </div>
                                    <div className="bg-background/80 rounded-xl border p-3 text-xs">
                                        <p className="text-muted-foreground uppercase">Unscanned / Missing</p>
                                        <p className="mt-1 text-xl font-bold text-rose-600 tabular-nums">{session.stats.missing}</p>
                                    </div>
                                </div>

                                <form onSubmit={handleScan} className="flex gap-2">
                                    <Input
                                        ref={scanInputRef}
                                        value={scanCode}
                                        onChange={(e) => setScanCode(e.target.value)}
                                        placeholder="Scan copy barcode or accession number and press Enter..."
                                        autoFocus
                                    />
                                    <Button type="submit" disabled={scanning} className="shrink-0 gap-1.5">
                                        <ScanLine className="size-4" />
                                        {scanning ? "Logging…" : "Log Scan"}
                                    </Button>
                                </form>

                                <div className="grid gap-4 lg:grid-cols-2">
                                    <div className="space-y-2 rounded-xl border p-3.5 text-xs">
                                        <p className="font-semibold">Recent Scans ({session.recent_scans.length})</p>
                                        <div className="max-h-60 space-y-1.5 overflow-y-auto">
                                            {session.recent_scans.length === 0 ? (
                                                <p className="text-muted-foreground py-4 text-center">No copies scanned yet.</p>
                                            ) : (
                                                session.recent_scans.map((scan) => (
                                                    <div key={scan.id} className="flex items-center justify-between gap-2 rounded-lg border px-2.5 py-1.5">
                                                        <div className="min-w-0">
                                                            <span className="font-mono font-semibold">{scan.scanned_code}</span>
                                                            {scan.book_title && (
                                                                <span className="text-muted-foreground ml-2 truncate">{scan.book_title}</span>
                                                            )}
                                                        </div>
                                                        <Badge
                                                            variant={scan.result === "matched" ? "success-light" : "destructive-light"}
                                                            size="xs"
                                                            radius="full"
                                                        >
                                                            {scan.result.replace("_", " ")}
                                                        </Badge>
                                                    </div>
                                                ))
                                            )}
                                        </div>
                                    </div>

                                    <div className="space-y-2 rounded-xl border p-3.5 text-xs">
                                        <p className="font-semibold">Unscanned Expected Copies ({session.stats.missing})</p>
                                        <div className="max-h-60 space-y-1.5 overflow-y-auto">
                                            {session.missing_copies.length === 0 ? (
                                                <p className="py-4 text-center text-emerald-600">All expected copies accounted for!</p>
                                            ) : (
                                                session.missing_copies.map((copy) => (
                                                    <div key={copy.id} className="flex items-center justify-between gap-2 rounded-lg border px-2.5 py-1.5">
                                                        <div className="min-w-0">
                                                            <p className="truncate font-medium">{copy.book_title}</p>
                                                            <p className="text-muted-foreground font-mono text-[11px]">
                                                                {copy.accession_number} {copy.shelf_location ? `· ${copy.shelf_location}` : ""}
                                                            </p>
                                                        </div>
                                                    </div>
                                                ))
                                            )}
                                        </div>
                                    </div>
                                </div>

                                <div className="border-border/60 flex flex-wrap items-center justify-between gap-3 border-t pt-3">
                                    <label className="flex items-center gap-2 text-xs">
                                        <Checkbox
                                            checked={markMissingLost}
                                            onCheckedChange={(v) => setMarkMissingLost(Boolean(v))}
                                        />
                                        Mark remaining {session.stats.missing} unscanned copies as Lost upon completion
                                    </label>
                                    <Button type="button" variant="secondary" disabled={completing} onClick={handleCompleteSession} className="gap-1.5">
                                        <CheckCircle2 className="size-4" />
                                        {completing ? "Finalizing…" : "Complete Audit Session"}
                                    </Button>
                                </div>
                            </div>
                        )}

                        {recent_sessions.length > 0 && (
                            <div className="border-border/60 space-y-2 border-t pt-4 text-xs">
                                <p className="text-muted-foreground font-semibold uppercase">Recent Audit History</p>
                                <div className="grid gap-2 md:grid-cols-2">
                                    {recent_sessions.map((s) => (
                                        <div key={s.id} className="flex items-center justify-between rounded-lg border px-3 py-2">
                                            <div>
                                                <p className="font-semibold">{s.name}</p>
                                                <p className="text-muted-foreground text-[11px]">
                                                    {s.shelf_location ?? "All shelves"} · {s.scans_count} scan(s)
                                                </p>
                                            </div>
                                            <Badge variant={s.status === "completed" ? "success-light" : "warning-light"} size="xs" radius="full">
                                                {s.status.replace("_", " ")}
                                            </Badge>
                                        </div>
                                    ))}
                                </div>
                            </div>
                        )}
                    </FramePanel>
                </Frame>
            </div>
        </AdminLayout>
    );
}
