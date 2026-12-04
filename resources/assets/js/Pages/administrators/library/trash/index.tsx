import AdminLayout from "@/components/administrators/admin-layout";
import { Badge } from "@/components/reui/badge";
import { Frame, FramePanel } from "@/components/reui/frame";
import { IconTile } from "@/components/reui/icon-tile";
import { Button } from "@/components/ui/button";
import { cn } from "@/lib/utils";
import type { User } from "@/types/user";
import { Head, router } from "@inertiajs/react";
import { RotateCcw, Trash2 } from "lucide-react";
import { useEffect, useState } from "react";
import { toast } from "sonner";

interface TrashedRow {
    id: number;
    title: string;
    subtitle?: string | null;
    deleted_at?: string | null;
}

type TrashType = "books" | "authors" | "categories" | "borrow_records" | "research_papers";

interface Props {
    user: User;
    trash: Record<TrashType, TrashedRow[]>;
    flash?: { type: "success" | "error"; message: string } | null;
}

const LABELS: Record<TrashType, string> = {
    books: "Books",
    authors: "Authors",
    categories: "Categories",
    borrow_records: "Borrow Records",
    research_papers: "Research Papers",
};

export default function AdministratorLibraryTrash({ user, trash, flash }: Props) {
    const [tab, setTab] = useState<TrashType>("books");
    const [busyKey, setBusyKey] = useState<string | null>(null);

    useEffect(() => {
        if (flash?.message) {
            if (flash.type === "error") toast.error(flash.message);
            else toast.success(flash.message);
        }
    }, [flash]);

    const rows = trash[tab] ?? [];
    const totalCount = Object.values(trash).reduce((acc, list) => acc + list.length, 0);

    const handleRestore = (type: TrashType, id: number) => {
        setBusyKey(`restore-${type}-${id}`);
        router.post(
            `/administrators/library/trash/${type}/${id}/restore`,
            {},
            {
                preserveScroll: true,
                onFinish: () => setBusyKey(null),
            },
        );
    };

    const handleForceDelete = (type: TrashType, row: TrashedRow) => {
        if (!window.confirm(`Permanently delete "${row.title}"? Associated uploaded files will also be removed.`)) {
            return;
        }
        setBusyKey(`force-${type}-${row.id}`);
        router.delete(`/administrators/library/trash/${type}/${row.id}/force`, {
            preserveScroll: true,
            onFinish: () => setBusyKey(null),
        });
    };

    return (
        <AdminLayout user={user} title="Library Trash & Restore">
            <Head title="Administrators • Library Trash & Restore" />

            <div className="flex flex-col gap-6">
                <Frame variant="default" spacing="sm" className="border-border/80 bg-card/70 shadow-xs">
                    <FramePanel className="flex flex-wrap items-center justify-between gap-4 p-5">
                        <div className="flex items-center gap-3">
                            <IconTile variant="soft" size="md" className="text-rose-600 dark:text-rose-400">
                                <Trash2 />
                            </IconTile>
                            <div>
                                <h1 className="text-foreground font-serif text-xl font-semibold">Trash &amp; Recovery</h1>
                                <p className="text-muted-foreground text-xs">
                                    Restore accidentally deleted library records or permanently purge items and their stored files.
                                </p>
                            </div>
                        </div>
                        <Badge variant="invert-light" radius="full" size="sm" className="tabular-nums">
                            {totalCount} soft-deleted item(s)
                        </Badge>
                    </FramePanel>
                </Frame>

                <div className="flex flex-wrap gap-2">
                    {(Object.keys(LABELS) as TrashType[]).map((key) => (
                        <button
                            key={key}
                            type="button"
                            onClick={() => setTab(key)}
                            className={cn(
                                "rounded-xl px-3.5 py-2 text-xs font-medium transition-colors",
                                tab === key
                                    ? "bg-primary text-primary-foreground"
                                    : "border-border/70 bg-card/70 text-muted-foreground hover:text-foreground border",
                            )}
                        >
                            {LABELS[key]} ({(trash[key] ?? []).length})
                        </button>
                    ))}
                </div>

                <Frame variant="default" spacing="sm" className="border-border/80 bg-card/70 shadow-xs">
                    <FramePanel className="space-y-3 p-5">
                        {rows.length === 0 ? (
                            <p className="text-muted-foreground py-10 text-center text-xs">
                                No soft-deleted {LABELS[tab].toLowerCase()} in trash.
                            </p>
                        ) : (
                            rows.map((row) => (
                                <div
                                    key={row.id}
                                    className="border-border/70 bg-background/80 flex flex-wrap items-center justify-between gap-3 rounded-xl border p-4 text-xs"
                                >
                                    <div className="min-w-0">
                                        <p className="text-foreground font-semibold">{row.title}</p>
                                        <p className="text-muted-foreground mt-0.5 text-[11px]">
                                            {row.subtitle ? `${row.subtitle} · ` : ""}
                                            Deleted {row.deleted_at ? new Date(row.deleted_at).toLocaleString() : "recently"}
                                        </p>
                                    </div>
                                    <div className="flex items-center gap-2">
                                        <Button
                                            type="button"
                                            size="xs"
                                            variant="outline"
                                            disabled={busyKey === `restore-${tab}-${row.id}`}
                                            onClick={() => handleRestore(tab, row.id)}
                                            className="gap-1"
                                        >
                                            <RotateCcw className="size-3" />
                                            Restore
                                        </Button>
                                        <Button
                                            type="button"
                                            size="xs"
                                            variant="destructive"
                                            disabled={busyKey === `force-${tab}-${row.id}`}
                                            onClick={() => handleForceDelete(tab, row)}
                                            className="gap-1"
                                        >
                                            <Trash2 className="size-3" />
                                            Delete Forever
                                        </Button>
                                    </div>
                                </div>
                            ))
                        )}
                    </FramePanel>
                </Frame>
            </div>
        </AdminLayout>
    );
}
