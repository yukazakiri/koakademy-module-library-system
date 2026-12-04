import { Badge } from "@/components/reui/badge";
import { Frame, FramePanel } from "@/components/reui/frame";
import { IconTile } from "@/components/reui/icon-tile";
import { Button, buttonVariants } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "@/components/ui/select";
import { cn } from "@/lib/utils";
import { index as libraryIndex } from "@/routes/library";
import type { User } from "@/types/user";
import { Head, Link, router } from "@inertiajs/react";
import { ArrowLeft, BookOpen, FileText, GraduationCap, Search, Upload } from "lucide-react";
import { useState, type FormEvent } from "react";
import { LibraryShell } from "../components/library-shell";

interface ResearchSummary {
    id: number;
    title: string;
    type: string;
    publication_year?: number | null;
    advisor_name?: string | null;
    authors: string[];
    course_code?: string | null;
    course_title?: string | null;
    abstract_excerpt: string;
    has_document: boolean;
}

interface PaginatedResearch {
    data: ResearchSummary[];
    current_page: number;
    last_page: number;
    total: number;
    prev_page_url: string | null;
    next_page_url: string | null;
}

interface Props {
    auth?: { user?: User | null };
    papers: PaginatedResearch;
    stats: {
        total: number;
        thesis: number;
        capstone: number;
        research: number;
        my_submissions: number;
    };
    filters: {
        search: string;
        type: string;
        year: number | null;
        course_id: number | null;
    };
    options: {
        years: number[];
        courses: Array<{ id: number; label: string }>;
    };
    access?: {
        is_authenticated: boolean;
        login_url: string;
        signup_url: string;
    };
}

