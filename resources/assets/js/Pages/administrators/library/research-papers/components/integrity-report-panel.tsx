import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { cn } from "@/lib/utils";
import {
    AlertTriangle,
    BookOpen,
    CheckCircle2,
    Clock,
    ExternalLink,
    FileSearch,
    HelpCircle,
    Loader2,
    RefreshCw,
    ShieldAlert,
    ShieldCheck,
} from "lucide-react";

export interface IntegrityDriverInfo {
    configured_driver: string;
    active_driver: string;
    external_configured: boolean;
}

export interface IntegritySummary {
    id: number;
    status: "pending" | "completed" | "failed" | string;
    provider: string;
    overall_similarity_percent: number;
    campus_similarity_percent: number;
    external_similarity_percent: number | null;
    total_references_found: number;
    verified_references_count: number;
    unverified_references_count: number;
    retracted_references_count: number;
    scanned_at?: string | null;
}

export interface CampusMatch {
    paper_id: number;
    title: string;
    publication_year?: number | null;
    similarity_percent: number;
    matched_shingles?: number;
    exact_duplicate?: boolean;
    sample_excerpts?: string[];
}

export interface ExternalMatch {
    source: string;
    title: string;
    url?: string | null;
    similarity_score?: number;
    matched_excerpt?: string | null;
    year?: number | null;
}

export interface CitationCheckItem {
    raw: string;
    doi?: string | null;
    status: "verified" | "unverified" | "retracted" | string;
    provider?: string | null;
    source?: string | null;
    matched_title?: string | null;
    matched_authors?: string[];
    matched_year?: number | null;
    cited_by_count?: number | null;
    url?: string | null;
}

export interface RelatedWorkItem {
    title: string;
    year?: number | null;
    authors?: string[];
    cited_by_count?: number;
    doi?: string | null;
    url?: string | null;
    open_access_url?: string | null;
}

export interface IntegrityReport extends IntegritySummary {
    word_count: number;
    campus_matches: CampusMatch[];
    external_matches: ExternalMatch[];
    citations_report: CitationCheckItem[];
    related_literature: RelatedWorkItem[];
    external_scan_id?: string | null;
    error_message?: string | null;
}

export function similarityBadgeClasses(percent: number): string {
    if (percent >= 30) {
        return "border-rose-300 bg-rose-500/15 text-rose-700 dark:border-rose-800 dark:text-rose-300";
    }
    if (percent >= 15) {
        return "border-amber-300 bg-amber-500/15 text-amber-800 dark:border-amber-800 dark:text-amber-300";
    }
    return "border-emerald-300 bg-emerald-500/15 text-emerald-700 dark:border-emerald-800 dark:text-emerald-300";
}

export function similarityLabel(percent: number): string {
    if (percent >= 30) return "High overlap";
    if (percent >= 15) return "Review overlap";
    return "Low overlap";
}

interface IntegrityReportPanelProps {
    report: IntegrityReport | null;
    driver?: IntegrityDriverInfo;
    scanning?: boolean;
    loading?: boolean;
    onScan: (forceReparse?: boolean) => void;
}

