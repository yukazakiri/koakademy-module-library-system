import { Badge } from "@/components/reui/badge";
import { Frame, FramePanel } from "@/components/reui/frame";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "@/components/ui/select";
import { Textarea } from "@/components/ui/textarea";
import type { User } from "@/types/user";
import { Head, Link, useForm } from "@inertiajs/react";
import { ArrowLeft, FileText, Upload } from "lucide-react";
import { useEffect, type FormEvent } from "react";
import { toast } from "sonner";
import { LibraryShell } from "../components/library-shell";

interface MySubmission {
    id: number;
    title: string;
    type: string;
    publication_year?: number | null;
    course?: string | null;
    advisor_name?: string | null;
    status: string;
    review_status: string;
    review_notes?: string | null;
    is_public: boolean;
    submitted_at?: string | null;
    reviewed_at?: string | null;
    has_document: boolean;
}

interface Props {
    auth?: { user?: User | null };
    submissions: MySubmission[];
    courses: Array<{ id: number; label: string }>;
    flash?: { type: "success" | "error"; message: string } | null;
}

const reviewBadge = (status: string) => {
    switch (status) {
        case "approved":
            return "success-light" as const;
        case "pending_review":
            return "warning-light" as const;
        case "revision_requested":
            return "info-light" as const;
        case "rejected":
            return "destructive-light" as const;
        default:
            return "invert-light" as const;
    }
};

