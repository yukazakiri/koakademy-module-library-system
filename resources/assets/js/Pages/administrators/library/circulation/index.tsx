import AdminLayout from "@/components/administrators/admin-layout";
import { Badge } from "@/components/reui/badge";
import { Frame, FramePanel } from "@/components/reui/frame";
import { IconTile } from "@/components/reui/icon-tile";
import { Button, buttonVariants } from "@/components/ui/button";
import { Checkbox } from "@/components/ui/checkbox";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "@/components/ui/select";
import { cn } from "@/lib/utils";
import type { User } from "@/types/user";
import { Head, Link, router } from "@inertiajs/react";
import {
    AlertTriangle,
    ArrowLeftRight,
    Barcode,
    BookCheck,
    BookOpen,
    CheckCircle2,
    Clock,
    CreditCard,
    QrCode,
    RefreshCw,
    RotateCcw,
    ShieldAlert,
    ShieldCheck,
    SlidersHorizontal,
    UserCheck,
} from "lucide-react";
import { useEffect, useRef, useState, type FormEvent } from "react";
import { toast } from "sonner";

interface DeskStats {
    active_loans: number;
    due_today: number;
    overdue: number;
    open_fines_total: number;
    ready_pickups?: number;
}

interface RecentActivityItem {
    id: number;
    book_title: string;
    accession_number?: string | null;
    borrower_name: string;
    status: string;
    is_overdue: boolean;
    days_overdue: number;
    due_date?: string | null;
    returned_at?: string | null;
}

interface ActiveLoan {
    id: number;
    book_id: number;
    book_title: string;
    copy_id?: number | null;
    accession_number?: string | null;
    barcode?: string | null;
    borrowed_at?: string | null;
    due_date?: string | null;
    is_overdue: boolean;
    days_overdue: number;
    accrued_fine: number;
    renewals_count: number;
    max_renewals: number;
    can_renew: boolean;
}

interface OpenFine {
    id: number;
    borrow_record_id: number;
    book_title?: string | null;
    reason: string;
    amount: number;
    amount_paid: number;
    balance: number;
    status: string;
    assessed_at?: string | null;
}

interface LibraryHold {
    id: number;
    title: string;
    reason: string;
    blocks_enrollment: boolean;
    placed_at?: string | null;
    placed_by?: string | null;
}

interface PatronBookHold {
    id: number;
    book_id: number;
    book_title: string;
    book_copy_id?: number | null;
    accession_number?: string | null;
    barcode?: string | null;
    status: "queued" | "ready";
    status_label: string;
    queue_position: number;
    placed_at?: string | null;
    ready_at?: string | null;
    expires_at?: string | null;
}

interface PatronDossier {
    user: {
        id: number;
        name: string;
        email: string;
        role: string;
        patron_group: string;
        student_id?: string | null;
        has_student_record: boolean;
    };
    policy: {
        patron_group: string;
        max_active_loans: number;
        loan_days: number;
        max_renewals: number;
        renewal_days: number;
        daily_fine_rate: number;
        max_unpaid_fines: number;
    };
    stats: {
        active_loans: number;
        overdue_count: number;
        unpaid_fines: number;
        active_holds_count: number;
        book_holds_count?: number;
        ready_pickups_count?: number;
    };
    active_loans: ActiveLoan[];
    open_fines: OpenFine[];
    library_holds: LibraryHold[];
    book_holds?: PatronBookHold[];
}

interface ItemLookup {
    book: {
        id: number;
        title: string;
        author?: string | null;
        isbn?: string | null;
        call_number?: string | null;
        location?: string | null;
        material_type: string;
        material_type_label: string;
        is_loanable: boolean;
        total_copies: number;
        available_copies: number;
    };
    copy?: {
        id: number;
        accession_number: string;
        barcode?: string | null;
        shelf_location?: string | null;
        status: string;
        status_label: string;
        condition: string;
        is_available_for_loan: boolean;
    } | null;
    active_borrow?: {
        id: number;
        borrower_id: number;
        borrower_name?: string | null;
        due_date?: string | null;
        is_overdue: boolean;
        days_overdue: number;
    } | null;
}

interface Props {
    user: User;
    stats: DeskStats;
    recent_activity: RecentActivityItem[];
    conditions: { value: string; label: string }[];
    flash?: { type: string; message: string };
}

