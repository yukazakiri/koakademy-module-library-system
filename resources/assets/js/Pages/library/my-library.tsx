import { Badge } from "@/components/reui/badge";
import { Frame, FramePanel } from "@/components/reui/frame";
import { IconTile } from "@/components/reui/icon-tile";
import { Button, buttonVariants } from "@/components/ui/button";
import { cn } from "@/lib/utils";
import { index as libraryIndex } from "@/routes/library";
import { show as showBook } from "@/routes/library/books";
import type { User } from "@/types/user";
import { Head, Link, router } from "@inertiajs/react";
import {
    AlertTriangle,
    ArrowLeft,
    BookmarkCheck,
    BookOpen,
    CheckCircle2,
    Clock,
    CreditCard,
    History,
    LibraryBig,
    RefreshCw,
    ShieldAlert,
    ShieldCheck,
    XCircle,
} from "lucide-react";
import { useEffect, useState } from "react";
import { toast } from "sonner";
import { LibraryShell } from "./components/library-shell";

interface ActiveLoanItem {
    id: number;
    book_id: number;
    book_title: string;
    call_number?: string | null;
    accession_number?: string | null;
    borrowed_at?: string | null;
    due_date?: string | null;
    is_overdue: boolean;
    days_overdue: number;
    accrued_fine: number;
    renewals_count: number;
    max_renewals: number;
    renewal_days: number;
    has_hold_queue: boolean;
    can_self_renew: boolean;
    renew_block_reason?: string | null;
}

interface PatronHoldItem {
    id: number;
    book_id: number;
    book_title: string;
    call_number?: string | null;
    accession_number?: string | null;
    shelf_location?: string | null;
    status: "queued" | "ready" | "fulfilled" | "cancelled" | "expired";
    status_label: string;
    is_active: boolean;
    queue_position: number;
    placed_at?: string | null;
    ready_at?: string | null;
    expires_at?: string | null;
    fulfilled_at?: string | null;
    cancelled_at?: string | null;
}

interface FineItem {
    id: number;
    borrow_record_id: number;
    book_title?: string | null;
    reason: string;
    amount: number;
    amount_paid: number;
    balance: number;
    status: string;
    assessed_at?: string | null;
    paid_at?: string | null;
    notes?: string | null;
}

interface HistoryItem {
    id: number;
    book_id: number;
    book_title: string;
    accession_number?: string | null;
    borrowed_at?: string | null;
    due_date?: string | null;
    returned_at?: string | null;
    status: string;
    renewals_count: number;
}

interface ClearanceHoldItem {
    id: number;
    title: string;
    reason: string;
    blocks_enrollment: boolean;
    placed_at?: string | null;
}

interface Props {
    auth?: { user?: User | null };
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
        ready_pickups: number;
        queued_holds: number;
        unpaid_fines: number;
        history_count: number;
        clearance_holds: number;
    };
    active_loans: ActiveLoanItem[];
    holds: PatronHoldItem[];
    fines: FineItem[];
    history: HistoryItem[];
    clearance_holds: ClearanceHoldItem[];
    flash?: { type: "success" | "error"; message: string } | null;
}

const formatDate = (value?: string | null) => {
    if (!value) return "—";
    return new Date(value).toLocaleDateString(undefined, { month: "short", day: "numeric", year: "numeric" });
};

