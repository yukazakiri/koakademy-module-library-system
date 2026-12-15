import { Badge } from "@/components/reui/badge";
import { Frame, FramePanel } from "@/components/reui/frame";
import { IconTile } from "@/components/reui/icon-tile";
import { Button, buttonVariants } from "@/components/ui/button";
import { cn } from "@/lib/utils";
import type { User } from "@/types/user";
import { Head, Link } from "@inertiajs/react";
import { ArrowLeft, BookOpen, Check, Copy, ExternalLink, FileText, GraduationCap, Quote } from "lucide-react";
import { useState } from "react";
import { LibraryShell } from "../components/library-shell";

interface Citations {
    apa: string;
    mla: string;
    chicago: string;
    bibtex: string;
}

interface RelatedLiteratureItem {
    title: string;
    year?: number | null;
    authors?: string[];
    cited_by_count?: number;
    doi?: string | null;
    url?: string | null;
    open_access_url?: string | null;
}

interface PaperDetail {
    id: number;
    title: string;
    type: string;
    publication_year?: number | null;
    advisor_name?: string | null;
    authors: string[];
    contributors?: string | null;
    course_code?: string | null;
    course_title?: string | null;
    abstract?: string | null;
    keywords?: string | null;
    tags: string[];
    review_status: string;
    review_notes?: string | null;
    has_document: boolean;
    document_view_url?: string | null;
    citations: Citations;
    related_literature?: RelatedLiteratureItem[];
}

interface Props {
    auth?: { user?: User | null };
    paper: PaperDetail;
    access?: {
        is_authenticated: boolean;
        login_url: string;
        signup_url: string;
    };
}

