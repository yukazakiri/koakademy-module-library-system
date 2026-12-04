import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { ScrollArea } from "@/components/ui/scroll-area";
import { Tabs, TabsContent, TabsList, TabsTrigger } from "@/components/ui/tabs";
import { Textarea } from "@/components/ui/textarea";
import { cn } from "@/lib/utils";
import { Bookmark, ListTree, LoaderCircle, Plus, Search, StickyNote, Trash2, X } from "lucide-react";
import type { PDFDocumentProxy, PDFPageProxy, RenderTask } from "pdfjs-dist";
import { useEffect, useRef, useState } from "react";
import type { ReaderBookmark } from "./use-guest-reading-state";

export interface ReaderOutlineEntry {
    title: string;
    pageNumber: number | null;
    depth: number;
}

export interface ReaderSearchHit {
    page: number;
    snippet: string;
    count: number;
}

export interface ReaderStudyNote {
    id: number;
    page: number;
    selected_text?: string | null;
    note: string;
    color: "amber" | "sky" | "emerald" | "rose";
    updated_at?: string | null;
}

export type ReaderSidebarTab = "pages" | "outline" | "bookmarks" | "notes" | "search";

interface ReaderSidebarPanelProps {
    document: PDFDocumentProxy | null;
    pageCount: number;
    currentPage: number;
    activeTab: ReaderSidebarTab;
    onTabChange: (tab: ReaderSidebarTab) => void;
    outline: ReaderOutlineEntry[];
    bookmarks: ReaderBookmark[];
    notes: ReaderStudyNote[];
    draftNoteQuote?: string | null;
    onClearDraftNoteQuote?: () => void;
    onAddNote: (payload: { page: number; note: string; selected_text?: string | null; color: ReaderStudyNote["color"] }) => Promise<void>;
    onDeleteNote: (note: ReaderStudyNote) => Promise<void>;
    isGuest: boolean;
    searchQuery: string;
    onSearchQueryChange: (value: string) => void;
    searching: boolean;
    searchScannedPages: number;
    searchResults: ReaderSearchHit[];
    onSearchSubmit: () => void;
    onCancelSearch: () => void;
    onSelectPage: (pageNumber: number) => void;
    onRemoveBookmark: (bookmark: ReaderBookmark) => void;
    onPromptSync?: () => void;
}

const NOTE_COLOR_CLASSES: Record<ReaderStudyNote["color"], string> = {
    amber: "border-l-amber-500 bg-amber-500/5",
    sky: "border-l-sky-500 bg-sky-500/5",
    emerald: "border-l-emerald-500 bg-emerald-500/5",
    rose: "border-l-rose-500 bg-rose-500/5",
};

