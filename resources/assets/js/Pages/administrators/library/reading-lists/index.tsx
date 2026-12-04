import AdminLayout from "@/components/administrators/admin-layout";
import { Badge } from "@/components/reui/badge";
import { Frame, FramePanel } from "@/components/reui/frame";
import { IconTile } from "@/components/reui/icon-tile";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "@/components/ui/select";
import { Textarea } from "@/components/ui/textarea";
import type { User } from "@/types/user";
import { Head, router, useForm } from "@inertiajs/react";
import { BookMarked, Plus, Trash2 } from "lucide-react";
import { useEffect, useState, type FormEvent } from "react";
import { toast } from "sonner";

interface ReadingListItemRow {
    id: number;
    book_id: number;
    book_title: string;
    call_number?: string | null;
    available_copies: number;
    total_copies: number;
    requirement: string;
    faculty_notes?: string | null;
}

interface ReadingListRow {
    id: number;
    title: string;
    course_label?: string | null;
    subject_label?: string | null;
    academic_term?: string | null;
    description?: string | null;
    is_published: boolean;
    created_by?: string | null;
    items: ReadingListItemRow[];
}

interface Props {
    user: User;
    lists: { data: ReadingListRow[] };
    options: {
        courses: Array<{ id: number; label: string }>;
        subjects: Array<{ id: number; label: string }>;
        books: Array<{ id: number; label: string }>;
    };
    flash?: { type: "success" | "error"; message: string } | null;
}