export default function PatronMyLibrary({ auth, policy, stats, active_loans, holds, fines, history, clearance_holds, flash }: Props) {
    const user = auth?.user ?? null;
    const [tab, setTab] = useState<"loans" | "holds" | "fines" | "history">("loans");
    const [busyKey, setBusyKey] = useState<string | null>(null);

    useEffect(() => {
        if (flash?.message) {
            if (flash.type === "error") toast.error(flash.message);
            else toast.success(flash.message);
        }
    }, [flash]);

    const handleRenew = (loanId: number) => {
        setBusyKey(`renew-${loanId}`);
        router.post(
            `/library/my-library/loans/${loanId}/renew`,
            {},
            {
                preserveScroll: true,
                onFinish: () => setBusyKey(null),
            },
        );
    };

    const handleCancelHold = (holdId: number) => {
        setBusyKey(`cancel-${holdId}`);
        router.delete(`/library/holds/${holdId}`, {
            preserveScroll: true,
            onFinish: () => setBusyKey(null),
        });
    };

    const activeHolds = holds.filter((h) => h.is_active);
    const pastHolds = holds.filter((h) => !h.is_active);

    return (
        <LibraryShell user={user}>
            <Head title="My Library • KoAkademy" />

            <div className="flex flex-col gap-5 sm:gap-6">
                {/* Hero Header */}
                <Frame variant="default" spacing="sm" className="border-border/80 bg-card/70 overflow-hidden shadow-xs">
                    <FramePanel className="via-background bg-linear-to-br from-emerald-500/10 to-sky-500/10 p-5 md:p-6">
                        <div className="flex flex-col gap-4 lg:flex-row lg:items-center lg:justify-between">
                            <div className="space-y-1.5">
                                <Link
                                    href={libraryIndex.url()}
                                    className="text-muted-foreground hover:text-foreground inline-flex items-center gap-1.5 text-xs font-medium"
                                >
                                    <ArrowLeft className="size-3.5" />
                                    Back to Library Catalog
                                </Link>
                                <h1 className="text-foreground font-serif text-xl font-semibold tracking-tight md:text-2xl">
                                    My Library Account
                                </h1>
                                <p className="text-muted-foreground text-xs sm:text-sm">
                                    Manage active loans, self-service renewals, pickup holds, fines, and library clearance status.
                                </p>
                            </div>
                            <div className="flex flex-wrap items-center gap-2 text-xs">
                                <Badge variant="outline" radius="full" size="sm" className="bg-background/80 capitalize">
                                    Quota: {stats.active_loans}/{policy.max_active_loans} loans · {policy.loan_days}d term
                                </Badge>
                                <Badge
                                    variant={stats.clearance_holds > 0 ? "destructive-light" : "success-light"}
                                    radius="full"
                                    size="sm"
                                >
                                    {stats.clearance_holds > 0 ? (
                                        <>
                                            <ShieldAlert className="mr-1 size-3.5" />
                                            Clearance Hold Active
                                        </>
                                    ) : (
                                        <>
                                            <ShieldCheck className="mr-1 size-3.5" />
                                            Library Cleared
                                        </>
                                    )}
                                </Badge>
                            </div>
                        </div>

                        <div className="mt-5 grid grid-cols-2 gap-3 md:grid-cols-4">
                            <div className="border-border/70 bg-background/85 rounded-xl border p-3">
                                <p className="text-muted-foreground text-[11px] font-medium uppercase">Active Loans</p>
                                <p className="text-foreground mt-1 text-2xl font-bold tabular-nums">
                                    {stats.active_loans}
                                    <span className="text-muted-foreground text-sm font-normal">/{policy.max_active_loans}</span>
                                </p>
                            </div>
                            <div className="border-border/70 bg-background/85 rounded-xl border p-3">
                                <p className="text-muted-foreground text-[11px] font-medium uppercase">Ready for Pickup</p>
                                <p className="mt-1 text-2xl font-bold text-emerald-600 tabular-nums dark:text-emerald-400">
                                    {stats.ready_pickups}
                                </p>
                            </div>
                            <div className="border-border/70 bg-background/85 rounded-xl border p-3">
                                <p className="text-muted-foreground text-[11px] font-medium uppercase">Overdue Loans</p>
                                <p
                                    className={cn(
                                        "mt-1 text-2xl font-bold tabular-nums",
                                        stats.overdue_count > 0 ? "text-rose-600 dark:text-rose-400" : "text-foreground",
                                    )}
                                >
                                    {stats.overdue_count}
                                </p>
                            </div>
                            <div className="border-border/70 bg-background/85 rounded-xl border p-3">
                                <p className="text-muted-foreground text-[11px] font-medium uppercase">Unpaid Fines</p>
                                <p
                                    className={cn(
                                        "mt-1 text-2xl font-bold tabular-nums",
                                        stats.unpaid_fines > 0 ? "text-amber-600 dark:text-amber-400" : "text-foreground",
                                    )}
                                >
                                    {stats.unpaid_fines.toFixed(2)}
                                </p>
                            </div>
                        </div>
                    </FramePanel>
                </Frame>

                {/* Alert Banners */}
                {clearance_holds.length > 0 && (
                    <div className="flex items-start gap-3 rounded-2xl border border-rose-500/30 bg-rose-500/10 p-4 text-xs text-rose-900 dark:text-rose-200">
                        <AlertTriangle className="mt-0.5 size-4 shrink-0" />
                        <div className="space-y-1">
                            <p className="font-semibold">Active Library Enrollment Clearance Hold</p>
                            {clearance_holds.map((hold) => (
                                <p key={hold.id}>
                                    <strong>{hold.title}:</strong> {hold.reason}
                                </p>
                            ))}
                            <p className="text-rose-800/80 dark:text-rose-200/80">
                                Return overdue items and settle any open fines at the circulation desk to automatically release this hold.
                            </p>
                        </div>
                    </div>
                )}

                {stats.ready_pickups > 0 && (
                    <div className="flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-emerald-500/30 bg-emerald-500/10 p-4 text-xs text-emerald-900 dark:text-emerald-200">
                        <div className="flex items-center gap-2.5">
                            <CheckCircle2 className="size-4 shrink-0" />
                            <span>
                                You have <strong>{stats.ready_pickups}</strong> reserved book(s) ready at the circulation pickup shelf!
                            </span>
                        </div>
                        <Button type="button" size="xs" variant="outline" onClick={() => setTab("holds")}>
                            View Pickup Details
                        </Button>
                    </div>
                )}

                {/* Navigation Tabs */}
                <div className="flex flex-wrap items-center gap-2">
                    {[
                        { id: "loans" as const, label: `Active Loans (${stats.active_loans})`, icon: BookOpen },
                        { id: "holds" as const, label: `Holds & Waitlist (${activeHolds.length})`, icon: BookmarkCheck },
                        { id: "fines" as const, label: `Fines & Clearance`, icon: CreditCard },
                        { id: "history" as const, label: `Borrow History (${stats.history_count})`, icon: History },
                    ].map((item) => {
                        const Icon = item.icon;
                        return (
                            <button
                                key={item.id}
                                type="button"
                                onClick={() => setTab(item.id)}
                                className={cn(
                                    "inline-flex items-center gap-1.5 rounded-xl px-3.5 py-2 text-xs font-medium transition-colors",
                                    tab === item.id
                                        ? "bg-primary text-primary-foreground shadow-xs"
                                        : "border-border/70 bg-card/70 text-muted-foreground hover:text-foreground border",
                                )}
                            >
                                <Icon className="size-3.5" />
                                {item.label}
                            </button>
                        );
                    })}
                </div>

                {/* Tab 1: Active Loans */}
                {tab === "loans" && (
                    <Frame variant="default" spacing="sm" className="border-border/80 bg-card/70 shadow-xs">
                        <FramePanel className="space-y-3 p-5">
                            {active_loans.length === 0 ? (
                                <div className="py-10 text-center">
                                    <IconTile variant="soft" size="md" className="mx-auto mb-3 text-muted-foreground">
                                        <LibraryBig />
                                    </IconTile>
                                    <p className="text-foreground text-sm font-semibold">No active physical loans</p>
                                    <p className="text-muted-foreground mt-1 text-xs">
                                        Browse the campus catalog to reserve books for pickup or read digital editions online.
                                    </p>
                                    <Link href={libraryIndex.url()} className={cn(buttonVariants({ size: "sm" }), "mt-4")}>
                                        Browse Catalog
                                    </Link>
                                </div>
                            ) : (
                                active_loans.map((loan) => (
                                    <div
                                        key={loan.id}
                                        className="border-border/70 bg-background/80 flex flex-col justify-between gap-3 rounded-xl border p-4 sm:flex-row sm:items-center"
                                    >
                                        <div className="min-w-0 space-y-1">
                                            <div className="flex flex-wrap items-center gap-2">
                                                <Link
                                                    href={showBook.url(loan.book_id)}
                                                    className="text-foreground hover:text-primary truncate font-serif text-base font-semibold"
                                                >
                                                    {loan.book_title}
                                                </Link>
                                                <Badge
                                                    variant={loan.is_overdue ? "destructive-light" : "warning-light"}
                                                    size="xs"
                                                    radius="full"
                                                >
                                                    {loan.is_overdue ? `${loan.days_overdue}d Overdue` : "Checked Out"}
                                                </Badge>
                                            </div>
                                            <p className="text-muted-foreground text-xs">
                                                {loan.accession_number ? `Copy ${loan.accession_number} · ` : ""}
                                                Borrowed {formatDate(loan.borrowed_at)} · Due{" "}
                                                <strong className={loan.is_overdue ? "text-rose-600 dark:text-rose-400" : "text-foreground"}>
                                                    {formatDate(loan.due_date)}
                                                </strong>
                                                {loan.accrued_fine > 0 ? ` · Est. fine ${loan.accrued_fine.toFixed(2)}` : ""}
                                            </p>
                                            {loan.renew_block_reason && (
                                                <p className="text-muted-foreground text-[11px]">{loan.renew_block_reason}</p>
                                            )}
                                        </div>
                                        <div className="flex shrink-0 items-center gap-2">
                                            <Button
                                                type="button"
                                                size="sm"
                                                variant={loan.can_self_renew ? "default" : "outline"}
                                                disabled={!loan.can_self_renew || busyKey === `renew-${loan.id}`}
                                                onClick={() => handleRenew(loan.id)}
                                                className="gap-1.5"
                                            >
                                                <RefreshCw className="size-3.5" />
                                                {busyKey === `renew-${loan.id}`
                                                    ? "Renewing…"
                                                    : `Renew (+${loan.renewal_days}d · ${loan.renewals_count}/${loan.max_renewals})`}
                                            </Button>
                                        </div>
                                    </div>
                                ))
                            )}
                        </FramePanel>
                    </Frame>
                )}

                {/* Tab 2: Holds & Waitlist */}
                {tab === "holds" && (
                    <Frame variant="default" spacing="sm" className="border-border/80 bg-card/70 shadow-xs">
                        <FramePanel className="space-y-4 p-5">
                            {activeHolds.length === 0 ? (
                                <p className="text-muted-foreground py-8 text-center text-xs">
                                    You do not have any active holds or waitlist reservations.
                                </p>
                            ) : (
                                <div className="space-y-3">
                                    {activeHolds.map((hold) => (
                                        <div
                                            key={hold.id}
                                            className="border-border/70 bg-background/80 flex flex-wrap items-center justify-between gap-3 rounded-xl border p-4 text-xs"
                                        >
                                            <div className="min-w-0 space-y-1">
                                                <div className="flex flex-wrap items-center gap-2">
                                                    <Link
                                                        href={showBook.url(hold.book_id)}
                                                        className="text-foreground hover:text-primary font-serif text-base font-semibold"
                                                    >
                                                        {hold.book_title}
                                                    </Link>
                                                    <Badge
                                                        variant={hold.status === "ready" ? "success-light" : "warning-light"}
                                                        size="xs"
                                                        radius="full"
                                                    >
                                                        {hold.status === "ready" ? "Ready for Pickup" : `Waitlist #${hold.queue_position}`}
                                                    </Badge>
                                                </div>
                                                <p className="text-muted-foreground">
                                                    {hold.status === "ready" ? (
                                                        <>
                                                            <Clock className="mr-1 inline size-3" />
                                                            {hold.accession_number ? `Copy ${hold.accession_number} · ` : ""}
                                                            Collect at circulation desk by <strong>{formatDate(hold.expires_at)}</strong>
                                                        </>
                                                    ) : (
                                                        <>Placed {formatDate(hold.placed_at)} · You will be notified once a copy is returned.</>
                                                    )}
                                                </p>
                                            </div>
                                            <Button
                                                type="button"
                                                size="sm"
                                                variant="outline"
                                                disabled={busyKey === `cancel-${hold.id}`}
                                                onClick={() => handleCancelHold(hold.id)}
                                                className="gap-1.5"
                                            >
                                                <XCircle className="size-3.5" />
                                                Cancel Hold
                                            </Button>
                                        </div>
                                    ))}
                                </div>
                            )}

                            {pastHolds.length > 0 && (
                                <div className="border-border/60 space-y-2 border-t pt-4">
                                    <p className="text-muted-foreground text-xs font-semibold uppercase">Recent Past Holds</p>
                                    {pastHolds.map((hold) => (
                                        <div key={hold.id} className="flex items-center justify-between text-xs">
                                            <Link href={showBook.url(hold.book_id)} className="hover:text-primary font-medium">
                                                {hold.book_title}
                                            </Link>
                                            <Badge variant="invert-light" size="xs" radius="full">
                                                {hold.status_label}
                                            </Badge>
                                        </div>
                                    ))}
                                </div>
                            )}
                        </FramePanel>
                    </Frame>
                )}

                {/* Tab 3: Fines & Clearance */}
                {tab === "fines" && (
                    <Frame variant="default" spacing="sm" className="border-border/80 bg-card/70 shadow-xs">
                        <FramePanel className="space-y-4 p-5">
                            {fines.length === 0 ? (
                                <div className="py-8 text-center text-xs">
                                    <CheckCircle2 className="mx-auto mb-2 size-8 text-emerald-500" />
                                    <p className="text-foreground font-semibold">No library fines on record</p>
                                    <p className="text-muted-foreground mt-1">
                                        Your account is in good standing (max unpaid threshold: {policy.max_unpaid_fines.toFixed(2)}).
                                    </p>
                                </div>
                            ) : (
                                fines.map((fine) => (
                                    <div
                                        key={fine.id}
                                        className="border-border/70 bg-background/80 flex flex-wrap items-center justify-between gap-3 rounded-xl border p-4 text-xs"
                                    >
                                        <div className="space-y-0.5">
                                            <p className="text-foreground font-semibold capitalize">
                                                {fine.reason} Fine — {fine.book_title ?? "Library Account"}
                                            </p>
                                            <p className="text-muted-foreground">
                                                Assessed {formatDate(fine.assessed_at)} · Total {fine.amount.toFixed(2)} · Paid{" "}
                                                {fine.amount_paid.toFixed(2)}
                                            </p>
                                            {fine.notes && <p className="text-muted-foreground text-[11px]">{fine.notes}</p>}
                                        </div>
                                        <div className="flex items-center gap-2">
                                            <span className="font-mono text-sm font-bold tabular-nums">
                                                Bal: {fine.balance.toFixed(2)}
                                            </span>
                                            <Badge
                                                variant={
                                                    fine.status === "paid" || fine.status === "waived"
                                                        ? "success-light"
                                                        : "destructive-light"
                                                }
                                                size="xs"
                                                radius="full"
                                                className="capitalize"
                                            >
                                                {fine.status}
                                            </Badge>
                                        </div>
                                    </div>
                                ))
                            )}
                        </FramePanel>
                    </Frame>
                )}

                {/* Tab 4: Borrow History */}
                {tab === "history" && (
                    <Frame variant="default" spacing="sm" className="border-border/80 bg-card/70 shadow-xs">
                        <FramePanel className="space-y-3 p-5">
                            {history.length === 0 ? (
                                <p className="text-muted-foreground py-8 text-center text-xs">No past borrowing history yet.</p>
                            ) : (
                                history.map((item) => (
                                    <div
                                        key={item.id}
                                        className="border-border/70 bg-background/80 flex flex-wrap items-center justify-between gap-2 rounded-xl border p-3.5 text-xs"
                                    >
                                        <div className="min-w-0">
                                            <Link href={showBook.url(item.book_id)} className="hover:text-primary font-semibold">
                                                {item.book_title}
                                            </Link>
                                            <p className="text-muted-foreground mt-0.5 text-[11px]">
                                                {item.accession_number ? `Copy ${item.accession_number} · ` : ""}
                                                Borrowed {formatDate(item.borrowed_at)} · Returned {formatDate(item.returned_at)}
                                            </p>
                                        </div>
                                        <Badge
                                            variant={item.status === "returned" ? "success-light" : "destructive-light"}
                                            size="xs"
                                            radius="full"
                                            className="capitalize"
                                        >
                                            {item.status}
                                        </Badge>
                                    </div>
                                ))
                            )}
                        </FramePanel>
                    </Frame>
                )}
            </div>
        </LibraryShell>
    );
}
