import { cn } from "@/lib/utils";
import { LoaderCircle, StickyNote } from "lucide-react";
import type { PDFDocumentProxy, RenderTask } from "pdfjs-dist";
import { useEffect, useRef, useState } from "react";

export type ReaderFitMode = "width" | "page" | "manual";
export type ReaderSurfaceTheme = "paper" | "sepia" | "dark";

interface TextSpanItem {
    id: number;
    str: string;
    left: number;
    top: number;
    fontSize: number;
    width: number;
    scaleX: number;
    angle: number;
    matchesQuery: boolean;
}

interface PdfPageCanvasProps {
    document: PDFDocumentProxy;
    pageNumber: number;
    zoom: number;
    fitMode: ReaderFitMode;
    surfaceTheme: ReaderSurfaceTheme;
    containerWidth: number;
    containerHeight: number;
    lazy?: boolean;
    highlightQuery?: string;
    onBecomeVisible?: (pageNumber: number) => void;
    onCreateNoteFromSelection?: (selectedText: string, pageNumber: number) => void;
}

function multiplyTransform(m1: number[], m2: number[]): number[] {
    return [
        m1[0] * m2[0] + m1[2] * m2[1],
        m1[1] * m2[0] + m1[3] * m2[1],
        m1[0] * m2[2] + m1[2] * m2[3],
        m1[1] * m2[2] + m1[3] * m2[3],
        m1[0] * m2[4] + m1[2] * m2[5] + m1[4],
        m1[1] * m2[4] + m1[3] * m2[5] + m1[5],
    ];
}