export default function AdministratorLibraryReadingLists({ user, lists, options, flash }: Props) {
    const [selectedBookByList, setSelectedBookByList] = useState<Record<number, string>>({});
    const [selectedReqByList, setSelectedReqByList] = useState<Record<number, string>>({});
    const [notesByList, setNotesByList] = useState<Record<number, string>>({});

    const createForm = useForm({
        title: "",
        course_id: "",
        subject_id: "",
        academic_term: "",
        description: "",
        is_published: true,
    });

    useEffect(() => {
        if (flash?.message) {
            if (flash.type === "error") toast.error(flash.message);
            else toast.success(flash.message);
        }
    }, [flash]);

    const handleCreateList = (event: FormEvent) => {
        event.preventDefault();
        createForm.transform((data) => ({
            ...data,
            course_id: data.course_id ? Number(data.course_id) : null,
            subject_id: data.subject_id ? Number(data.subject_id) : null,
        }));
        createForm.post("/administrators/library/reading-lists", {
            onSuccess: () => createForm.reset("title", "description"),
        });
    };

    const handleAddItem = (listId: number) => {
        const bookId = selectedBookByList[listId];
        if (!bookId) {
            toast.error("Select a book to add to this reading list.");
            return;
        }
        router.post(
            `/administrators/library/reading-lists/${listId}/items`,
            {
                book_id: Number(bookId),
                requirement: selectedReqByList[listId] || "required",
                faculty_notes: notesByList[listId] || null,
            },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setSelectedBookByList((prev) => ({ ...prev, [listId]: "" }));
                    setNotesByList((prev) => ({ ...prev, [listId]: "" }));
                },
            },
        );
    };

    return (
        <AdminLayout user={user} title="Course Reading Lists & Reserves">
            <Head title="Administrators • Library Course Reading Lists" />

            <div className="flex flex-col gap-6">
                <Frame variant="default" spacing="sm" className="border-border/80 bg-card/70 shadow-xs">
                    <FramePanel className="space-y-4 p-5">
                        <div className="flex items-center gap-2.5">
                            <IconTile variant="soft" size="sm" className="text-indigo-600 dark:text-indigo-400">
                                <BookMarked />
                            </IconTile>
                            <div>
                                <h1 className="text-foreground font-serif text-lg font-semibold">Create Course Reading List / Reserve</h1>
                                <p className="text-muted-foreground text-xs">
                                    Link required textbooks, supplemental readings, and reserve copies directly to KoAkademy courses and subjects.
                                </p>
                            </div>
                        </div>

                        <form onSubmit={handleCreateList} className="grid gap-3 md:grid-cols-12">
                            <div className="space-y-1 md:col-span-4">
                                <Label className="text-xs">Reading List Title</Label>
                                <Input
                                    value={createForm.data.title}
                                    onChange={(e) => createForm.setData("title", e.target.value)}
                                    placeholder="e.g., CS 201 — Data Structures Core Readings"
                                    required
                                />
                            </div>
                            <div className="space-y-1 md:col-span-3">
                                <Label className="text-xs">Course / Program</Label>
                                <Select
                                    value={createForm.data.course_id || "none"}
                                    onValueChange={(v) => createForm.setData("course_id", v === "none" ? "" : v)}
                                >
                                    <SelectTrigger className="text-xs">
                                        <SelectValue placeholder="Optional" />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value="none">Unspecified</SelectItem>
                                        {options.courses.map((c) => (
                                            <SelectItem key={c.id} value={String(c.id)}>
                                                {c.label}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            </div>
                            <div className="space-y-1 md:col-span-3">
                                <Label className="text-xs">Subject</Label>
                                <Select
                                    value={createForm.data.subject_id || "none"}
                                    onValueChange={(v) => createForm.setData("subject_id", v === "none" ? "" : v)}
                                >
                                    <SelectTrigger className="text-xs">
                                        <SelectValue placeholder="Optional" />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value="none">Unspecified</SelectItem>
                                        {options.subjects.map((s) => (
                                            <SelectItem key={s.id} value={String(s.id)}>
                                                {s.label}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            </div>
                            <div className="space-y-1 md:col-span-2">
                                <Label className="text-xs">Academic Term</Label>
                                <Input
                                    value={createForm.data.academic_term}
                                    onChange={(e) => createForm.setData("academic_term", e.target.value)}
                                    placeholder="2026-2027 Sem 1"
                                />
                            </div>
                            <div className="space-y-1 md:col-span-10">
                                <Textarea
                                    rows={2}
                                    value={createForm.data.description}
                                    onChange={(e) => createForm.setData("description", e.target.value)}
                                    placeholder="Syllabus instructions or reserve desk notes…"
                                    className="text-xs"
                                />
                            </div>
                            <div className="flex items-end md:col-span-2">
                                <Button type="submit" disabled={createForm.processing} className="w-full gap-1.5">
                                    <Plus className="size-4" />
                                    Create List
                                </Button>
                            </div>
                        </form>
                    </FramePanel>
                </Frame>

                <div className="space-y-4">
                    {lists.data.length === 0 ? (
                        <div className="text-muted-foreground rounded-xl border border-dashed py-10 text-center text-xs">
                            No course reading lists created yet.
                        </div>
                    ) : (
                        lists.data.map((list) => (
                            <Frame key={list.id} variant="default" spacing="sm" className="border-border/80 bg-card/70 shadow-xs">
                                <FramePanel className="space-y-4 p-5">
                                    <div className="flex flex-wrap items-start justify-between gap-2">
                                        <div className="space-y-1">
                                            <div className="flex flex-wrap items-center gap-2">
                                                <h2 className="text-foreground font-serif text-base font-semibold">{list.title}</h2>
                                                <Badge variant={list.is_published ? "success-light" : "invert-light"} size="xs" radius="full">
                                                    {list.is_published ? "Published" : "Draft"}
                                                </Badge>
                                                {list.academic_term && (
                                                    <Badge variant="outline" size="xs" radius="full">
                                                        {list.academic_term}
                                                    </Badge>
                                                )}
                                            </div>
                                            <p className="text-muted-foreground text-xs">
                                                {[list.course_label, list.subject_label].filter(Boolean).join(" · ") || "General Campus List"}
                                            </p>
                                        </div>
                                        <Button
                                            type="button"
                                            size="xs"
                                            variant="ghost"
                                            className="text-destructive hover:text-destructive"
                                            onClick={() => router.delete(`/administrators/library/reading-lists/${list.id}`, { preserveScroll: true })}
                                        >
                                            <Trash2 className="size-3.5" />
                                        </Button>
                                    </div>

                                    {list.items.length > 0 && (
                                        <div className="divide-y rounded-xl border text-xs">
                                            {list.items.map((item) => (
                                                <div key={item.id} className="flex flex-wrap items-center justify-between gap-2 px-3.5 py-2.5">
                                                    <div className="min-w-0">
                                                        <p className="font-semibold">{item.book_title}</p>
                                                        {item.faculty_notes && (
                                                            <p className="text-muted-foreground text-[11px]">{item.faculty_notes}</p>
                                                        )}
                                                    </div>
                                                    <div className="flex items-center gap-2">
                                                        <Badge variant="info-light" size="xs" radius="full" className="capitalize">
                                                            {item.requirement}
                                                        </Badge>
                                                        <span className="text-muted-foreground text-[11px] tabular-nums">
                                                            {item.available_copies}/{item.total_copies} avail
                                                        </span>
                                                        <Button
                                                            type="button"
                                                            size="icon-sm"
                                                            variant="ghost"
                                                            className="size-7 text-muted-foreground hover:text-destructive"
                                                            onClick={() =>
                                                                router.delete(
                                                                    `/administrators/library/reading-lists/${list.id}/items/${item.id}`,
                                                                    { preserveScroll: true },
                                                                )
                                                            }
                                                        >
                                                            <Trash2 className="size-3.5" />
                                                        </Button>
                                                    </div>
                                                </div>
                                            ))}
                                        </div>
                                    )}

                                    <div className="grid gap-2 border-t pt-3 md:grid-cols-12">
                                        <div className="md:col-span-5">
                                            <Select
                                                value={selectedBookByList[list.id] || ""}
                                                onValueChange={(v) => setSelectedBookByList((prev) => ({ ...prev, [list.id]: v }))}
                                            >
                                                <SelectTrigger className="h-8 text-xs">
                                                    <SelectValue placeholder="Add book to list..." />
                                                </SelectTrigger>
                                                <SelectContent>
                                                    {options.books.map((b) => (
                                                        <SelectItem key={b.id} value={String(b.id)}>
                                                            {b.label}
                                                        </SelectItem>
                                                    ))}
                                                </SelectContent>
                                            </Select>
                                        </div>
                                        <div className="md:col-span-2">
                                            <Select
                                                value={selectedReqByList[list.id] || "required"}
                                                onValueChange={(v) => setSelectedReqByList((prev) => ({ ...prev, [list.id]: v }))}
                                            >
                                                <SelectTrigger className="h-8 text-xs">
                                                    <SelectValue />
                                                </SelectTrigger>
                                                <SelectContent>
                                                    <SelectItem value="required">Required</SelectItem>
                                                    <SelectItem value="recommended">Recommended</SelectItem>
                                                    <SelectItem value="reserve">Course Reserve</SelectItem>
                                                </SelectContent>
                                            </Select>
                                        </div>
                                        <div className="md:col-span-3">
                                            <Input
                                                value={notesByList[list.id] || ""}
                                                onChange={(e) => setNotesByList((prev) => ({ ...prev, [list.id]: e.target.value }))}
                                                placeholder="Instructor note (optional)..."
                                                className="h-8 text-xs"
                                            />
                                        </div>
                                        <div className="md:col-span-2">
                                            <Button
                                                type="button"
                                                size="sm"
                                                variant="secondary"
                                                className="h-8 w-full text-xs"
                                                onClick={() => handleAddItem(list.id)}
                                            >
                                                Add Book
                                            </Button>
                                        </div>
                                    </div>
                                </FramePanel>
                            </Frame>
                        ))
                    )}
                </div>
            </div>
        </AdminLayout>
    );
}