export default function LibraryResearchIndex({ auth, papers, stats, filters, options, access }: Props) {
    const user = auth?.user ?? null;
    const isAuthenticated = Boolean(user);
    const loginUrl = access?.login_url ?? "/login";
    const signupUrl = access?.signup_url ?? "/signup";

    const [search, setSearch] = useState(filters.search ?? "");

    const applyFilters = (changes: Partial<Props["filters"]>) => {
        const next = { ...filters, search, ...changes };
        router.get(
            "/library/research",
            {
                search: next.search?.trim() || undefined,
                type: next.type === "all" ? undefined : next.type,
                year: next.year || undefined,
                course_id: next.course_id || undefined,
            },
            { preserveState: true, replace: true },
        );
    };

    const handleSearch = (event: FormEvent) => {
        event.preventDefault();
        applyFilters({ search });
    };

    return (
        <LibraryShell user={user} loginUrl={loginUrl} signupUrl={signupUrl}>
            <Head title="Research & Theses Repository • KoAkademy Library" />

            <div className="flex flex-col gap-5 sm:gap-6">
                <Frame variant="default" spacing="sm" className="border-border/80 bg-card/70 overflow-hidden shadow-xs">
                    <FramePanel className="via-background bg-linear-to-br from-indigo-500/10 to-sky-500/10 p-5 md:p-6">
                        <div className="flex flex-col gap-4 lg:flex-row lg:items-center lg:justify-between">
                            <div className="space-y-1.5">
                                <Link
                                    href={libraryIndex.url()}
                                    className="text-muted-foreground hover:text-foreground inline-flex items-center gap-1.5 text-xs font-medium"
                                >
                                    <ArrowLeft className="size-3.5" />
                                    Back to Books &amp; eBooks Catalog
                                </Link>
                                <h1 className="text-foreground font-serif text-xl font-semibold tracking-tight sm:text-2xl">
                                    Campus Research, Theses &amp; Capstones
                                </h1>
                                <p className="text-muted-foreground max-w-2xl text-xs sm:text-sm">
                                    Explore approved academic theses, capstone projects, and institutional research studies with ready-to-copy academic citations.
                                </p>
                            </div>
                            <div className="flex flex-wrap items-center gap-2">
                                {isAuthenticated ? (
                                    <Link href="/library/research/submit" className={cn(buttonVariants({ size: "sm" }), "gap-1.5")}>
                                        <Upload className="size-4" />
                                        Submit Research{stats.my_submissions > 0 ? ` (${stats.my_submissions})` : ""}
                                    </Link>
                                ) : (
                                    <a href={loginUrl} className={cn(buttonVariants({ variant: "outline", size: "sm" }), "gap-1.5")}>
                                        <Upload className="size-4" />
                                        Sign in to Submit
                                    </a>
                                )}
                            </div>
                        </div>

                        <div className="mt-5 grid grid-cols-2 gap-3 md:grid-cols-4">
                            <div className="border-border/70 bg-background/85 rounded-xl border p-3">
                                <p className="text-muted-foreground text-[11px] font-medium uppercase">Published Works</p>
                                <p className="text-foreground mt-1 text-2xl font-bold tabular-nums">{stats.total}</p>
                            </div>
                            <div className="border-border/70 bg-background/85 rounded-xl border p-3">
                                <p className="text-muted-foreground text-[11px] font-medium uppercase">Theses</p>
                                <p className="text-foreground mt-1 text-2xl font-bold tabular-nums">{stats.thesis}</p>
                            </div>
                            <div className="border-border/70 bg-background/85 rounded-xl border p-3">
                                <p className="text-muted-foreground text-[11px] font-medium uppercase">Capstones</p>
                                <p className="text-foreground mt-1 text-2xl font-bold tabular-nums">{stats.capstone}</p>
                            </div>
                            <div className="border-border/70 bg-background/85 rounded-xl border p-3">
                                <p className="text-muted-foreground text-[11px] font-medium uppercase">Research Studies</p>
                                <p className="text-foreground mt-1 text-2xl font-bold tabular-nums">{stats.research}</p>
                            </div>
                        </div>
                    </FramePanel>
                </Frame>

                {/* Filter Bar */}
                <Frame variant="default" spacing="sm" className="border-border/80 bg-card/70 shadow-xs">
                    <FramePanel className="p-4">
                        <form onSubmit={handleSearch} className="grid gap-3 md:grid-cols-12">
                            <div className="relative md:col-span-5">
                                <Search className="text-muted-foreground pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2" />
                                <Input
                                    value={search}
                                    onChange={(e) => setSearch(e.target.value)}
                                    placeholder="Search title, abstract, author, advisor, or keywords..."
                                    className="pl-9 text-xs"
                                />
                            </div>
                            <div className="md:col-span-2">
                                <Select value={filters.type || "all"} onValueChange={(v) => applyFilters({ type: v })}>
                                    <SelectTrigger className="text-xs">
                                        <SelectValue placeholder="All Types" />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value="all">All Types</SelectItem>
                                        <SelectItem value="thesis">Thesis</SelectItem>
                                        <SelectItem value="capstone">Capstone</SelectItem>
                                        <SelectItem value="research">Research</SelectItem>
                                    </SelectContent>
                                </Select>
                            </div>
                            <div className="md:col-span-2">
                                <Select
                                    value={filters.year ? String(filters.year) : "all"}
                                    onValueChange={(v) => applyFilters({ year: v === "all" ? null : Number(v) })}
                                >
                                    <SelectTrigger className="text-xs">
                                        <SelectValue placeholder="All Years" />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value="all">All Years</SelectItem>
                                        {options.years.map((y) => (
                                            <SelectItem key={y} value={String(y)}>
                                                {y}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            </div>
                            <div className="md:col-span-2">
                                <Select
                                    value={filters.course_id ? String(filters.course_id) : "all"}
                                    onValueChange={(v) => applyFilters({ course_id: v === "all" ? null : Number(v) })}
                                >
                                    <SelectTrigger className="text-xs">
                                        <SelectValue placeholder="All Programs" />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value="all">All Programs</SelectItem>
                                        {options.courses.map((c) => (
                                            <SelectItem key={c.id} value={String(c.id)}>
                                                {c.label}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            </div>
                            <div className="md:col-span-1">
                                <Button type="submit" className="w-full text-xs">
                                    Search
                                </Button>
                            </div>
                        </form>
                    </FramePanel>
                </Frame>

                {/* Results Grid */}
                {papers.data.length === 0 ? (
                    <Frame variant="default" spacing="sm" className="border-border/80 bg-card/70 shadow-xs">
                        <FramePanel className="py-12 text-center">
                            <IconTile variant="soft" size="md" className="mx-auto mb-3 text-muted-foreground">
                                <GraduationCap />
                            </IconTile>
                            <p className="text-foreground text-sm font-semibold">No published research papers found</p>
                            <p className="text-muted-foreground mt-1 text-xs">Try broadening your search terms or clearing filters.</p>
                        </FramePanel>
                    </Frame>
                ) : (
                    <div className="grid gap-4 md:grid-cols-2 lg:grid-cols-3">
                        {papers.data.map((paper) => (
                            <Frame key={paper.id} variant="default" spacing="sm" className="border-border/80 bg-card/70 shadow-xs">
                                <FramePanel className="flex h-full flex-col justify-between gap-3 p-5">
                                    <div className="space-y-2">
                                        <div className="flex flex-wrap items-center justify-between gap-2">
                                            <Badge variant="info-light" size="xs" radius="full" className="capitalize">
                                                {paper.type}
                                            </Badge>
                                            <div className="text-muted-foreground flex items-center gap-2 text-[11px]">
                                                {paper.course_code && <span className="font-mono font-medium">{paper.course_code}</span>}
                                                {paper.publication_year && <span className="tabular-nums">{paper.publication_year}</span>}
                                            </div>
                                        </div>
                                        <Link
                                            href={`/library/research/${paper.id}`}
                                            className="text-foreground hover:text-primary line-clamp-2 block font-serif text-base font-semibold leading-snug"
                                        >
                                            {paper.title}
                                        </Link>
                                        {paper.authors.length > 0 && (
                                            <p className="text-muted-foreground text-xs font-medium">{paper.authors.join(", ")}</p>
                                        )}
                                        {paper.advisor_name && (
                                            <p className="text-muted-foreground text-[11px]">Advisor: {paper.advisor_name}</p>
                                        )}
                                        {paper.abstract_excerpt && (
                                            <p className="text-muted-foreground line-clamp-3 text-xs leading-relaxed">
                                                {paper.abstract_excerpt}
                                            </p>
                                        )}
                                    </div>
                                    <div className="border-border/60 flex items-center justify-between border-t pt-3">
                                        <span className="text-muted-foreground inline-flex items-center gap-1 text-[11px]">
                                            <FileText className="size-3.5" />
                                            {paper.has_document ? "PDF Available" : "Abstract Only"}
                                        </span>
                                        <Link
                                            href={`/library/research/${paper.id}`}
                                            className={cn(buttonVariants({ variant: "outline", size: "xs" }), "gap-1")}
                                        >
                                            <BookOpen className="size-3" />
                                            View &amp; Cite
                                        </Link>
                                    </div>
                                </FramePanel>
                            </Frame>
                        ))}
                    </div>
                )}

                {papers.last_page > 1 && (
                    <div className="flex items-center justify-between text-xs">
                        <span className="text-muted-foreground">
                            Page {papers.current_page} of {papers.last_page} ({papers.total} works)
                        </span>
                        <div className="flex gap-2">
                            <Button
                                type="button"
                                size="sm"
                                variant="outline"
                                disabled={!papers.prev_page_url}
                                onClick={() => papers.prev_page_url && router.visit(papers.prev_page_url)}
                            >
                                Previous
                            </Button>
                            <Button
                                type="button"
                                size="sm"
                                variant="outline"
                                disabled={!papers.next_page_url}
                                onClick={() => papers.next_page_url && router.visit(papers.next_page_url)}
                            >
                                Next
                            </Button>
                        </div>
                    </div>
                )}
            </div>
        </LibraryShell>
    );
}