export function IntegrityReportPanel({ report, driver, scanning = false, loading = false, onScan }: IntegrityReportPanelProps) {
    if (loading) {
        return (
            <div className="text-muted-foreground flex items-center justify-center gap-2 py-12 text-sm">
                <Loader2 className="h-4 w-4 animate-spin" />
                Loading integrity report...
            </div>
        );
    }

    const providerLabel =
        (report?.provider ?? driver?.active_driver ?? "builtin") === "builtin"
            ? "Campus Repository + Crossref / OpenAlex"
            : (report?.provider ?? driver?.active_driver ?? "builtin").toUpperCase();

    return (
        <div className="space-y-5">
            {/* Toolbar */}
            <div className="bg-muted/30 flex flex-wrap items-center justify-between gap-3 rounded-lg border p-3.5">
                <div className="space-y-0.5 text-xs">
                    <div className="flex flex-wrap items-center gap-2">
                        <span className="text-foreground font-medium">Scanner:</span>
                        <Badge variant="outline" className="font-mono text-[11px]">
                            {providerLabel}
                        </Badge>
                        {report?.status === "pending" && (
                            <Badge variant="secondary" className="gap-1 bg-amber-500/15 text-amber-800 dark:text-amber-200">
                                <Clock className="h-3 w-3" /> Awaiting external webhook
                            </Badge>
                        )}
                        {report?.status === "failed" && (
                            <Badge variant="destructive" className="gap-1">
                                <ShieldAlert className="h-3 w-3" /> Failed
                            </Badge>
                        )}
                    </div>
                    <p className="text-muted-foreground">
                        {report?.scanned_at
                            ? `Last checked ${report.scanned_at} • ${report.word_count.toLocaleString()} words analyzed`
                            : "No originality or citation check has been run for this manuscript yet."}
                    </p>
                </div>
                <div className="flex items-center gap-2">
                    <Button type="button" size="sm" onClick={() => onScan(Boolean(report))} disabled={scanning} className="gap-1.5">
                        {scanning ? <Loader2 className="h-3.5 w-3.5 animate-spin" /> : <RefreshCw className="h-3.5 w-3.5" />}
                        {scanning ? "Scanning..." : report ? "Re-run Check" : "Run Integrity Check"}
                    </Button>
                </div>
            </div>

            {!report ? (
                <div className="bg-muted/20 flex flex-col items-center justify-center rounded-lg border border-dashed px-6 py-10 text-center">
                    <FileSearch className="text-muted-foreground mb-2 h-8 w-8 opacity-60" />
                    <p className="text-sm font-medium">Ready to verify originality &amp; references</p>
                    <p className="text-muted-foreground mt-1 max-w-md text-xs">
                        Checks this paper against the campus research archive for overlapping passages, verifies DOIs and bibliography entries via
                        Crossref &amp; OpenAlex, flags retracted citations, and discovers related scholarly works.
                    </p>
                </div>
            ) : (
                <>
                    {report.status === "failed" && report.error_message && (
                        <div className="rounded-lg border border-rose-500/30 bg-rose-500/10 p-3 text-xs text-rose-800 dark:text-rose-200">
                            <strong>Scan Error:</strong> {report.error_message}
                        </div>
                    )}

                    {report.status === "pending" && (
                        <div className="rounded-lg border border-amber-500/30 bg-amber-500/10 p-3 text-xs text-amber-900 dark:text-amber-200">
                            Campus similarity and citation checks below are ready. External plagiarism scan (
                            <span className="font-mono">{report.external_scan_id}</span>) is pending webhook completion.
                        </div>
                    )}

                    {/* KPI Metrics */}
                    <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                        <div className="rounded-lg border p-3">
                            <p className="text-muted-foreground text-xs">Overall Similarity</p>
                            <div className="mt-1 flex items-baseline justify-between gap-2">
                                <span className="text-xl font-bold tabular-nums">{report.overall_similarity_percent.toFixed(1)}%</span>
                                <Badge variant="outline" className={cn("text-[10px]", similarityBadgeClasses(report.overall_similarity_percent))}>
                                    {similarityLabel(report.overall_similarity_percent)}
                                </Badge>
                            </div>
                        </div>

                        <div className="rounded-lg border p-3">
                            <p className="text-muted-foreground text-xs">Campus Archive Match</p>
                            <div className="mt-1 flex items-baseline justify-between gap-2">
                                <span className="text-xl font-bold tabular-nums">{report.campus_similarity_percent.toFixed(1)}%</span>
                                <span className="text-muted-foreground text-[11px]">{report.campus_matches.length} matched</span>
                            </div>
                        </div>

                        <div className="rounded-lg border p-3">
                            <p className="text-muted-foreground text-xs">Citations Verified</p>
                            <div className="mt-1 flex items-baseline justify-between gap-2">
                                <span className="text-xl font-bold tabular-nums">
                                    {report.verified_references_count}/{report.total_references_found}
                                </span>
                                <span className="text-muted-foreground text-[11px]">
                                    {report.unverified_references_count} unverified
                                </span>
                            </div>
                        </div>

                        <div className="rounded-lg border p-3">
                            <p className="text-muted-foreground text-xs">Retracted Citations</p>
                            <div className="mt-1 flex items-baseline justify-between gap-2">
                                <span
                                    className={cn(
                                        "text-xl font-bold tabular-nums",
                                        report.retracted_references_count > 0 ? "text-rose-600 dark:text-rose-400" : "text-emerald-600",
                                    )}
                                >
                                    {report.retracted_references_count}
                                </span>
                                {report.retracted_references_count > 0 ? (
                                    <Badge variant="destructive" className="text-[10px]">
                                        Action Needed
                                    </Badge>
                                ) : (
                                    <ShieldCheck className="h-4 w-4 text-emerald-600" />
                                )}
                            </div>
                        </div>
                    </div>

                    {/* Campus Matches */}
                    <div className="space-y-2.5">
                        <h4 className="text-sm font-semibold">Campus Repository Overlap ({report.campus_matches.length})</h4>
                        {report.campus_matches.length === 0 ? (
                            <p className="text-muted-foreground rounded-lg border border-dashed p-3 text-xs">
                                No significant text overlap detected against existing campus research papers.
                            </p>
                        ) : (
                            <div className="space-y-2.5">
                                {report.campus_matches.map((match) => (
                                    <div key={match.paper_id} className="space-y-2 rounded-lg border p-3 text-xs">
                                        <div className="flex flex-wrap items-center justify-between gap-2">
                                            <div className="font-medium">
                                                {match.title}
                                                {match.publication_year ? (
                                                    <span className="text-muted-foreground ml-1.5 font-normal">({match.publication_year})</span>
                                                ) : null}
                                            </div>
                                            <div className="flex items-center gap-1.5">
                                                {match.exact_duplicate && (
                                                    <Badge variant="destructive" className="text-[10px]">
                                                        Exact Duplicate
                                                    </Badge>
                                                )}
                                                <Badge variant="outline" className={cn("tabular-nums", similarityBadgeClasses(match.similarity_percent))}>
                                                    {match.similarity_percent.toFixed(1)}% overlap
                                                </Badge>
                                            </div>
                                        </div>
                                        {match.sample_excerpts && match.sample_excerpts.length > 0 && (
                                            <div className="space-y-1.5">
                                                {match.sample_excerpts.map((excerpt, idx) => (
                                                    <blockquote
                                                        key={idx}
                                                        className="bg-muted/40 text-muted-foreground border-l-2 border-amber-500/60 py-1.5 pr-2 pl-3 italic"
                                                    >
                                                        &ldquo;{excerpt}&rdquo;
                                                    </blockquote>
                                                ))}
                                            </div>
                                        )}
                                    </div>
                                ))}
                            </div>
                        )}
                    </div>

                    {/* External Matches */}
                    {report.external_matches.length > 0 && (
                        <div className="space-y-2.5">
                            <h4 className="text-sm font-semibold">
                                External Academic &amp; Web Matches ({report.external_matches.length})
                            </h4>
                            <div className="space-y-2">
                                {report.external_matches.map((match, idx) => (
                                    <div key={idx} className="space-y-1.5 rounded-lg border p-3 text-xs">
                                        <div className="flex flex-wrap items-center justify-between gap-2">
                                            <div className="flex items-center gap-2 font-medium">
                                                <span>{match.title}</span>
                                                {match.url && (
                                                    <a
                                                        href={match.url}
                                                        target="_blank"
                                                        rel="noreferrer"
                                                        className="text-indigo-600 hover:underline inline-flex items-center gap-0.5"
                                                    >
                                                        Source <ExternalLink className="h-3 w-3" />
                                                    </a>
                                                )}
                                            </div>
                                            <Badge variant="outline" className="text-[10px] uppercase">
                                                {match.source}
                                                {typeof match.similarity_score === "number" ? ` • ${match.similarity_score.toFixed(1)}%` : ""}
                                            </Badge>
                                        </div>
                                        {match.matched_excerpt && (
                                            <p className="text-muted-foreground line-clamp-2 italic">&ldquo;{match.matched_excerpt}&rdquo;</p>
                                        )}
                                    </div>
                                ))}
                            </div>
                        </div>
                    )}

                    {/* Citations Verification */}
                    <div className="space-y-2.5">
                        <h4 className="text-sm font-semibold">Reference Verification ({report.citations_report.length})</h4>
                        {report.citations_report.length === 0 ? (
                            <p className="text-muted-foreground rounded-lg border border-dashed p-3 text-xs">
                                No DOIs or structured reference entries were detected in the extracted text.
                            </p>
                        ) : (
                            <div className="max-h-72 space-y-2 overflow-y-auto pr-1">
                                {report.citations_report.map((item, idx) => (
                                    <div key={idx} className="space-y-1 rounded-lg border p-2.5 text-xs">
                                        <div className="flex flex-wrap items-start justify-between gap-2">
                                            <p className="text-foreground font-medium">
                                                {item.matched_title || item.raw}
                                            </p>
                                            {item.status === "retracted" ? (
                                                <Badge variant="destructive" className="shrink-0 gap-1 text-[10px]">
                                                    <AlertTriangle className="h-3 w-3" /> Retracted
                                                </Badge>
                                            ) : item.status === "verified" ? (
                                                <Badge
                                                    variant="outline"
                                                    className="shrink-0 gap-1 border-emerald-300 bg-emerald-500/10 text-[10px] text-emerald-700 dark:text-emerald-300"
                                                >
                                                    <CheckCircle2 className="h-3 w-3" /> Verified
                                                    {item.provider || item.source ? ` (${item.provider || item.source})` : ""}
                                                </Badge>
                                            ) : (
                                                <Badge
                                                    variant="outline"
                                                    className="shrink-0 gap-1 border-amber-300 bg-amber-500/10 text-[10px] text-amber-800 dark:text-amber-300"
                                                >
                                                    <HelpCircle className="h-3 w-3" /> Unverified
                                                </Badge>
                                            )}
                                        </div>
                                        {item.matched_title && item.raw !== item.matched_title && (
                                            <p className="text-muted-foreground line-clamp-1">{item.raw}</p>
                                        )}
                                        <div className="text-muted-foreground flex flex-wrap items-center gap-2 text-[11px]">
                                            {item.matched_authors && item.matched_authors.length > 0 && (
                                                <span>{item.matched_authors.slice(0, 3).join(", ")}</span>
                                            )}
                                            {item.matched_year && <span>({item.matched_year})</span>}
                                            {typeof item.cited_by_count === "number" && item.cited_by_count > 0 && (
                                                <span>Cited by {item.cited_by_count.toLocaleString()}</span>
                                            )}
                                            {item.doi && <span className="font-mono">DOI: {item.doi}</span>}
                                            {item.url && (
                                                <a
                                                    href={item.url}
                                                    target="_blank"
                                                    rel="noreferrer"
                                                    className="text-indigo-600 hover:underline inline-flex items-center gap-0.5"
                                                >
                                                    Open Record <ExternalLink className="h-3 w-3" />
                                                </a>
                                            )}
                                        </div>
                                    </div>
                                ))}
                            </div>
                        )}
                    </div>

                    {/* Related Academic Literature */}
                    {report.related_literature.length > 0 && (
                        <div className="space-y-2">
                            <h4 className="flex items-center gap-1.5 text-sm font-semibold">
                                <BookOpen className="h-4 w-4 text-indigo-600" />
                                Related Open-Access Literature ({report.related_literature.length})
                            </h4>
                            <div className="grid gap-2 sm:grid-cols-2">
                                {report.related_literature.map((work, idx) => (
                                    <div key={idx} className="rounded-lg border p-2.5 text-xs">
                                        <p className="line-clamp-2 font-medium">{work.title}</p>
                                        <p className="text-muted-foreground mt-1 line-clamp-1 text-[11px]">
                                            {[work.authors?.slice(0, 3).join(", "), work.year, work.cited_by_count ? `Cited by ${work.cited_by_count}` : null]
                                                .filter(Boolean)
                                                .join(" • ")}
                                        </p>
                                        {(work.open_access_url || work.url) && (
                                            <a
                                                href={work.open_access_url || work.url || "#"}
                                                target="_blank"
                                                rel="noreferrer"
                                                className="mt-1 inline-flex items-center gap-1 text-[11px] text-indigo-600 hover:underline"
                                            >
                                                View Paper <ExternalLink className="h-3 w-3" />
                                            </a>
                                        )}
                                    </div>
                                ))}
                            </div>
                        </div>
                    )}
                </>
            )}
        </div>
    );
}