export function ReaderSidebarPanel({
    document,
    pageCount,
    currentPage,
    activeTab,
    onTabChange,
    outline,
    bookmarks,
    notes,
    draftNoteQuote,
    onClearDraftNoteQuote,
    onAddNote,
    onDeleteNote,
    isGuest,
    searchQuery,
    onSearchQueryChange,
    searching,
    searchScannedPages,
    searchResults,
    onSearchSubmit,
    onCancelSearch,
    onSelectPage,
    onRemoveBookmark,
    onPromptSync,
}: ReaderSidebarPanelProps) {
    const searchInputRef = useRef<HTMLInputElement>(null);
    const [noteText, setNoteText] = useState("");
    const [noteColor, setNoteColor] = useState<ReaderStudyNote["color"]>("amber");
    const [savingNote, setSavingNote] = useState(false);

    useEffect(() => {
        if (activeTab === "search") {
            const timer = window.setTimeout(() => searchInputRef.current?.focus(), 60);
            return () => window.clearTimeout(timer);
        }
    }, [activeTab]);

    const handleSaveNote = async (event: React.FormEvent) => {
        event.preventDefault();
        if (noteText.trim() === "" || savingNote) return;
        setSavingNote(true);
        try {
            await onAddNote({
                page: currentPage,
                note: noteText.trim(),
                selected_text: draftNoteQuote ?? null,
                color: noteColor,
            });
            setNoteText("");
            onClearDraftNoteQuote?.();
        } finally {
            setSavingNote(false);
        }
    };

    return (
        <Tabs
            value={activeTab}
            onValueChange={(value) => onTabChange(value as ReaderSidebarTab)}
            className="flex h-full min-h-0 flex-col"
        >
            <div className="border-border/70 border-b px-2 py-2">
                <TabsList className="grid w-full grid-cols-5">
                    <TabsTrigger value="pages" className="px-1 text-[11px]">
                        Pages
                    </TabsTrigger>
                    <TabsTrigger value="outline" className="px-1 text-[11px]">
                        TOC
                    </TabsTrigger>
                    <TabsTrigger value="bookmarks" className="px-1 text-[11px]">
                        Saved
                    </TabsTrigger>
                    <TabsTrigger value="notes" className="px-1 text-[11px]">
                        Notes ({notes.length})
                    </TabsTrigger>
                    <TabsTrigger value="search" className="px-1 text-[11px]">
                        Search
                    </TabsTrigger>
                </TabsList>
            </div>

            <TabsContent value="pages" className="mt-0 min-h-0 flex-1 overflow-hidden">
                <ScrollArea className="h-full px-3 py-3">
                    <div className="grid grid-cols-2 gap-2.5 pb-6">
                        {document &&
                            Array.from({ length: pageCount }, (_, index) => index + 1).map((pageNumber) => (
                                <PdfThumbnail
                                    key={pageNumber}
                                    document={document}
                                    pageNumber={pageNumber}
                                    active={pageNumber === currentPage}
                                    onSelect={onSelectPage}
                                />
                            ))}
                    </div>
                </ScrollArea>
            </TabsContent>

            <TabsContent value="outline" className="mt-0 min-h-0 flex-1 overflow-hidden">
                <ScrollArea className="h-full px-3 py-3">
                    <div className="space-y-1 pb-6">
                        {outline.length > 0 ? (
                            outline.map((entry, idx) => (
                                <button
                                    key={`${entry.title}-${idx}`}
                                    type="button"
                                    disabled={entry.pageNumber === null}
                                    onClick={() => entry.pageNumber !== null && onSelectPage(entry.pageNumber)}
                                    style={{ paddingLeft: `${8 + Math.min(entry.depth, 4) * 12}px` }}
                                    className={cn(
                                        "hover:bg-muted/70 flex w-full items-center justify-between gap-2 rounded-lg py-1.5 pr-2 text-left text-xs transition-colors",
                                        entry.pageNumber === currentPage && "bg-primary/10 text-primary font-semibold",
                                        entry.pageNumber === null && "text-muted-foreground opacity-60",
                                    )}
                                >
                                    <span className="flex min-w-0 items-center gap-1.5">
                                        <ListTree className="size-3 shrink-0 opacity-60" />
                                        <span className="truncate">{entry.title}</span>
                                    </span>
                                    {entry.pageNumber !== null && (
                                        <span className="text-muted-foreground shrink-0 text-[11px] tabular-nums">
                                            {entry.pageNumber}
                                        </span>
                                    )}
                                </button>
                            ))
                        ) : (
                            <EmptySidebar message="This PDF does not include an embedded Table of Contents." />
                        )}
                    </div>
                </ScrollArea>
            </TabsContent>

            <TabsContent value="bookmarks" className="mt-0 min-h-0 flex-1 overflow-hidden">
                <ScrollArea className="h-full px-3 py-3">
                    <div className="space-y-2 pb-6">
                        {isGuest && (
                            <div className="bg-muted/50 border-border/70 mb-3 rounded-xl border p-3 text-xs leading-relaxed">
                                <p className="text-muted-foreground">
                                    Bookmarks are stored on this device while reading as a guest.
                                </p>
                                {onPromptSync && (
                                    <button
                                        type="button"
                                        onClick={onPromptSync}
                                        className="text-primary mt-1.5 font-semibold underline-offset-4 hover:underline"
                                    >
                                        Sign in to sync across devices
                                    </button>
                                )}
                            </div>
                        )}

                        {bookmarks.length > 0 ? (
                            bookmarks.map((bookmark) => (
                                <div
                                    key={bookmark.id}
                                    className={cn(
                                        "border-border/70 hover:bg-muted/60 flex items-center gap-2 rounded-xl border p-2 transition-colors",
                                        bookmark.page === currentPage && "border-primary/50 bg-primary/5",
                                    )}
                                >
                                    <button
                                        type="button"
                                        onClick={() => onSelectPage(bookmark.page)}
                                        className="flex min-h-9 min-w-0 flex-1 items-center gap-2.5 px-1.5 text-left"
                                    >
                                        <Bookmark className="size-4 shrink-0 fill-amber-500 text-amber-600" />
                                        <div className="min-w-0">
                                            <p className="truncate text-xs font-semibold">
                                                {bookmark.label || `Page ${bookmark.page}`}
                                            </p>
                                            <p className="text-muted-foreground text-[11px] tabular-nums">Page {bookmark.page}</p>
                                        </div>
                                    </button>
                                    <Button
                                        type="button"
                                        size="icon-sm"
                                        variant="ghost"
                                        className="text-muted-foreground hover:text-destructive size-8 shrink-0 rounded-lg"
                                        onClick={() => onRemoveBookmark(bookmark)}
                                        aria-label={`Remove bookmark on page ${bookmark.page}`}
                                    >
                                        <Trash2 className="size-3.5" />
                                    </Button>
                                </div>
                            ))
                        ) : (
                            <EmptySidebar message="Tap the bookmark icon while reading to mark pages for quick return." />
                        )}
                    </div>
                </ScrollArea>
            </TabsContent>

            <TabsContent value="notes" className="mt-0 flex min-h-0 flex-1 flex-col overflow-hidden px-3 pt-3">
                {isGuest ? (
                    <div className="bg-muted/50 border-border/70 rounded-xl border p-4 text-xs leading-relaxed">
                        <p className="text-foreground font-semibold">Synced Study Notes</p>
                        <p className="text-muted-foreground mt-1">
                            Sign in to save page-anchored study notes and highlighted excerpts synced to your KoAkademy account.
                        </p>
                        {onPromptSync && (
                            <Button type="button" size="sm" className="mt-3 w-full text-xs" onClick={onPromptSync}>
                                Sign in to Take Notes
                            </Button>
                        )}
                    </div>
                ) : (
                    <>
                        <form onSubmit={(e) => void handleSaveNote(e)} className="shrink-0 space-y-2 border-b pb-3">
                            <div className="flex items-center justify-between text-[11px]">
                                <span className="text-muted-foreground font-semibold">New note on Page {currentPage}</span>
                                <div className="flex items-center gap-1">
                                    {(["amber", "sky", "emerald", "rose"] as const).map((color) => (
                                        <button
                                            key={color}
                                            type="button"
                                            onClick={() => setNoteColor(color)}
                                            aria-label={`Color ${color}`}
                                            className={cn(
                                                "size-4 rounded-full border",
                                                color === "amber" && "bg-amber-400",
                                                color === "sky" && "bg-sky-400",
                                                color === "emerald" && "bg-emerald-400",
                                                color === "rose" && "bg-rose-400",
                                                noteColor === color && "ring-primary ring-2 ring-offset-1",
                                            )}
                                        />
                                    ))}
                                </div>
                            </div>

                            {draftNoteQuote && (
                                <div className="bg-muted/60 relative rounded-lg border-l-2 border-sky-500 p-2 pr-6 text-[11px] italic">
                                    <span className="line-clamp-3">&ldquo;{draftNoteQuote}&rdquo;</span>
                                    <button
                                        type="button"
                                        onClick={onClearDraftNoteQuote}
                                        className="text-muted-foreground hover:text-foreground absolute top-1.5 right-1.5"
                                        aria-label="Clear quote"
                                    >
                                        <X className="size-3" />
                                    </button>
                                </div>
                            )}

                            <Textarea
                                rows={2}
                                value={noteText}
                                onChange={(e) => setNoteText(e.target.value)}
                                placeholder="Write a study note for this page…"
                                className="resize-none text-xs"
                            />
                            <Button type="submit" size="sm" className="h-8 w-full gap-1.5 text-xs" disabled={savingNote || noteText.trim() === ""}>
                                <Plus className="size-3.5" />
                                {savingNote ? "Saving…" : "Save Note"}
                            </Button>
                        </form>

                        <ScrollArea className="mt-3 min-h-0 flex-1">
                            <div className="space-y-2 pb-6">
                                {notes.length > 0 ? (
                                    notes.map((item) => (
                                        <div
                                            key={item.id}
                                            className={cn(
                                                "border-border/70 rounded-xl border border-l-4 p-2.5 text-xs",
                                                NOTE_COLOR_CLASSES[item.color] ?? NOTE_COLOR_CLASSES.amber,
                                            )}
                                        >
                                            <div className="flex items-center justify-between gap-2">
                                                <button
                                                    type="button"
                                                    onClick={() => onSelectPage(item.page)}
                                                    className="text-primary inline-flex items-center gap-1 font-semibold hover:underline"
                                                >
                                                    <StickyNote className="size-3" />
                                                    Page {item.page}
                                                </button>
                                                <Button
                                                    type="button"
                                                    size="icon-sm"
                                                    variant="ghost"
                                                    className="text-muted-foreground hover:text-destructive size-6"
                                                    onClick={() => void onDeleteNote(item)}
                                                    aria-label="Delete study note"
                                                >
                                                    <Trash2 className="size-3" />
                                                </Button>
                                            </div>
                                            {item.selected_text && (
                                                <p className="text-muted-foreground mt-1.5 line-clamp-2 border-l-2 pl-2 text-[11px] italic">
                                                    &ldquo;{item.selected_text}&rdquo;
                                                </p>
                                            )}
                                            <p className="text-foreground mt-1.5 leading-relaxed whitespace-pre-wrap">{item.note}</p>
                                        </div>
                                    ))
                                ) : (
                                    <EmptySidebar message="Select text on any page or add a study note above to keep key passages organized." />
                                )}
                            </div>
                        </ScrollArea>
                    </>
                )}
            </TabsContent>

            <TabsContent value="search" className="mt-0 flex min-h-0 flex-1 flex-col overflow-hidden px-3 pt-3">
                <form
                    className="flex shrink-0 gap-2"
                    onSubmit={(event) => {
                        event.preventDefault();
                        onSearchSubmit();
                    }}
                >
                    <Input
                        ref={searchInputRef}
                        value={searchQuery}
                        onChange={(event) => onSearchQueryChange(event.target.value)}
                        placeholder="Search inside this eBook…"
                        aria-label="Search PDF text"
                        className="h-9 text-xs"
                    />
                    {searching ? (
                        <Button type="button" size="icon" variant="destructive" className="size-9 shrink-0" onClick={onCancelSearch} aria-label="Cancel search">
                            <X className="size-4" />
                        </Button>
                    ) : (
                        <Button type="submit" size="icon" className="size-9 shrink-0" aria-label="Search">
                            <Search className="size-4" />
                        </Button>
                    )}
                </form>

                {searching && (
                    <div className="text-muted-foreground mt-2 flex items-center justify-between text-[11px]">
                        <span className="flex items-center gap-1.5">
                            <LoaderCircle className="size-3 animate-spin" />
                            Scanning page {searchScannedPages} of {pageCount}…
                        </span>
                        <span className="tabular-nums">{searchResults.length} hit(s)</span>
                    </div>
                )}

                <ScrollArea className="mt-3 min-h-0 flex-1">
                    <div className="space-y-2 pb-6">
                        {searchResults.map((hit) => (
                            <button
                                key={hit.page}
                                type="button"
                                onClick={() => onSelectPage(hit.page)}
                                className={cn(
                                    "border-border/70 hover:bg-muted flex w-full flex-col gap-1 rounded-xl border p-2.5 text-left text-xs transition-colors",
                                    hit.page === currentPage && "border-primary/50 bg-primary/5",
                                )}
                            >
                                <div className="flex items-center justify-between gap-2">
                                    <span className="bg-muted rounded-md px-2 py-0.5 text-[11px] font-semibold tabular-nums">
                                        Page {hit.page}
                                    </span>
                                    <span className="text-muted-foreground text-[10px] tabular-nums">
                                        {hit.count} match{hit.count === 1 ? "" : "es"}
                                    </span>
                                </div>
                                <HighlightedSnippet text={hit.snippet} query={searchQuery} />
                            </button>
                        ))}
                        {!searching && searchQuery.trim() !== "" && searchResults.length === 0 && (
                            <EmptySidebar message="No matching pages found. Try a shorter keyword or check spelling." />
                        )}
                        {!searching && searchQuery.trim() === "" && (
                            <EmptySidebar message="Enter a phrase or term and press Enter to search with highlighted snippets." />
                        )}
                    </div>
                </ScrollArea>
            </TabsContent>
        </Tabs>
    );
}