export default function LibraryResearchShow({ auth, paper, access }: Props) {
    const user = auth?.user ?? null;
    const [style, setStyle] = useState<keyof Citations>("apa");
    const [copied, setCopied] = useState(false);

    const copyCitation = async () => {
        try {
            await navigator.clipboard.writeText(paper.citations[style]);
            setCopied(true);
            window.setTimeout(() => setCopied(false), 1800);
        } catch {
            // Clipboard unavailable
        }
    };

    return (
        <LibraryShell user={user} loginUrl={access?.login_url} signupUrl={access?.signup_url}>
            <Head title={`${paper.title} • Research Repository`} />

            <div className="flex flex-col gap-5 sm:gap-6">
                <Link
                    href="/library/research"
                    className="text-muted-foreground hover:text-foreground inline-flex items-center gap-1.5 text-xs font-medium"
                >
                    <ArrowLeft className="size-3.5" />
                    Back to Research &amp; Theses Repository
                </Link>

                <Frame variant="default" spacing="sm" className="border-border/80 bg-card/70 shadow-xs">
                    <FramePanel className="space-y-4 p-6">
                        <div className="flex flex-wrap items-center gap-2">
                            <Badge variant="info-light" size="sm" radius="full" className="capitalize">
                                <GraduationCap className="mr-1 size-3.5" />
                                {paper.type}
                            </Badge>
                            {paper.publication_year && (
                                <Badge variant="outline" size="sm" radius="full" className="tabular-nums">
                                    {paper.publication_year}
                                </Badge>
                            )}
                            {paper.course_code && (
                                <Badge variant="outline" size="sm" radius="full">
                                    {paper.course_code}
                                    {paper.course_title ? ` — ${paper.course_title}` : ""}
                                </Badge>
                            )}
                            {paper.review_status !== "approved" && (
                                <Badge variant="warning-light" size="sm" radius="full" className="capitalize">
                                    {paper.review_status.replace("_", " ")}
                                </Badge>
                            )}
                        </div>

                        <h1 className="text-foreground font-serif text-2xl font-semibold tracking-tight">{paper.title}</h1>

                        <div className="text-muted-foreground space-y-1 text-xs sm:text-sm">
                            {paper.authors.length > 0 && (
                                <p>
                                    <span className="text-foreground font-medium">Author(s):</span> {paper.authors.join(", ")}
                                </p>
                            )}
                            {paper.advisor_name && (
                                <p>
                                    <span className="text-foreground font-medium">Research Advisor:</span> {paper.advisor_name}
                                </p>
                            )}
                        </div>

                        {paper.review_notes && (
                            <div className="rounded-xl border border-amber-500/30 bg-amber-500/10 p-3.5 text-xs text-amber-900 dark:text-amber-200">
                                <strong>Reviewer Notes:</strong> {paper.review_notes}
                            </div>
                        )}

                        {paper.has_document && paper.document_view_url && (
                            <div className="pt-1">
                                <a
                                    href={paper.document_view_url}
                                    target="_blank"
                                    rel="noreferrer"
                                    className={cn(buttonVariants({ size: "sm" }), "gap-1.5")}
                                >
                                    <FileText className="size-4" />
                                    Open Full Manuscript PDF
                                    <ExternalLink className="size-3.5" />
                                </a>
                            </div>
                        )}

                        {paper.abstract && (
                            <div className="border-border/60 space-y-2 border-t pt-4">
                                <h2 className="text-foreground font-serif text-base font-semibold">Abstract</h2>
                                <p className="text-muted-foreground text-sm leading-relaxed whitespace-pre-line">{paper.abstract}</p>
                            </div>
                        )}

                        {(paper.keywords || paper.tags.length > 0) && (
                            <div className="border-border/60 flex flex-wrap items-center gap-2 border-t pt-4">
                                <span className="text-muted-foreground text-xs font-medium">Keywords:</span>
                                {paper.tags.map((tag) => (
                                    <Badge key={tag} variant="outline" size="xs" radius="full">
                                        {tag}
                                    </Badge>
                                ))}
                                {paper.keywords && <span className="text-muted-foreground text-xs">{paper.keywords}</span>}
                            </div>
                        )}
                    </FramePanel>
                </Frame>

                {/* Academic Citations */}
                <Frame variant="default" spacing="sm" className="border-border/80 bg-card/70 shadow-xs">
                    <FramePanel className="space-y-3 p-5">
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <div className="flex items-center gap-2.5">
                                <IconTile variant="soft" size="sm" className="text-indigo-600 dark:text-indigo-400">
                                    <Quote />
                                </IconTile>
                                <div>
                                    <h2 className="text-foreground font-serif text-lg font-semibold">Cite This Research</h2>
                                    <p className="text-muted-foreground text-xs">Copy formatted academic references in one click.</p>
                                </div>
                            </div>
                            <div className="flex items-center gap-1 rounded-lg border p-0.5 text-xs">
                                {(["apa", "mla", "chicago", "bibtex"] as const).map((k) => (
                                    <button
                                        key={k}
                                        type="button"
                                        onClick={() => setStyle(k)}
                                        className={cn(
                                            "rounded-md px-2.5 py-1 font-medium uppercase transition-colors",
                                            style === k ? "bg-primary text-primary-foreground" : "text-muted-foreground hover:text-foreground",
                                        )}
                                    >
                                        {k}
                                    </button>
                                ))}
                            </div>
                        </div>
                        <pre className="bg-muted/40 text-foreground overflow-x-auto rounded-xl border p-3.5 font-mono text-xs leading-relaxed whitespace-pre-wrap">
                            {paper.citations[style]}
                        </pre>
                        <div className="flex justify-end">
                            <Button type="button" variant="outline" size="sm" className="gap-1.5" onClick={() => void copyCitation()}>
                                {copied ? <Check className="size-3.5 text-emerald-600" /> : <Copy className="size-3.5" />}
                                {copied ? "Copied!" : `Copy ${style.toUpperCase()}`}
                            </Button>
                        </div>
                    </FramePanel>
                </Frame>

                {/* Related Academic Literature (Public-Safe OpenAlex Discovery) */}
                {paper.related_literature && paper.related_literature.length > 0 && (
                    <Frame variant="default" spacing="sm" className="border-border/80 bg-card/70 shadow-xs">
                        <FramePanel className="space-y-4 p-5">
                            <div className="flex items-center gap-2.5">
                                <IconTile variant="soft" size="sm" className="text-sky-600 dark:text-sky-400">
                                    <BookOpen />
                                </IconTile>
                                <div>
                                    <h2 className="text-foreground font-serif text-lg font-semibold">Related Academic Literature</h2>
                                    <p className="text-muted-foreground text-xs">
                                        Published scholarly works related to this research topic via OpenAlex.
                                    </p>
                                </div>
                            </div>
                            <div className="grid gap-3 sm:grid-cols-2">
                                {paper.related_literature.map((work, index) => {
                                    const targetUrl = work.open_access_url || work.url;
                                    return (
                                        <div
                                            key={`${work.title}-${index}`}
                                            className="border-border/70 bg-background/60 flex flex-col justify-between gap-2 rounded-xl border p-3.5"
                                        >
                                            <div className="space-y-1">
                                                <h3 className="text-foreground line-clamp-2 text-sm leading-snug font-medium">{work.title}</h3>
                                                {work.authors && work.authors.length > 0 && (
                                                    <p className="text-muted-foreground line-clamp-1 text-xs">
                                                        {work.authors.slice(0, 4).join(", ")}
                                                    </p>
                                                )}
                                            </div>
                                            <div className="flex flex-wrap items-center justify-between gap-2 pt-1 text-xs">
                                                <div className="flex items-center gap-1.5">
                                                    {work.year && (
                                                        <Badge variant="outline" size="xs" radius="full" className="tabular-nums">
                                                            {work.year}
                                                        </Badge>
                                                    )}
                                                    {typeof work.cited_by_count === "number" && work.cited_by_count > 0 && (
                                                        <Badge variant="info-light" size="xs" radius="full" className="tabular-nums">
                                                            Cited by {work.cited_by_count.toLocaleString()}
                                                        </Badge>
                                                    )}
                                                </div>
                                                {targetUrl && (
                                                    <a
                                                        href={targetUrl}
                                                        target="_blank"
                                                        rel="noreferrer"
                                                        className="text-primary inline-flex items-center gap-1 font-medium hover:underline"
                                                    >
                                                        {work.open_access_url ? "Open Access PDF" : "View Record"}
                                                        <ExternalLink className="size-3" />
                                                    </a>
                                                )}
                                            </div>
                                        </div>
                                    );
                                })}
                            </div>
                        </FramePanel>
                    </Frame>
                )}
            </div>
        </LibraryShell>
    );
}
