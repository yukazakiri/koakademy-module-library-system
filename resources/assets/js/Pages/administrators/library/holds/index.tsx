import AdminLayout from "@/components/administrators/admin-layout";
import { Badge } from "@/components/reui/badge";
import { Frame, FramePanel } from "@/components/reui/frame";
import { IconTile } from "@/components/reui/icon-tile";
import { Button, buttonVariants } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from "@/components/ui/table";
import { cn } from "@/lib/utils";
import type { User } from "@/types/user";
import { Head, Link, router } from "@inertiajs/react";
import { BookmarkCheck, CheckCircle2, Clock, QrCode, Search, TimerOff, XCircle } from "lucide-react";
import { useEffect, useState, type FormEvent } from "react";
import { toast } from "sonner";

interface HoldRow {
    id: number;
    book_id: number;
    book_title: string;
    book_call_number?: string | null;
    book_copy_id?: number | null;
    accession_number?: string | null;
    barcode?: string | null;
    user_id: number;
    patron_name: string;
    patron_email?: string | null;
    status: "queued" | "ready" | "fulfilled" | "cancelled" | "expired";
    status_label: string;
    queue_position: number;
    placed_at?: string | null;
    ready_at?: string | null;
    expires_at?: string | null;
    is_pickup_expired: boolean;
    fulfilled_at?: string | null;
    cancelled_at?: string | null;
    notes?: string | null;
}

interface PaginatedHolds {
    data: HoldRow[];
    current_page: number;
    last_page: number;
    total: number;
    links: Array<{ url: string | null; label: string; active: boolean }>;
}

interface Props {
    user: User;
    holds: PaginatedHolds;
    stats: {
        ready: number;
        queued: number;
        expired_ready: number;
        fulfilled_today: number;
    };
    filters: {
        search: string;
        status: string;
    };
    flash?: { type: "success" | "error"; message: string } | null;
}

const formatDate = (value?: string | null) => {
    if (!value) return "—";
    return new Date(value).toLocaleDateString(undefined, { month: "short", day: "numeric", year: "numeric" });
};

const statusBadgeVariant = (status: HoldRow["status"], expired: boolean) => {
    if (status === "ready" && expired) return "destructive-light" as const;
    switch (status) {
        case "ready":
            return "success-light" as const;
        case "queued":
            return "warning-light" as const;
        case "fulfilled":
            return "info-light" as const;
        case "expired":
        case "cancelled":
        default:
            return "invert-light" as const;
    }
};