const formatDate = (value?: string | null) => {
    if (!value) return "—";
    return new Date(value).toLocaleDateString(undefined, { month: "short", day: "numeric", year: "numeric" });
};

export default function LibraryCirculationDesk({ user, stats, recent_activity, conditions, flash }: Props) {
    const [patronQuery, setPatronQuery] = useState("");
    const [patronLoading, setPatronLoading] = useState(false);
    const [patron, setPatron] = useState<PatronDossier | null>(null);

    const [itemQuery, setItemQuery] = useState("");
    const [itemLoading, setItemLoading] = useState(false);
    const [item, setItem] = useState<ItemLookup | null>(null);

    const [returnCondition, setReturnCondition] = useState("good");
    const [overridePolicy, setOverridePolicy] = useState(false);
    const [overrideReason, setOverrideReason] = useState("");
    const [holdReason, setHoldReason] = useState("");
    const [busyAction, setBusyAction] = useState<string | null>(null);

    const patronInputRef = useRef<HTMLInputElement>(null);
    const itemInputRef = useRef<HTMLInputElement>(null);

    useEffect(() => {
        if (!flash?.message) return;
        if (flash.type === "success") toast.success(flash.message);
        else if (flash.type === "error") toast.error(flash.message);
        else toast.message(flash.message);
    }, [flash]);

    const handlePatronLookup = async (event: FormEvent) => {
        event.preventDefault();
        if (!patronQuery.trim()) return;
        setPatronLoading(true);
        try {
            const response = await window.axios.get<{ patron: PatronDossier }>("/administrators/library/circulation/lookup-patron", {
                params: { q: patronQuery.trim() },
            });
            setPatron(response.data.patron);
            setOverridePolicy(false);
            setOverrideReason("");
            itemInputRef.current?.focus();
        } catch (error: any) {
            toast.error(error?.response?.data?.message ?? "No matching patron found.");
            setPatron(null);
        } finally {
            setPatronLoading(false);
        }
    };

    const handleItemLookup = async (event: FormEvent) => {
        event.preventDefault();
        if (!itemQuery.trim()) return;
        setItemLoading(true);
        try {
            const response = await window.axios.get<{ item: ItemLookup }>("/administrators/library/circulation/lookup-item", {
                params: { q: itemQuery.trim() },
            });
            setItem(response.data.item);
        } catch (error: any) {
            toast.error(error?.response?.data?.message ?? "No matching physical book or copy found.");
            setItem(null);
        } finally {
            setItemLoading(false);
        }
    };

    const handleCheckout = async () => {
        if (!patron || !item) return;
        setBusyAction("checkout");
        try {
            const response = await window.axios.post<{ message: string; patron: PatronDossier }>(
                "/administrators/library/circulation/checkout",
                {
                    user_id: patron.user.id,
                    book_id: item.book.id,
                    book_copy_id: item.copy?.id ?? null,
                    override_policy: overridePolicy,
                    override_reason: overridePolicy ? overrideReason : null,
                },
            );
            toast.success(response.data.message);
            setPatron(response.data.patron);
            setItem(null);
            setItemQuery("");
            setOverridePolicy(false);
            setOverrideReason("");
            router.reload({ only: ["stats", "recent_activity"] });
            itemInputRef.current?.focus();
        } catch (error: any) {
            toast.error(error?.response?.data?.message ?? "Could not complete checkout.");
        } finally {
            setBusyAction(null);
        }
    };

    const handleCheckin = async (borrowRecordId: number) => {
        setBusyAction(`checkin-${borrowRecordId}`);
        try {
            const response = await window.axios.post<{ message: string; patron: PatronDossier | null }>(
                `/administrators/library/borrow-records/${borrowRecordId}/checkin`,
                { condition: returnCondition, assess_overdue_fine: true },
            );
            toast.success(response.data.message);
            if (response.data.patron && patron && response.data.patron.user.id === patron.user.id) {
                setPatron(response.data.patron);
            }
            if (item?.active_borrow?.id === borrowRecordId) {
                setItem(null);
                setItemQuery("");
            }
            router.reload({ only: ["stats", "recent_activity"] });
        } catch (error: any) {
            toast.error(error?.response?.data?.message ?? "Could not check in book.");
        } finally {
            setBusyAction(null);
        }
    };

    const handleRenew = async (borrowRecordId: number) => {
        setBusyAction(`renew-${borrowRecordId}`);
        try {
            const response = await window.axios.post<{ message: string; patron: PatronDossier | null }>(
                `/administrators/library/borrow-records/${borrowRecordId}/renew`,
            );
            toast.success(response.data.message);
            if (response.data.patron && patron && response.data.patron.user.id === patron.user.id) {
                setPatron(response.data.patron);
            }
            router.reload({ only: ["stats", "recent_activity"] });
        } catch (error: any) {
            toast.error(error?.response?.data?.message ?? "Could not renew loan.");
        } finally {
            setBusyAction(null);
        }
    };

    const handleMarkLost = async (borrowRecordId: number) => {
        setBusyAction(`lost-${borrowRecordId}`);
        try {
            const response = await window.axios.post<{ message: string; patron: PatronDossier | null }>(
                `/administrators/library/borrow-records/${borrowRecordId}/mark-lost`,
            );
            toast.success(response.data.message);
            if (response.data.patron && patron && response.data.patron.user.id === patron.user.id) {
                setPatron(response.data.patron);
            }
            router.reload({ only: ["stats", "recent_activity"] });
        } catch (error: any) {
            toast.error(error?.response?.data?.message ?? "Could not mark item as lost.");
        } finally {
            setBusyAction(null);
        }
    };

    const handlePayFine = async (fine: OpenFine) => {
        setBusyAction(`pay-${fine.id}`);
        try {
            const response = await window.axios.post<{ message: string }>(`/administrators/library/fines/${fine.id}/pay`, {
                amount: fine.balance,
            });
            toast.success(response.data.message);
            if (patron) {
                const refreshed = await window.axios.get<{ patron: PatronDossier }>("/administrators/library/circulation/lookup-patron", {
                    params: { q: String(patron.user.id) },
                });
                setPatron(refreshed.data.patron);
            }
            router.reload({ only: ["stats"] });
        } catch (error: any) {
            toast.error(error?.response?.data?.message ?? "Could not record fine payment.");
        } finally {
            setBusyAction(null);
        }
    };

    const handleWaiveFine = async (fine: OpenFine) => {
        setBusyAction(`waive-${fine.id}`);
        try {
            const response = await window.axios.post<{ message: string }>(`/administrators/library/fines/${fine.id}/waive`, {
                reason: "Waived at circulation desk",
            });
            toast.success(response.data.message);
            if (patron) {
                const refreshed = await window.axios.get<{ patron: PatronDossier }>("/administrators/library/circulation/lookup-patron", {
                    params: { q: String(patron.user.id) },
                });
                setPatron(refreshed.data.patron);
            }
            router.reload({ only: ["stats"] });
        } catch (error: any) {
            toast.error(error?.response?.data?.message ?? "Could not waive fine.");
        } finally {
            setBusyAction(null);
        }
    };

    const handlePlaceHold = async () => {
        if (!patron || holdReason.trim().length < 5) {
            toast.error("Enter a brief hold reason (at least 5 characters).");
            return;
        }
        setBusyAction("place-hold");
        try {
            const response = await window.axios.post<{ message: string; patron: PatronDossier }>(
                `/administrators/library/circulation/patrons/${patron.user.id}/place-hold`,
                {
                    title: "Unsettled Library Obligation",
                    reason: holdReason.trim(),
                    blocks_enrollment: true,
                },
            );
            toast.success(response.data.message);
            setPatron(response.data.patron);
            setHoldReason("");
        } catch (error: any) {
            toast.error(error?.response?.data?.message ?? "Could not place library hold.");
        } finally {
            setBusyAction(null);
        }
    };

    const handleFulfillPickupHold = async (hold: PatronBookHold) => {
        setBusyAction(`fulfill-hold-${hold.id}`);
        try {
            const response = await window.axios.post<{ message: string; patron?: PatronDossier }>(
                `/administrators/library/holds/${hold.id}/fulfill`,
                {},
            );
            toast.success(response.data.message);
            if (response.data.patron) {
                setPatron(response.data.patron);
            }
            router.reload({ only: ["stats", "recent_activity"] });
        } catch (error: any) {
            toast.error(error?.response?.data?.message ?? "Could not fulfill pickup hold.");
        } finally {
            setBusyAction(null);
        }
    };

    const handleReleaseHolds = async () => {
        if (!patron) return;
        setBusyAction("release-holds");
        try {
            const response = await window.axios.post<{ message: string; patron: PatronDossier }>(
                `/administrators/library/circulation/patrons/${patron.user.id}/release-holds`,
                { notes: "Cleared at Circulation Desk" },
            );
            toast.success(response.data.message);
            setPatron(response.data.patron);
        } catch (error: any) {
            toast.error(error?.response?.data?.message ?? "Could not release holds.");
        } finally {
            setBusyAction(null);
        }
    };

    return (
        <AdminLayout user={user} title="Circulation Desk">
            <Head title="Administrators • Library Circulation Desk" />

            <div className="flex flex-col gap-6">
                {/* ── Desk Hero ── */}
                <Frame variant="default" spacing="sm" className="border-border/80 bg-card/60 overflow-hidden shadow-xs">
                    <FramePanel className="via-background bg-linear-to-br from-amber-500/10 to-emerald-500/10 p-5 md:p-6">
                        <div className="flex flex-col gap-4 lg:flex-row lg:items-center lg:justify-between">
                            <div className="space-y-1.5">
                                <div className="flex items-center gap-2">
                                    <Badge variant="primary-light" radius="full" size="sm" className="font-semibold tracking-wide uppercase">
                                        <ArrowLeftRight className="mr-1 size-3" />
                                        Live Desk
                                    </Badge>
                                    <Badge variant="outline" radius="full" size="sm" className="text-muted-foreground">
                                        QR & Barcode Ready
                                    </Badge>
                                </div>
                                <h1 className="text-foreground font-serif text-2xl font-semibold tracking-tight sm:text-3xl">
                                    Circulation Desk
                                </h1>
                                <p className="text-muted-foreground text-xs sm:text-sm">
                                    Scan a Digital ID QR code and book barcode for instant check-out, one-click return, renewals, fines, and clearance holds.
                                </p>
                            </div>
                            <div className="flex flex-wrap items-center gap-2">
                                <Link
                                    href="/administrators/library/policies"
                                    className={cn(buttonVariants({ variant: "outline", size: "sm" }), "gap-1.5 rounded-lg text-xs")}
                                >
                                    <SlidersHorizontal className="size-3.5" />
                                    Loan Policies
                                </Link>
                                <Link
                                    href="/administrators/library/borrow-records"
                                    className={cn(buttonVariants({ variant: "outline", size: "sm" }), "gap-1.5 rounded-lg text-xs")}
                                >
                                    <BookOpen className="size-3.5" />
                                    Full Loan Log
                                </Link>
                            </div>
                        </div>

                        <div className="mt-5 grid grid-cols-2 gap-3 lg:grid-cols-4">
                            <MetricTile label="Active Loans" value={String(stats.active_loans)} icon={BookOpen} />
                            <MetricTile label="Due Today" value={String(stats.due_today)} icon={Clock} />
                            <MetricTile
                                label="Overdue"
                                value={String(stats.overdue)}
                                icon={AlertTriangle}
                                highlight={stats.overdue > 0 ? "danger" : undefined}
                            />
                            <MetricTile label="Open Fines" value={stats.open_fines_total.toFixed(2)} icon={CreditCard} />
                        </div>
                    </FramePanel>
                </Frame>

                {/* ── Two-Column Scanner Workspace ── */}
                <div className="grid gap-6 lg:grid-cols-2">
                    {/* Left: Patron Scanner & Dossier */}
                    <Frame variant="default" spacing="sm" className="border-border/80 bg-card/70 shadow-xs">
                        <FramePanel className="space-y-4 p-5">
                            <div className="flex items-center gap-2.5">
                                <IconTile variant="soft" size="sm" className="text-primary">
                                    <QrCode />
                                </IconTile>
                                <div>
                                    <h2 className="text-foreground font-serif text-base font-semibold">1. Identify Patron</h2>
                                    <p className="text-muted-foreground text-xs">Scan Digital ID QR, or enter Student ID, LRN, email, or name.</p>
                                </div>
                            </div>

                            <form onSubmit={handlePatronLookup} className="flex gap-2">
                                <Input
                                    ref={patronInputRef}
                                    value={patronQuery}
                                    onChange={(e) => setPatronQuery(e.target.value)}
                                    placeholder="Scan QR URL / token or type Student ID..."
                                    autoFocus
                                />
                                <Button type="submit" disabled={patronLoading} className="shrink-0 gap-1.5">
                                    <UserCheck className="size-4" />
                                    {patronLoading ? "Searching…" : "Lookup"}
                                </Button>
                            </form>

                            {patron ? (
                                <div className="space-y-4">
                                    {/* Patron Summary Card */}
                                    <div className="border-border/70 bg-background/80 rounded-xl border p-4">
                                        <div className="flex flex-wrap items-start justify-between gap-2">
                                            <div>
                                                <p className="text-foreground font-semibold">{patron.user.name}</p>
                                                <p className="text-muted-foreground text-xs">
                                                    {patron.user.email}
                                                    {patron.user.student_id ? ` · ID: ${patron.user.student_id}` : ""}
                                                </p>
                                            </div>
                                            <Badge variant="outline" radius="full" size="sm">
                                                {patron.user.role}
                                            </Badge>
                                        </div>
                                        <div className="text-muted-foreground mt-3 grid grid-cols-3 gap-2 border-t pt-3 text-xs tabular-nums">
                                            <div>
                                                Loans:{" "}
                                                <strong className="text-foreground">
                                                    {patron.stats.active_loans} / {patron.policy.max_active_loans}
                                                </strong>
                                            </div>
                                            <div>
                                                Overdue:{" "}
                                                <strong className={patron.stats.overdue_count > 0 ? "text-rose-600" : "text-foreground"}>
                                                    {patron.stats.overdue_count}
                                                </strong>
                                            </div>
                                            <div>
                                                Fines:{" "}
                                                <strong className={patron.stats.unpaid_fines > 0 ? "text-rose-600" : "text-foreground"}>
                                                    {patron.stats.unpaid_fines.toFixed(2)}
                                                </strong>
                                            </div>
                                        </div>
                                    </div>

                                    {/* Clearance Holds */}
                                    {patron.user.has_student_record && (
                                        <div className="border-border/70 bg-background/60 space-y-2.5 rounded-xl border p-3.5">
                                            <div className="flex items-center justify-between gap-2">
                                                <span className="flex items-center gap-1.5 text-xs font-semibold">
                                                    {patron.library_holds.length > 0 ? (
                                                        <ShieldAlert className="size-4 text-rose-500" />
                                                    ) : (
                                                        <ShieldCheck className="size-4 text-emerald-600" />
                                                    )}
                                                    Library Clearance Holds ({patron.library_holds.length})
                                                </span>
                                                {patron.library_holds.length > 0 && (
                                                    <Button
                                                        type="button"
                                                        size="xs"
                                                        variant="outline"
                                                        disabled={busyAction === "release-holds"}
                                                        onClick={handleReleaseHolds}
                                                    >
                                                        Release All
                                                    </Button>
                                                )}
                                            </div>
                                            {patron.library_holds.map((hold) => (
                                                <div key={hold.id} className="rounded-lg bg-rose-500/10 p-2.5 text-xs">
                                                    <p className="font-semibold text-rose-700 dark:text-rose-300">{hold.title}</p>
                                                    <p className="text-muted-foreground mt-0.5">{hold.reason}</p>
                                                </div>
                                            ))}
                                            <div className="flex gap-2 pt-1">
                                                <Input
                                                    value={holdReason}
                                                    onChange={(e) => setHoldReason(e.target.value)}
                                                    placeholder="Reason to place enrollment clearance hold..."
                                                    className="h-8 text-xs"
                                                />
                                                <Button
                                                    type="button"
                                                    size="sm"
                                                    variant="destructive"
                                                    disabled={busyAction === "place-hold"}
                                                    onClick={handlePlaceHold}
                                                    className="h-8 shrink-0 text-xs"
                                                >
                                                    Place Hold
                                                </Button>
                                            </div>
                                        </div>
                                    )}

                                    {/* Active Loans */}
                                    <div className="space-y-2">
                                        <p className="text-muted-foreground text-xs font-semibold tracking-wider uppercase">
                                            Active Loans ({patron.active_loans.length})
                                        </p>
                                        {patron.active_loans.length === 0 ? (
                                            <p className="text-muted-foreground rounded-lg border border-dashed py-4 text-center text-xs">
                                                No active loans for this patron.
                                            </p>
                                        ) : (
                                            patron.active_loans.map((loan) => (
                                                <div key={loan.id} className="border-border/70 bg-background/80 space-y-2 rounded-xl border p-3 text-xs">
                                                    <div className="flex items-start justify-between gap-2">
                                                        <div className="min-w-0">
                                                            <p className="text-foreground truncate font-semibold">{loan.book_title}</p>
                                                            <p className="text-muted-foreground text-[11px]">
                                                                {loan.accession_number ? `Copy ${loan.accession_number} · ` : ""}
                                                                Due {formatDate(loan.due_date)}
                                                                {loan.is_overdue ? ` · ${loan.days_overdue}d overdue (est. fine ${loan.accrued_fine.toFixed(2)})` : ""}
                                                            </p>
                                                        </div>
                                                        <Badge variant={loan.is_overdue ? "destructive-light" : "warning-light"} size="xs" radius="full">
                                                            {loan.is_overdue ? "Overdue" : "Borrowed"}
                                                        </Badge>
                                                    </div>
                                                    <div className="flex flex-wrap gap-1.5">
                                                        <Button
                                                            type="button"
                                                            size="xs"
                                                            disabled={busyAction === `checkin-${loan.id}`}
                                                            onClick={() => handleCheckin(loan.id)}
                                                            className="gap-1"
                                                        >
                                                            <RotateCcw className="size-3" />
                                                            Return
                                                        </Button>
                                                        <Button
                                                            type="button"
                                                            size="xs"
                                                            variant="outline"
                                                            disabled={!loan.can_renew || busyAction === `renew-${loan.id}`}
                                                            onClick={() => handleRenew(loan.id)}
                                                            className="gap-1"
                                                        >
                                                            <RefreshCw className="size-3" />
                                                            Renew ({loan.renewals_count}/{loan.max_renewals})
                                                        </Button>
                                                        <Button
                                                            type="button"
                                                            size="xs"
                                                            variant="ghost"
                                                            disabled={busyAction === `lost-${loan.id}`}
                                                            onClick={() => handleMarkLost(loan.id)}
                                                            className="text-destructive hover:text-destructive"
                                                        >
                                                            Mark Lost
                                                        </Button>
                                                    </div>
                                                </div>
                                            ))
                                        )}
                                    </div>

                                    {/* Active Book Reservations / Pickups */}
                                    {patron.book_holds && patron.book_holds.length > 0 && (
                                        <div className="space-y-2">
                                            <p className="text-muted-foreground text-xs font-semibold tracking-wider uppercase">
                                                Book Holds &amp; Pickups ({patron.book_holds.length})
                                            </p>
                                            {patron.book_holds.map((hold) => (
                                                <div
                                                    key={hold.id}
                                                    className="border-border/70 bg-background/80 flex flex-wrap items-center justify-between gap-2 rounded-xl border p-3 text-xs"
                                                >
                                                    <div className="min-w-0">
                                                        <p className="text-foreground truncate font-semibold">{hold.book_title}</p>
                                                        <p className="text-muted-foreground text-[11px]">
                                                            {hold.status === "ready"
                                                                ? `${hold.accession_number ? `Copy ${hold.accession_number} · ` : ""}Pickup by ${formatDate(hold.expires_at)}`
                                                                : `Waitlist position #${hold.queue_position}`}
                                                        </p>
                                                    </div>
                                                    <div className="flex items-center gap-1.5">
                                                        <Badge
                                                            variant={hold.status === "ready" ? "success-light" : "warning-light"}
                                                            size="xs"
                                                            radius="full"
                                                        >
                                                            {hold.status_label}
                                                        </Badge>
                                                        {hold.status === "ready" && (
                                                            <Button
                                                                type="button"
                                                                size="xs"
                                                                disabled={busyAction === `fulfill-hold-${hold.id}`}
                                                                onClick={() => handleFulfillPickupHold(hold)}
                                                            >
                                                                Check Out
                                                            </Button>
                                                        )}
                                                    </div>
                                                </div>
                                            ))}
                                        </div>
                                    )}

                                    {/* Open Fines */}
                                    {patron.open_fines.length > 0 && (
                                        <div className="space-y-2">
                                            <p className="text-muted-foreground text-xs font-semibold tracking-wider uppercase">
                                                Open Fines ({patron.open_fines.length})
                                            </p>
                                            {patron.open_fines.map((fine) => (
                                                <div
                                                    key={fine.id}
                                                    className="border-border/70 bg-background/80 flex flex-wrap items-center justify-between gap-2 rounded-xl border p-3 text-xs"
                                                >
                                                    <div>
                                                        <p className="font-semibold capitalize">
                                                            {fine.reason} · Balance {fine.balance.toFixed(2)}
                                                        </p>
                                                        <p className="text-muted-foreground text-[11px]">{fine.book_title ?? "Library fine"}</p>
                                                    </div>
                                                    <div className="flex gap-1.5">
                                                        <Button
                                                            type="button"
                                                            size="xs"
                                                            disabled={busyAction === `pay-${fine.id}`}
                                                            onClick={() => handlePayFine(fine)}
                                                        >
                                                            Mark Paid
                                                        </Button>
                                                        <Button
                                                            type="button"
                                                            size="xs"
                                                            variant="outline"
                                                            disabled={busyAction === `waive-${fine.id}`}
                                                            onClick={() => handleWaiveFine(fine)}
                                                        >
                                                            Waive
                                                        </Button>
                                                    </div>
                                                </div>
                                            ))}
                                        </div>
                                    )}
                                </div>
                            ) : (
                                <div className="text-muted-foreground rounded-xl border border-dashed py-10 text-center text-xs">
                                    Scan a student or faculty Digital ID QR code to view borrowing eligibility, active loans, and holds.
                                </div>
                            )}
                        </FramePanel>
                    </Frame>

                    {/* Right: Item Scanner & Checkout / Quick Return */}
                    <Frame variant="default" spacing="sm" className="border-border/80 bg-card/70 shadow-xs">
                        <FramePanel className="space-y-4 p-5">
                            <div className="flex items-center gap-2.5">
                                <IconTile variant="soft" size="sm" className="text-emerald-600 dark:text-emerald-400">
                                    <Barcode />
                                </IconTile>
                                <div>
                                    <h2 className="text-foreground font-serif text-base font-semibold">2. Scan Book / Copy</h2>
                                    <p className="text-muted-foreground text-xs">Scan barcode, accession number, ISBN, or search by title.</p>
                                </div>
                            </div>

                            <form onSubmit={handleItemLookup} className="flex gap-2">
                                <Input
                                    ref={itemInputRef}
                                    value={itemQuery}
                                    onChange={(e) => setItemQuery(e.target.value)}
                                    placeholder="Scan barcode, accession no., or ISBN..."
                                />
                                <Button type="submit" variant="secondary" disabled={itemLoading} className="shrink-0 gap-1.5">
                                    <BookCheck className="size-4" />
                                    {itemLoading ? "Scanning…" : "Find Item"}
                                </Button>
                            </form>

                            <div className="flex items-center gap-2">
                                <Label className="text-muted-foreground shrink-0 text-xs">Return condition:</Label>
                                <Select value={returnCondition} onValueChange={setReturnCondition}>
                                    <SelectTrigger className="h-8 w-40 text-xs">
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {conditions.map((c) => (
                                            <SelectItem key={c.value} value={c.value}>
                                                {c.label}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            </div>

                            {item ? (
                                <div className="border-border/70 bg-background/80 space-y-4 rounded-xl border p-4">
                                    <div className="space-y-1">
                                        <div className="flex flex-wrap items-center gap-1.5">
                                            <Badge variant="outline" size="xs" radius="full">
                                                {item.book.material_type_label}
                                            </Badge>
                                            {item.copy ? (
                                                <Badge
                                                    variant={item.copy.is_available_for_loan ? "success-light" : "warning-light"}
                                                    size="xs"
                                                    radius="full"
                                                >
                                                    Copy {item.copy.accession_number} · {item.copy.status_label}
                                                </Badge>
                                            ) : (
                                                <Badge
                                                    variant={item.book.available_copies > 0 ? "success-light" : "destructive-light"}
                                                    size="xs"
                                                    radius="full"
                                                >
                                                    {item.book.available_copies} / {item.book.total_copies} available
                                                </Badge>
                                            )}
                                        </div>
                                        <h3 className="text-foreground font-serif text-lg font-semibold">{item.book.title}</h3>
                                        <p className="text-muted-foreground text-xs">
                                            {item.book.author ?? "Unknown author"}
                                            {item.book.call_number ? ` · Call: ${item.book.call_number}` : ""}
                                            {item.book.isbn ? ` · ISBN: ${item.book.isbn}` : ""}
                                        </p>
                                    </div>

                                    {item.active_borrow ? (
                                        <div className="space-y-3 rounded-xl border border-amber-500/30 bg-amber-500/10 p-3.5 text-xs">
                                            <p className="font-semibold text-amber-800 dark:text-amber-200">
                                                Currently checked out to {item.active_borrow.borrower_name ?? "Patron"}
                                            </p>
                                            <p className="text-muted-foreground">
                                                Due {formatDate(item.active_borrow.due_date)}
                                                {item.active_borrow.is_overdue ? ` (${item.active_borrow.days_overdue} days overdue)` : ""}
                                            </p>
                                            <Button
                                                type="button"
                                                disabled={busyAction === `checkin-${item.active_borrow.id}`}
                                                onClick={() => handleCheckin(item.active_borrow!.id)}
                                                className="w-full gap-2"
                                            >
                                                <CheckCircle2 className="size-4" />
                                                One-Click Check-In (Return Copy)
                                            </Button>
                                        </div>
                                    ) : (
                                        <div className="space-y-3">
                                            <div className="flex items-start gap-2">
                                                <Checkbox
                                                    id="override-policy"
                                                    checked={overridePolicy}
                                                    onCheckedChange={(v) => setOverridePolicy(v === true)}
                                                />
                                                <div className="space-y-1">
                                                    <Label htmlFor="override-policy" className="text-xs font-medium">
                                                        Override circulation policy (audited)
                                                    </Label>
                                                    {overridePolicy && (
                                                        <Input
                                                            value={overrideReason}
                                                            onChange={(e) => setOverrideReason(e.target.value)}
                                                            placeholder="Required audit reason for override..."
                                                            className="h-8 text-xs"
                                                        />
                                                    )}
                                                </div>
                                            </div>

                                            <Button
                                                type="button"
                                                disabled={!patron || busyAction === "checkout"}
                                                onClick={handleCheckout}
                                                className="w-full gap-2"
                                            >
                                                <BookCheck className="size-4" />
                                                {patron ? `Check Out to ${patron.user.name}` : "Identify a patron on the left to check out"}
                                            </Button>
                                        </div>
                                    )}
                                </div>
                            ) : (
                                <div className="text-muted-foreground rounded-xl border border-dashed py-10 text-center text-xs">
                                    Scan a copy barcode or enter an ISBN to check out an available copy or immediately check in a returned copy.
                                </div>
                            )}

                            {/* Recent Desk Activity */}
                            <div className="space-y-2 border-t pt-4">
                                <p className="text-muted-foreground text-xs font-semibold tracking-wider uppercase">Recent Desk Activity</p>
                                {recent_activity.length === 0 ? (
                                    <p className="text-muted-foreground text-xs">No recent circulation activity.</p>
                                ) : (
                                    <div className="space-y-1.5">
                                        {recent_activity.slice(0, 6).map((entry) => (
                                            <div
                                                key={entry.id}
                                                className="border-border/60 bg-background/60 flex items-center justify-between gap-2 rounded-lg border px-3 py-2 text-xs"
                                            >
                                                <div className="min-w-0">
                                                    <p className="truncate font-medium">{entry.book_title}</p>
                                                    <p className="text-muted-foreground truncate text-[11px]">
                                                        {entry.borrower_name}
                                                        {entry.accession_number ? ` · ${entry.accession_number}` : ""}
                                                    </p>
                                                </div>
                                                <Badge
                                                    variant={
                                                        entry.is_overdue
                                                            ? "destructive-light"
                                                            : entry.status === "returned"
                                                              ? "success-light"
                                                              : "warning-light"
                                                    }
                                                    size="xs"
                                                    radius="full"
                                                    className="shrink-0 capitalize"
                                                >
                                                    {entry.is_overdue ? `Overdue (${entry.days_overdue}d)` : entry.status}
                                                </Badge>
                                            </div>
                                        ))}
                                    </div>
                                )}
                            </div>
                        </FramePanel>
                    </Frame>
                </div>
            </div>
        </AdminLayout>
    );
}

function MetricTile({
    label,
    value,
    icon: Icon,
    highlight,
}: {
    label: string;
    value: string;
    icon: React.ComponentType<{ className?: string }>;
    highlight?: "danger";
}) {
    return (
        <div className="border-border/70 bg-background/85 flex items-center justify-between rounded-xl border p-3.5 shadow-2xs">
            <div>
                <p className="text-muted-foreground text-[11px] font-semibold tracking-wide uppercase">{label}</p>
                <p className={cn("font-serif text-2xl font-bold tabular-nums", highlight === "danger" ? "text-rose-600" : "text-foreground")}>
                    {value}
                </p>
            </div>
            <IconTile variant="soft" size="sm" className={highlight === "danger" ? "text-rose-500" : "text-primary"}>
                <Icon />
            </IconTile>
        </div>
    );
}