export function PdfPageCanvas({
    document,
    pageNumber,
    zoom,
    fitMode,
    surfaceTheme,
    containerWidth,
    containerHeight,
    lazy = false,
    highlightQuery = "",
    onBecomeVisible,
    onCreateNoteFromSelection,
}: PdfPageCanvasProps) {
    const wrapperRef = useRef<HTMLDivElement>(null);
    const canvasRef = useRef<HTMLCanvasElement>(null);
    const textLayerRef = useRef<HTMLDivElement>(null);
    const renderTaskRef = useRef<RenderTask | null>(null);
    const [shouldRender, setShouldRender] = useState(!lazy);
    const [rendering, setRendering] = useState(true);
    const [textSpans, setTextSpans] = useState<TextSpanItem[]>([]);
    const [selectionSnippet, setSelectionSnippet] = useState<string | null>(null);
    const [dimensions, setDimensions] = useState<{ width: number; height: number }>({
        width: Math.min(820, Math.max(280, containerWidth)),
        height: Math.round(Math.min(820, Math.max(280, containerWidth)) * 1.33),
    });

    useEffect(() => {
        if (!lazy || !wrapperRef.current) return;

        const renderObserver = new IntersectionObserver(
            ([entry]) => {
                if (entry.isIntersecting) {
                    setShouldRender(true);
                }
            },
            { rootMargin: "700px 0px" },
        );

        renderObserver.observe(wrapperRef.current);

        return () => renderObserver.disconnect();
    }, [lazy]);

    useEffect(() => {
        if (!onBecomeVisible || !wrapperRef.current) return;

        const activeObserver = new IntersectionObserver(
            ([entry]) => {
                if (entry.isIntersecting && entry.intersectionRatio >= 0.45) {
                    onBecomeVisible(pageNumber);
                }
            },
            { threshold: [0.45, 0.65] },
        );

        activeObserver.observe(wrapperRef.current);

        return () => activeObserver.disconnect();
    }, [onBecomeVisible, pageNumber]);

    useEffect(() => {
        if (!shouldRender) return;

        let cancelled = false;
        setRendering(true);

        void document.getPage(pageNumber).then(async (page) => {
            if (cancelled || !canvasRef.current) return;
            renderTaskRef.current?.cancel();

            const baseViewport = page.getViewport({ scale: 1 });
            const availableWidth = Math.max(260, containerWidth);
            const availableHeight = Math.max(320, containerHeight);

            const widthScale = Math.min(2.2, availableWidth / baseViewport.width);
            const pageScale = Math.min(widthScale, availableHeight / baseViewport.height);

            const cssScale =
                fitMode === "page"
                    ? pageScale * zoom
                    : fitMode === "width"
                      ? widthScale * zoom
                      : Math.min(2.4, Math.max(0.5, zoom * Math.min(1.25, availableWidth / baseViewport.width)));

            const pixelRatio = Math.min(window.devicePixelRatio || 1, 2);
            const cssViewport = page.getViewport({ scale: cssScale });
            const cssWidth = Math.floor(cssViewport.width);
            const cssHeight = Math.floor(cssViewport.height);
            setDimensions({ width: cssWidth, height: cssHeight });

            const viewport = page.getViewport({ scale: cssScale * pixelRatio });
            const canvas = canvasRef.current;
            const context = canvas.getContext("2d");
            if (!context) return;

            canvas.width = Math.floor(viewport.width);
            canvas.height = Math.floor(viewport.height);
            canvas.style.width = `${cssWidth}px`;
            canvas.style.height = `${cssHeight}px`;

            const task = page.render({ canvas, canvasContext: context, viewport });
            renderTaskRef.current = task;

            try {
                await task.promise;
                if (cancelled) return;
                setRendering(false);

                // Populate selectable text layer aligned with CSS viewport
                const textContent = await page.getTextContent();
                if (cancelled) return;

                const normalizedQuery = highlightQuery.trim().toLocaleLowerCase();
                const items: TextSpanItem[] = [];
                let spanId = 0;

                for (const rawItem of textContent.items) {
                    if (!("str" in rawItem) || !rawItem.str) continue;
                    const tx = multiplyTransform(cssViewport.transform, rawItem.transform);
                    const fontHeight = Math.hypot(tx[2], tx[3]) || Math.hypot(tx[0], tx[1]) || 10;
                    const angle = Math.atan2(tx[1], tx[0]);
                    const targetWidth = Math.max(1, (rawItem.width || 0) * cssScale);

                    items.push({
                        id: spanId++,
                        str: rawItem.str,
                        left: tx[4],
                        top: tx[5] - fontHeight,
                        fontSize: fontHeight,
                        width: targetWidth,
                        scaleX: 1,
                        angle,
                        matchesQuery: normalizedQuery !== "" && rawItem.str.toLocaleLowerCase().includes(normalizedQuery),
                    });
                }

                setTextSpans(items);
            } catch (renderError) {
                if ((renderError as Error).name !== "RenderingCancelledException") {
                    throw renderError;
                }
            }
        });

        return () => {
            cancelled = true;
            renderTaskRef.current?.cancel();
        };
    }, [containerHeight, containerWidth, document, fitMode, highlightQuery, pageNumber, shouldRender, zoom]);

    const handleMouseUp = () => {
        if (!onCreateNoteFromSelection) return;
        const selected = window.getSelection()?.toString().trim() ?? "";
        if (selected.length >= 3 && selected.length <= 1500) {
            setSelectionSnippet(selected);
        } else {
            setSelectionSnippet(null);
        }
    };

    const surfaceFilterClass =
        surfaceTheme === "sepia"
            ? "sepia-[0.22] contrast-[0.96] brightness-[0.98]"
            : surfaceTheme === "dark"
              ? "invert-[0.88] hue-rotate-180 contrast-[0.92] brightness-[0.95]"
              : "";

    return (
        <div
            ref={wrapperRef}
            data-page-number={pageNumber}
            className="relative flex shrink-0 flex-col items-center"
            style={{ minWidth: dimensions.width, minHeight: dimensions.height }}
        >
            <div
                className={cn(
                    "relative overflow-hidden rounded-sm bg-white shadow-lg ring-1 ring-black/10 dark:ring-white/10",
                    surfaceTheme === "dark" && "bg-zinc-900 shadow-black/50",
                )}
                style={{ width: dimensions.width, height: dimensions.height }}
                onMouseUp={handleMouseUp}
            >
                <canvas
                    ref={canvasRef}
                    className={cn("block bg-white transition-[filter] duration-150", surfaceFilterClass)}
                    aria-label={`Page ${pageNumber}`}
                />

                {/* Selectable PDF TextLayer */}
                {!rendering && textSpans.length > 0 && (
                    <div
                        ref={textLayerRef}
                        className="absolute inset-0 select-text overflow-hidden leading-none"
                        aria-label={`Selectable text for page ${pageNumber}`}
                    >
                        {textSpans.map((span) => (
                            <span
                                key={span.id}
                                style={{
                                    position: "absolute",
                                    left: `${span.left}px`,
                                    top: `${span.top}px`,
                                    fontSize: `${span.fontSize}px`,
                                    width: `${span.width}px`,
                                    transformOrigin: "0% 0%",
                                    transform: span.angle !== 0 ? `rotate(${span.angle}rad)` : undefined,
                                }}
                                className={cn(
                                    "whitespace-pre text-transparent selection:bg-sky-500/35",
                                    span.matchesQuery && "rounded-[2px] bg-amber-400/45 ring-1 ring-amber-500/60",
                                )}
                            >
                                {span.str}
                            </span>
                        ))}
                    </div>
                )}

                {selectionSnippet && onCreateNoteFromSelection && (
                    <div className="absolute top-3 right-3 z-20">
                        <button
                            type="button"
                            onClick={() => {
                                onCreateNoteFromSelection(selectionSnippet, pageNumber);
                                setSelectionSnippet(null);
                                window.getSelection()?.removeAllRanges();
                            }}
                            className="bg-primary text-primary-foreground inline-flex items-center gap-1.5 rounded-full px-3 py-1.5 text-xs font-semibold shadow-md transition-transform hover:opacity-95 active:scale-95"
                        >
                            <StickyNote className="size-3.5" />
                            Save Selection as Note
                        </button>
                    </div>
                )}

                {rendering && (
                    <div className="bg-muted/40 absolute inset-0 flex items-center justify-center backdrop-blur-[1px]">
                        <LoaderCircle className="text-muted-foreground size-6 animate-spin" />
                    </div>
                )}
            </div>
            {lazy && (
                <span className="text-muted-foreground mt-2 text-[11px] font-medium tabular-nums">
                    Page {pageNumber}
                </span>
            )}
        </div>
    );
}