function HighlightedSnippet({ text, query }: { text: string; query: string }) {
    const cleanQuery = query.trim();
    if (!cleanQuery) {
        return <p className="text-muted-foreground line-clamp-2 text-[11px] leading-relaxed">{text}</p>;
    }

    const escaped = cleanQuery.replace(/[.*+?^${}()|[\]\\]/g, "\\$&");
    const parts = text.split(new RegExp(`(${escaped})`, "gi"));

    return (
        <p className="text-muted-foreground line-clamp-3 text-[11px] leading-relaxed">
            {parts.map((part, index) =>
                part.toLocaleLowerCase() === cleanQuery.toLocaleLowerCase() ? (
                    <mark key={index} className="rounded-xs bg-amber-300/70 px-0.5 text-foreground dark:bg-amber-500/40">
                        {part}
                    </mark>
                ) : (
                    <span key={index}>{part}</span>
                ),
            )}
        </p>
    );
}

function PdfThumbnail({
    document,
    pageNumber,
    active,
    onSelect,
}: {
    document: PDFDocumentProxy;
    pageNumber: number;
    active: boolean;
    onSelect: (page: number) => void;
}) {
    const wrapperRef = useRef<HTMLButtonElement>(null);
    const canvasRef = useRef<HTMLCanvasElement>(null);
    const [visible, setVisible] = useState(false);

    useEffect(() => {
        if (!wrapperRef.current) return;
        const observer = new IntersectionObserver(
            ([entry]) => {
                if (entry.isIntersecting) {
                    setVisible(true);
                    observer.disconnect();
                }
            },
            { rootMargin: "200px 0px" },
        );
        observer.observe(wrapperRef.current);
        return () => observer.disconnect();
    }, []);

    useEffect(() => {
        if (!visible || !canvasRef.current) return;
        let task: RenderTask | null = null;
        let cancelled = false;

        void document.getPage(pageNumber).then(async (page: PDFPageProxy) => {
            if (cancelled || !canvasRef.current) return;
            const viewport = page.getViewport({ scale: 0.22 });
            const canvas = canvasRef.current;
            const context = canvas.getContext("2d");
            if (!context) return;
            canvas.width = viewport.width;
            canvas.height = viewport.height;
            task = page.render({ canvas, canvasContext: context, viewport });
            try {
                await task.promise;
            } catch (renderError) {
                if ((renderError as Error).name !== "RenderingCancelledException") throw renderError;
            }
        });

        return () => {
            cancelled = true;
            task?.cancel();
        };
    }, [document, pageNumber, visible]);

    return (
        <button
            ref={wrapperRef}
            type="button"
            onClick={() => onSelect(pageNumber)}
            className={cn(
                "border-border/75 hover:border-primary/50 flex flex-col items-center gap-1.5 rounded-xl border p-2 transition-colors",
                active && "border-primary bg-primary/5 ring-primary/20 ring-2",
            )}
            aria-label={`Go to page ${pageNumber}`}
            aria-current={active ? "page" : undefined}
        >
            <div className="bg-muted flex aspect-3/4 w-full items-center justify-center overflow-hidden rounded-md ring-1 ring-black/10 dark:ring-white/10">
                {visible ? (
                    <canvas ref={canvasRef} className="max-h-full max-w-full bg-white" />
                ) : (
                    <LoaderCircle className="text-muted-foreground size-4 animate-spin" />
                )}
            </div>
            <span className={cn("text-xs tabular-nums", active ? "text-primary font-semibold" : "text-muted-foreground")}>
                {pageNumber}
            </span>
        </button>
    );
}

function EmptySidebar({ message }: { message: string }) {
    return (
        <p className="text-muted-foreground border-border/80 rounded-xl border border-dashed p-4 text-center text-xs leading-relaxed">
            {message}
        </p>
    );
}
