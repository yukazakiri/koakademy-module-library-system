import { Badge } from "@/components/reui/badge";
import { Frame, FramePanel } from "@/components/reui/frame";
import { Button, buttonVariants } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { cn } from "@/lib/utils";
import { index as libraryIndex } from "@/routes/library";
import { read as readBook, show as showBook } from "@/routes/library/books";
import type { User } from "@/types/user";
import { Head, Link, router } from "@inertiajs/react";
import { ArrowLeft, BookOpen, Search } from "lucide-react";
import { useState, type FormEvent } from "react";
import { LibraryShell } from "../components/library-shell";

interface PublicListItem {
    id: number;
    book_id: number;
    title: string;
    author?: string | null;
    call_number?: string | null;
    location?: string | null;
    available_copies: number;
    total_copies: number;
    available_online: boolean;
    requirement: string;
    faculty_notes?: string | null;
}

interface PublicReadingList {
    id: number;
    title: string;
    academic_term?: string | null;
    description?: string | null;
    course?: string | null;
    subject?: string | null;
    instructor?: string | null;
    items: PublicListItem[];
}

interface Props {
    auth?: { user?: User | null };
    lists: { data: PublicReadingList[] };
    filters: { search: string };
    access?: { is_authenticated: boolean; login_url: string; signup_url: string };
}

export default function LibraryReadingListsIndex({ auth, lists, filters, access }: Props) {
    const user = auth?.user ?? null;
    const [search, setSearch] = useState(filters.search ?? "");

    const handleSearch = (event: FormEvent) => {
        event.preventDefault();
        router.get("/library/reading-lists", { search: search.trim() || undefined }, { preserveState: true, replace: true });
    };

    return (
        <LibraryShell user={user} loginUrl={access?.login_url} signupUrl={access?.signup_url}>
            <Head title="Course Reading Lists & Reserves • KoAkademy Library" />

            <div className="flex flex-col gap-5 sm:gap-6">
                <Frame variant="default" spacing="sm" className="border-border/80 bg-card/70 shadow-xs">
                    <FramePanel className="space-y-4 p-5 md:p-6">
                        <div className="flex flex-col gap-3 lg:flex-row lg:items-center lg:justify-between">
                            <div className="space-y-1">
                                <Link
                                    href={libraryIndex.url()}
                                    className="text-muted-foreground hover:text-foreground inline-flex items-center gap-1.5 text-xs font-medium"
                                >
                                    <ArrowLeft className="size-3.5" />
                                    Back to Catalog
                                </Link>
                                <h1 className="text-foreground font-serif text-xl font-semibold sm:text-2xl">
                                    Course Reading Lists &amp; Reserves
                                </h1>
                                <p className="text-muted-foreground text-xs sm:text-sm">
                                    Find required textbooks, syllabus readings, and reserve copies curated by faculty for your classes.
                                </p>
                            </div>
                            <form onSubmit={handleSearch} className="flex w-full max-w-sm gap-2">
                                <div className="relative flex-1">
                                    <Search className="text-muted-foreground pointer-events-none absolute top-1/2 left-2.5 size-3.5 -translate-y-1/2" />
                                    <Input
                                        value={search}
                                        onChange={(e) => setSearch(e.target.value)}
                                        placeholder="Search course, subject, or term..."
                                        className="h-9 pl-8 text-xs"
                                    />
                                </div>
                                <Button type="submit" size="sm">
                                    Search
                                </Button>
                            </form>
                        </div>
                    </FramePanel>
                </Frame>

                {lists.data.length === 0 ? (
                    <div className="text-muted-foreground rounded-xl border border-dashed py-12 text-center text-xs">
                        No published course reading lists match your search.
                    </div>
                ) : (
                    <div className="space-y-4">
                        {lists.data.map((list) => (
                            <Frame key={list.id} variant="default" spacing="sm" className="border-border/80 bg-card/70 shadow-xs">
                                <FramePanel className="space-y-4 p-5">
                                    <div className="space-y-1">
                                        <div className="flex flex-wrap items-center gap-2">
                                            <h2 className="text-foreground font-serif text-lg font-semibold">{list.title}</h2>
                                            {list.academic_term && (
                                                <Badge variant="outline" size="xs" radius="full">
                                                    {list.academic_term}
                                                </Badge>
                                            )}
                                        </div>
                                        <p className="text-muted-foreground text-xs">
                                            {[list.course, list.subject, list.instructor ? `Curated by ${list.instructor}` : null]
                                                .filter(Boolean)
                                                .join(" · ")}
                                        </p>
                                        {list.description && <p className="text-muted-foreground pt-1 text-xs">{list.description}</p>}
                                    </div>

                                    <div className="divide-y rounded-xl border text-xs">
                                        {list.items.map((item) => (
                                            <div key={item.id} className="flex flex-wrap items-center justify-between gap-3 p-3.5">
                                                <div className="min-w-0 space-y-0.5">
                                                    <div className="flex flex-wrap items-center gap-2">
                                                        <Link href={showBook.url(item.book_id)} className="hover:text-primary font-semibold">
                                                            {item.title}
                                                        </Link>
                                                        <Badge
                                                            variant={item.requirement === "required" ? "destructive-light" : "info-light"}
                                                            size="xs"
                                                            radius="full"
                                                            className="capitalize"
                                                        >
                                                            {item.requirement}
                                                        </Badge>
                                                    </div>
                                                    <p className="text-muted-foreground text-[11px]">
                                                        {[
                                                            item.author,
                                                            item.call_number ? `Call ${item.call_number}` : null,
                                                            item.total_copies > 0
                                                                ? `${item.available_copies} of ${item.total_copies} shelf copies available`
                                                                : null,
                                                        ]
                                                            .filter(Boolean)
                                                            .join(" · ")}
                                                    </p>
                                                    {item.faculty_notes && (
                                                        <p className="text-foreground/85 text-[11px] italic">{item.faculty_notes}</p>
                                                    )}
                                                </div>
                                                <div className="flex items-center gap-1.5">
                                                    {item.available_online && (
                                                        <Link href={readBook.url(item.book_id)} className={cn(buttonVariants({ size: "xs" }), "gap-1")}>
                                                            <BookOpen className="size-3" />
                                                            Read eBook
                                                        </Link>
                                                    )}
                                                    <Link
                                                        href={showBook.url(item.book_id)}
                                                        className={cn(buttonVariants({ variant: "outline", size: "xs" }))}
                                                    >
                                                        Details &amp; Hold
                                                    </Link>
                                                </div>
                                            </div>
                                        ))}
                                    </div>
                                </FramePanel>
                            </Frame>
                        ))}
                    </div>
                )}
            </div>
        </LibraryShell>
    );
}