export default function AdministratorLibraryHoldsIndex({ user, holds, stats, filters, flash }: Props) {
    const [search, setSearch] = useState(filters.search ?? "");
    const [busyId, setBusyId] = useState<string | null>(null);

    useEffect(() => {
        if (flash?.message) {
            if (flash.type === "error") toast.error(flash.message);
            else toast.success(flash.message);
        }
    }, [flash]);

    const applyFilter = (nextStatus: string, nextSearch = search) => {
        router.get(
            "/administrators/library/holds",
            {
                status: nextStatus,
                search: nextSearch.trim() || undefined,
            },
            { preserveState: true, replace: true },
        );
    };

    const handleSearch = (event: FormEvent) => {
        event.preventDefault();
        applyFilter(filters.status, search);
    };

    const handleFulfill = (hold: HoldRow) => {
        setBusyId(`fulfill-${hold.id}`);
        router.post(
            `/administrators/library/holds/${hold.id}/fulfill`,
            {},
            {
                preserveScroll: true,
                onFinish: () => setBusyId(null),
            },
        );
    };

    const handleCancel = (hold: HoldRow) => {
        setBusyId(`cancel-${hold.id}`);
        router.post(
            `/administrators/library/holds/${hold.id}/cancel`,
            { notes: "Cancelled by librarian from Holds Queue" },
            {
                preserveScroll: true,
                onFinish: () => setBusyId(null),
            },
        );
    };

    const handleExpireOverdue = () => {
        setBusyId("expire-overdue");
        router.post(
            "/administrators/library/holds/expire-overdue",
            {},
            {
                preserveScroll: true,
                onFinish: () => setBusyId(null),
            },
        );
    };

    const tabs = [
        { key: "active", label: `Active (${stats.ready + stats.queued})` },
        { key: "ready", label: `Ready for Pickup (${stats.ready})` },
        { key: "queued", label: `Waitlist (${stats.queued})` },
        { key: "fulfilled", label: "Fulfilled" },
        { key: "expired", label: "Expired" },
        { key: "cancelled", label: "Cancelled" },
        { key: "all", label: "All" },
    ];

    return (
        <AdminLayout user={user} title="Holds & Waitlists">
            <Head title="Administrators • Library Holds & Waitlists" />

            <div className="flex flex-col gap-6">
                <Frame variant="default" spacing="sm" className="border-border/80 bg-card/60 overflow-hidden shadow-xs">
                    <FramePanel className="via-background bg-linear-to-br from-indigo-500/10 to-emerald-500/10 p-5 md:p-6">
                        <div className="flex flex-col gap-4 lg:flex-row lg:items-center lg:justify-between">
                            <div className="flex items-start gap-3">
                                <IconTile variant="soft" size="md" className="text-indigo-600 dark:text-indigo-400">
                                    <BookmarkCheck />
                                </IconTile>
                                <div className="space-y-1">
                                    <h1 className="text-foreground font-serif text-xl font-semibold tracking-tight md:text-2xl">
                                        Holds, Pickups &amp; FIFO Waitlists
                                    </h1>
                                    <p className="text-muted-foreground text-xs md:text-sm">
                                        Manage reserved copies on the pickup shelf, fulfill checkouts in one click, and sweep expired holds.
                                    </p>
                                </div>
                            </div>
                            <div className="flex flex-wrap items-center gap-2">
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    disabled={busyId === "expire-overdue"}
                                    onClick={handleExpireOverdue}
                                    className="gap-1.5"
                                >
                                    <TimerOff className="size-4" />
                                    {busyId === "expire-overdue" ? "Sweeping…" : `Expire Overdue (${stats.expired_ready})`}
                                </Button>
                                <Link
                                    href="/administrators/library/circulation"
                                    className={cn(buttonVariants({ size: "sm" }), "gap-1.5")}
                                >
                                    <QrCode className="size-4" />
                                    Circulation Desk
                                </Link>
                            </div>
                        </div>

                        <div className="mt-5 grid grid-cols-2 gap-3 md:grid-cols-4">
                            <div className="border-border/70 bg-background/80 rounded-xl border p-3">
                                <p className="text-muted-foreground text-[11px] font-medium uppercase">Ready for Pickup</p>
                                <p className="text-foreground mt-1 text-2xl font-bold tabular-nums">{stats.ready}</p>
                            </div>
                            <div className="border-border/70 bg-background/80 rounded-xl border p-3">
                                <p className="text-muted-foreground text-[11px] font-medium uppercase">In FIFO Waitlist</p>
                                <p className="text-foreground mt-1 text-2xl font-bold tabular-nums">{stats.queued}</p>
                            </div>
                            <div className="border-border/70 bg-background/80 rounded-xl border p-3">
                                <p className="text-muted-foreground text-[11px] font-medium uppercase">Past Pickup Window</p>
                                <p className="mt-1 text-2xl font-bold text-rose-600 tabular-nums dark:text-rose-400">
                                    {stats.expired_ready}
                                </p>
                            </div>
                            <div className="border-border/70 bg-background/80 rounded-xl border p-3">
                                <p className="text-muted-foreground text-[11px] font-medium uppercase">Fulfilled Today</p>
                                <p className="mt-1 text-2xl font-bold text-emerald-600 tabular-nums dark:text-emerald-400">
                                    {stats.fulfilled_today}
                                </p>
                            </div>
                        </div>
                    </FramePanel>
                </Frame>

                <Frame variant="default" spacing="sm" className="border-border/80 bg-card/70 shadow-xs">
                    <FramePanel className="space-y-4 p-5">
                        <div className="flex flex-col gap-3 lg:flex-row lg:items-center lg:justify-between">
                            <div className="flex flex-wrap items-center gap-1.5">
                                {tabs.map((tab) => (
                                    <button
                                        key={tab.key}
                                        type="button"
                                        onClick={() => applyFilter(tab.key)}
                                        className={cn(
                                            "rounded-lg px-3 py-1.5 text-xs font-medium transition-colors",
                                            filters.status === tab.key
                                                ? "bg-primary text-primary-foreground"
                                                : "bg-muted/60 text-muted-foreground hover:text-foreground",
                                        )}
                                    >
                                        {tab.label}
                                    </button>
                                ))}
                            </div>
                            <form onSubmit={handleSearch} className="flex w-full max-w-sm gap-2">
                                <div className="relative flex-1">
                                    <Search className="text-muted-foreground pointer-events-none absolute top-1/2 left-2.5 size-3.5 -translate-y-1/2" />
                                    <Input
                                        value={search}
                                        onChange={(e) => setSearch(e.target.value)}
                                        placeholder="Search book, patron, or copy..."
                                        className="h-8 pl-8 text-xs"
                                    />
                                </div>
                                <Button type="submit" size="sm" variant="secondary" className="h-8 text-xs">
                                    Search
                                </Button>
                            </form>
                        </div>

                        <div className="overflow-x-auto rounded-xl border">
                            <Table>
                                <TableHeader>
                                    <TableRow>
                                        <TableHead>Book &amp; Copy</TableHead>
                                        <TableHead>Patron</TableHead>
                                        <TableHead>Status</TableHead>
                                        <TableHead>Placed / Pickup Window</TableHead>
                                        <TableHead className="text-right">Actions</TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {holds.data.length === 0 ? (
                                        <TableRow>
                                            <TableCell colSpan={5} className="text-muted-foreground py-10 text-center text-xs">
                                                No holds match this filter.
                                            </TableCell>
                                        </TableRow>
                                    ) : (
                                        holds.data.map((hold) => (
                                            <TableRow key={hold.id}>
                                                <TableCell>
                                                    <div className="font-medium">{hold.book_title}</div>
                                                    <div className="text-muted-foreground mt-0.5 flex flex-wrap gap-2 text-[11px]">
                                                        {hold.accession_number && (
                                                            <span className="font-mono font-semibold text-foreground">
                                                                Copy {hold.accession_number}
                                                            </span>
                                                        )}
                                                        {hold.book_call_number && <span className="font-mono">{hold.book_call_number}</span>}
                                                    </div>
                                                </TableCell>
                                                <TableCell>
                                                    <div className="font-medium">{hold.patron_name}</div>
                                                    {hold.patron_email && (
                                                        <div className="text-muted-foreground text-[11px]">{hold.patron_email}</div>
                                                    )}
                                                </TableCell>
                                                <TableCell>
                                                    <Badge variant={statusBadgeVariant(hold.status, hold.is_pickup_expired)} size="xs" radius="full">
                                                        {hold.status === "queued"
                                                            ? `Waitlist #${hold.queue_position}`
                                                            : hold.is_pickup_expired
                                                              ? "Pickup Expired"
                                                              : hold.status_label}
                                                    </Badge>
                                                </TableCell>
                                                <TableCell className="text-xs">
                                                    <div>Placed {formatDate(hold.placed_at)}</div>
                                                    {hold.status === "ready" && hold.expires_at && (
                                                        <div
                                                            className={cn(
                                                                "mt-0.5 flex items-center gap-1 text-[11px]",
                                                                hold.is_pickup_expired ? "font-semibold text-rose-600" : "text-emerald-700 dark:text-emerald-400",
                                                            )}
                                                        >
                                                            <Clock className="size-3" />
                                                            Pickup by {formatDate(hold.expires_at)}
                                                        </div>
                                                    )}
                                                </TableCell>
                                                <TableCell className="text-right">
                                                    <div className="flex justify-end gap-1.5">
                                                        {hold.status === "ready" && (
                                                            <Button
                                                                type="button"
                                                                size="xs"
                                                                disabled={busyId === `fulfill-${hold.id}`}
                                                                onClick={() => handleFulfill(hold)}
                                                                className="gap-1"
                                                            >
                                                                <CheckCircle2 className="size-3" />
                                                                Check Out
                                                            </Button>
                                                        )}
                                                        {(hold.status === "ready" || hold.status === "queued") && (
                                                            <Button
                                                                type="button"
                                                                size="xs"
                                                                variant="outline"
                                                                disabled={busyId === `cancel-${hold.id}`}
                                                                onClick={() => handleCancel(hold)}
                                                                className="gap-1"
                                                            >
                                                                <XCircle className="size-3" />
                                                                Cancel
                                                            </Button>
                                                        )}
                                                    </div>
                                                </TableCell>
                                            </TableRow>
                                        ))
                                    )}
                                </TableBody>
                            </Table>
                        </div>

                        {holds.last_page > 1 && (
                            <div className="flex items-center justify-between pt-2 text-xs">
                                <span className="text-muted-foreground">
                                    Page {holds.current_page} of {holds.last_page} ({holds.total} total)
                                </span>
                                <div className="flex flex-wrap gap-1">
                                    {holds.links.map((link, idx) => (
                                        <Button
                                            key={idx}
                                            type="button"
                                            size="xs"
                                            variant={link.active ? "default" : "outline"}
                                            disabled={!link.url}
                                            onClick={() => link.url && router.visit(link.url, { preserveState: true })}
                                            dangerouslySetInnerHTML={{ __html: link.label }}
                                        />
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
