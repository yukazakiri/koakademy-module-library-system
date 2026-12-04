import AdminLayout from "@/components/administrators/admin-layout";
import { Button, buttonVariants } from "@/components/ui/button";
import { cn } from "@/lib/utils";
import type { User } from "@/types/user";
import { Head, Link } from "@inertiajs/react";
import { ArrowLeft, Printer } from "lucide-react";

interface CopyLabelItem {
    id: number;
    book_id: number;
    title: string;
    author?: string | null;
    accession_number: string;
    barcode: string;
    call_number?: string | null;
    shelf_location?: string | null;
}

interface Props {
    user: User;
    labels: CopyLabelItem[];
}

function SimpleBarcodeSvg({ value }: { value: string }) {
    const chars = value.split("");
    let x = 4;
    const bars: Array<{ x: number; w: number }> = [];

    for (let i = 0; i < chars.length; i++) {
        const code = chars[i].charCodeAt(0);
        for (let bit = 0; bit < 5; bit++) {
            const w = ((code >> bit) & 1) === 1 ? 2.2 : 1.1;
            if (bit % 2 === 0) {
                bars.push({ x, w });
            }
            x += w + 0.9;
        }
    }

    const totalWidth = Math.max(120, Math.ceil(x + 4));

    return (
        <svg
            viewBox={`0 0 ${totalWidth} 34`}
            className="h-9 w-full max-w-[180px]"
            role="img"
            aria-label={`Barcode ${value}`}
        >
            <rect x="0" y="0" width={totalWidth} height="34" fill="#ffffff" />
            {bars.map((bar, index) => (
                <rect key={index} x={bar.x} y="2" width={bar.w} height="30" fill="#111827" />
            ))}
        </svg>
    );
}

export default function AdministratorLibraryLabels({ user, labels }: Props) {
    return (
        <AdminLayout user={user} title="Printable Barcode & Spine Labels">
            <Head title="Administrators • Library Barcode & Spine Labels" />

            <div className="flex flex-col gap-5">
                <div className="flex flex-wrap items-center justify-between gap-3 print:hidden">
                    <Link
                        href="/administrators/library/tools"
                        className={cn(buttonVariants({ variant: "outline", size: "sm" }), "gap-1.5")}
                    >
                        <ArrowLeft className="size-4" />
                        Back to Cataloging Tools
                    </Link>
                    <Button type="button" size="sm" onClick={() => window.print()} className="gap-1.5">
                        <Printer className="size-4" />
                        Print {labels.length} Label(s)
                    </Button>
                </div>

                {labels.length === 0 ? (
                    <div className="text-muted-foreground rounded-xl border border-dashed py-12 text-center text-xs">
                        No tracked physical copies found to print labels for.
                    </div>
                ) : (
                    <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3 print:grid-cols-3 print:gap-2">
                        {labels.map((label) => (
                            <div
                                key={label.id}
                                className="flex break-inside-avoid items-stretch justify-between gap-2 rounded-lg border bg-white p-3 text-zinc-900 shadow-2xs print:rounded-none print:border-zinc-400 print:shadow-none"
                            >
                                {/* Spine Call Number Box */}
                                <div className="flex w-18 shrink-0 flex-col justify-between border-r border-dashed border-zinc-300 pr-2 text-center font-mono">
                                    <span className="text-[9px] font-bold tracking-wider text-zinc-500 uppercase">SPINE</span>
                                    <span className="text-[11px] font-bold leading-tight break-words">
                                        {label.call_number || "GEN"}
                                    </span>
                                    <span className="text-[9px] text-zinc-600">{label.accession_number}</span>
                                </div>

                                {/* Barcode + Metadata */}
                                <div className="flex min-w-0 flex-1 flex-col items-center justify-between gap-1 text-center">
                                    <p className="line-clamp-1 text-[11px] font-semibold">{label.title}</p>
                                    <SimpleBarcodeSvg value={label.barcode} />
                                    <div className="flex w-full items-center justify-between font-mono text-[10px] text-zinc-700">
                                        <span>{label.barcode}</span>
                                        {label.shelf_location && <span className="truncate">{label.shelf_location}</span>}
                                    </div>
                                </div>
                            </div>
                        ))}
                    </div>
                )}
            </div>
        </AdminLayout>
    );
}