export default function LibraryResearchSubmit({ auth, submissions, courses, flash }: Props) {
    const user = auth?.user ?? null;

    const form = useForm<{
        title: string;
        type: string;
        course_id: string;
        advisor_name: string;
        contributors: string;
        publication_year: number;
        abstract: string;
        keywords: string;
        document_upload: File | null;
    }>({
        title: "",
        type: "thesis",
        course_id: "",
        advisor_name: "",
        contributors: user?.name ?? "",
        publication_year: new Date().getFullYear(),
        abstract: "",
        keywords: "",
        document_upload: null,
    });

    useEffect(() => {
        if (flash?.message) {
            if (flash.type === "error") toast.error(flash.message);
            else toast.success(flash.message);
        }
    }, [flash]);

    const handleSubmit = (event: FormEvent) => {
        event.preventDefault();
        form.post("/library/research/submit", {
            forceFormData: true,
            onSuccess: () => {
                form.reset("title", "abstract", "keywords", "document_upload");
            },
        });
    };

    return (
        <LibraryShell user={user}>
            <Head title="Submit Research Paper • KoAkademy Library" />

            <div className="flex flex-col gap-6">
                <div className="space-y-1.5">
                    <Link
                        href="/library/research"
                        className="text-muted-foreground hover:text-foreground inline-flex items-center gap-1.5 text-xs font-medium"
                    >
                        <ArrowLeft className="size-3.5" />
                        Back to Research Repository
                    </Link>
                    <h1 className="text-foreground font-serif text-2xl font-semibold tracking-tight">
                        Submit Thesis, Capstone, or Research Paper
                    </h1>
                    <p className="text-muted-foreground text-xs sm:text-sm">
                        Uploaded manuscripts remain private until reviewed and approved by a faculty advisor or campus librarian.
                    </p>
                </div>

                <div className="grid gap-6 lg:grid-cols-12">
                    <Frame variant="default" spacing="sm" className="border-border/80 bg-card/70 shadow-xs lg:col-span-7">
                        <FramePanel className="p-5 sm:p-6">
                            <form onSubmit={handleSubmit} className="space-y-4">
                                <div className="space-y-1.5">
                                    <Label htmlFor="title">Manuscript Title</Label>
                                    <Input
                                        id="title"
                                        value={form.data.title}
                                        onChange={(e) => form.setData("title", e.target.value)}
                                        placeholder="Enter the complete research title..."
                                        required
                                    />
                                    {form.errors.title && <p className="text-destructive text-xs">{form.errors.title}</p>}
                                </div>

                                <div className="grid gap-4 sm:grid-cols-3">
                                    <div className="space-y-1.5">
                                        <Label>Type</Label>
                                        <Select value={form.data.type} onValueChange={(v) => form.setData("type", v)}>
                                            <SelectTrigger>
                                                <SelectValue />
                                            </SelectTrigger>
                                            <SelectContent>
                                                <SelectItem value="thesis">Thesis</SelectItem>
                                                <SelectItem value="capstone">Capstone</SelectItem>
                                                <SelectItem value="research">Research</SelectItem>
                                            </SelectContent>
                                        </Select>
                                    </div>
                                    <div className="space-y-1.5">
                                        <Label htmlFor="publication_year">Year</Label>
                                        <Input
                                            id="publication_year"
                                            type="number"
                                            value={form.data.publication_year}
                                            onChange={(e) => form.setData("publication_year", Number(e.target.value))}
                                            required
                                        />
                                    </div>
                                    <div className="space-y-1.5">
                                        <Label>Program / Course</Label>
                                        <Select
                                            value={form.data.course_id || "none"}
                                            onValueChange={(v) => form.setData("course_id", v === "none" ? "" : v)}
                                        >
                                            <SelectTrigger>
                                                <SelectValue placeholder="Optional" />
                                            </SelectTrigger>
                                            <SelectContent>
                                                <SelectItem value="none">Unspecified</SelectItem>
                                                {courses.map((c) => (
                                                    <SelectItem key={c.id} value={String(c.id)}>
                                                        {c.label}
                                                    </SelectItem>
                                                ))}
                                            </SelectContent>
                                        </Select>
                                    </div>
                                </div>

                                <div className="grid gap-4 sm:grid-cols-2">
                                    <div className="space-y-1.5">
                                        <Label htmlFor="advisor_name">Advisor Name</Label>
                                        <Input
                                            id="advisor_name"
                                            value={form.data.advisor_name}
                                            onChange={(e) => form.setData("advisor_name", e.target.value)}
                                            placeholder="e.g., Dr. Elena Santos"
                                            required
                                        />
                                        {form.errors.advisor_name && <p className="text-destructive text-xs">{form.errors.advisor_name}</p>}
                                    </div>
                                    <div className="space-y-1.5">
                                        <Label htmlFor="contributors">Author(s) / Group Members</Label>
                                        <Input
                                            id="contributors"
                                            value={form.data.contributors}
                                            onChange={(e) => form.setData("contributors", e.target.value)}
                                            placeholder="Comma-separated names"
                                        />
                                    </div>
                                </div>

                                <div className="space-y-1.5">
                                    <Label htmlFor="abstract">Abstract</Label>
                                    <Textarea
                                        id="abstract"
                                        rows={5}
                                        value={form.data.abstract}
                                        onChange={(e) => form.setData("abstract", e.target.value)}
                                        placeholder="Summarize the research problem, methodology, and findings..."
                                        required
                                    />
                                    {form.errors.abstract && <p className="text-destructive text-xs">{form.errors.abstract}</p>}
                                </div>

                                <div className="space-y-1.5">
                                    <Label htmlFor="keywords">Keywords</Label>
                                    <Input
                                        id="keywords"
                                        value={form.data.keywords}
                                        onChange={(e) => form.setData("keywords", e.target.value)}
                                        placeholder="e.g., machine learning, education, Philippines"
                                    />
                                </div>

                                <div className="space-y-1.5">
                                    <Label htmlFor="document_upload">Manuscript PDF (Max 50 MB)</Label>
                                    <Input
                                        id="document_upload"
                                        type="file"
                                        accept="application/pdf,.pdf"
                                        onChange={(e) => form.setData("document_upload", e.target.files?.[0] ?? null)}
                                        required
                                    />
                                    {form.errors.document_upload && (
                                        <p className="text-destructive text-xs">{form.errors.document_upload}</p>
                                    )}
                                </div>

                                <Button type="submit" disabled={form.processing} className="gap-1.5">
                                    <Upload className="size-4" />
                                    {form.processing ? "Uploading…" : "Submit for Review"}
                                </Button>
                            </form>
                        </FramePanel>
                    </Frame>

                    <Frame variant="default" spacing="sm" className="border-border/80 bg-card/70 shadow-xs lg:col-span-5">
                        <FramePanel className="space-y-3 p-5">
                            <h2 className="text-foreground font-serif text-base font-semibold">
                                My Submissions ({submissions.length})
                            </h2>
                            {submissions.length === 0 ? (
                                <p className="text-muted-foreground rounded-xl border border-dashed py-8 text-center text-xs">
                                    You haven&apos;t submitted any research manuscripts yet.
                                </p>
                            ) : (
                                <div className="space-y-3">
                                    {submissions.map((sub) => (
                                        <div key={sub.id} className="border-border/70 bg-background/80 space-y-2 rounded-xl border p-3.5 text-xs">
                                            <div className="flex items-start justify-between gap-2">
                                                <Link
                                                    href={`/library/research/${sub.id}`}
                                                    className="text-foreground hover:text-primary font-semibold leading-snug"
                                                >
                                                    {sub.title}
                                                </Link>
                                                <Badge variant={reviewBadge(sub.review_status)} size="xs" radius="full" className="shrink-0 capitalize">
                                                    {sub.review_status.replace("_", " ")}
                                                </Badge>
                                            </div>
                                            <p className="text-muted-foreground text-[11px] capitalize">
                                                {sub.type} · {sub.publication_year ?? "—"} · Advisor: {sub.advisor_name ?? "—"}
                                            </p>
                                            {sub.review_notes && (
                                                <div className="rounded-lg bg-amber-500/10 p-2 text-[11px] text-amber-900 dark:text-amber-200">
                                                    <strong>Feedback:</strong> {sub.review_notes}
                                                </div>
                                            )}
                                            {sub.has_document && (
                                                <a
                                                    href={`/library/research/${sub.id}/document`}
                                                    target="_blank"
                                                    rel="noreferrer"
                                                    className="text-primary inline-flex items-center gap-1 text-[11px] font-medium hover:underline"
                                                >
                                                    <FileText className="size-3" />
                                                    View Uploaded PDF
                                                </a>
                                            )}
                                        </div>
                                    ))}
                                </div>
                            )}
                        </FramePanel>
                    </Frame>
                </div>
            </div>
        </LibraryShell>
    );
}
