import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Loader2, Sparkles } from "lucide-react";
import { useState } from "react";
import { toast } from "sonner";

export interface IsbnLookupBook {
    source: string;
    isbn: string;
    title: string;
    authors: string[];
    publisher?: string | null;
    publication_year?: number | null;
    pages?: number | null;
    description?: string | null;
    cover_image_url?: string | null;
    matched_author_id?: number | null;
    matched_category_id?: number | null;
}

interface IsbnAutofillBarProps {
    initialIsbn?: string;
    onApply: (data: IsbnLookupBook) => void;
}

export function IsbnAutofillBar({ initialIsbn = "", onApply }: IsbnAutofillBarProps) {
    const [isbn, setIsbn] = useState(initialIsbn);
    const [loading, setLoading] = useState(false);

    const handleLookup = async () => {
        const clean = isbn.trim();
        if (!clean) {
            toast.error("Enter an ISBN-10 or ISBN-13 to look up.");
            return;
        }
        setLoading(true);
        try {
            const response = await window.axios.get<{ book: IsbnLookupBook }>("/administrators/library/books/lookup-isbn", {
                params: { isbn: clean },
            });
            onApply(response.data.book);
            toast.success(`Metadata imported from ${response.data.book.source === "open_library" ? "Open Library" : "Google Books"}.`);
        } catch (error: any) {
            toast.error(error?.response?.data?.message ?? "No bibliographic record found for this ISBN.");
        } finally {
            setLoading(false);
        }
    };

    return (
        <div className="bg-muted/35 flex flex-wrap items-center justify-between gap-3 rounded-2xl border px-4 py-3">
            <div className="min-w-0">
                <p className="text-foreground text-xs font-semibold">ISBN Auto-Cataloging</p>
                <p className="text-muted-foreground text-[11px]">
                    Autofill title, publisher, year, page count, and cover from Open Library or Google Books.
                </p>
            </div>
            <div className="flex w-full max-w-sm items-center gap-2">
                <Input
                    value={isbn}
                    onChange={(e) => setIsbn(e.target.value)}
                    onKeyDown={(e) => {
                        if (e.key === "Enter") {
                            e.preventDefault();
                            void handleLookup();
                        }
                    }}
                    placeholder="Scan or enter ISBN-10 / ISBN-13…"
                    className="h-8 text-xs"
                />
                <Button type="button" size="sm" variant="secondary" disabled={loading} onClick={() => void handleLookup()} className="h-8 shrink-0 gap-1.5 text-xs">
                    {loading ? <Loader2 className="size-3.5 animate-spin" /> : <Sparkles className="size-3.5" />}
                    Autofill
                </Button>
            </div>
        </div>
    );
}
