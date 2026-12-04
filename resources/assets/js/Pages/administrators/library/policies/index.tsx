import AdminLayout from "@/components/administrators/admin-layout";
import { Badge } from "@/components/reui/badge";
import { Frame, FramePanel } from "@/components/reui/frame";
import { Button, buttonVariants } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from "@/components/ui/select";
import { Switch } from "@/components/ui/switch";
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from "@/components/ui/table";
import { cn } from "@/lib/utils";
import type { User } from "@/types/user";
import { Head, Link, router, useForm } from "@inertiajs/react";
import { ArrowLeft, Save, SlidersHorizontal, Trash2 } from "lucide-react";
import { useEffect, type FormEvent } from "react";
import { toast } from "sonner";

interface PolicyItem {
    id?: number;
    patron_group: string;
    patron_group_label?: string;
    material_type: string;
    max_active_loans: number;
    loan_days: number;
    max_renewals: number;
    renewal_days: number;
    grace_period_days: number;
    daily_fine_rate: number;
    max_fine_amount: number | null;
    lost_item_fee: number;
    block_on_overdue: boolean;
    max_unpaid_fines: number;
    is_active: boolean;
}

interface Props {
    user: User;
    policies: PolicyItem[];
    defaults: PolicyItem[];
    options: {
        patron_groups: { value: string; label: string }[];
        material_types: { value: string; label: string }[];
    };
    flash?: { type: string; message: string };
}

export default function LibraryCirculationPoliciesIndex({ user, policies, defaults, options, flash }: Props) {
    const form = useForm({
        patron_group: "student",
        material_type: "default",
        max_active_loans: "3",
        loan_days: "7",
        max_renewals: "1",
        renewal_days: "7",
        grace_period_days: "0",
        daily_fine_rate: "5.00",
        max_fine_amount: "500.00",
        lost_item_fee: "0.00",
        block_on_overdue: true,
        max_unpaid_fines: "100.00",
        is_active: true,
    });

    useEffect(() => {
        if (!flash?.message) return;
        if (flash.type === "success") toast.success(flash.message);
        else if (flash.type === "error") toast.error(flash.message);
        else toast.message(flash.message);
    }, [flash]);

    const handleSubmit = (event: FormEvent) => {
        event.preventDefault();
        form.post("/administrators/library/policies", { preserveScroll: true });
    };

    const handleDelete = (policyId: number) => {
        router.delete(`/administrators/library/policies/${policyId}`, { preserveScroll: true });
    };

    return (
        <AdminLayout user={user} title="Loan Policies">
            <Head title="Administrators • Library Loan Policies" />

            <div className="flex flex-col gap-6">
                <Frame variant="default" spacing="sm" className="border-border/80 bg-card/60 shadow-xs">
                    <FramePanel className="flex flex-col gap-4 p-5 sm:flex-row sm:items-center sm:justify-between">
                        <div className="space-y-1">
                            <div className="flex items-center gap-2">
                                <Badge variant="primary-light" radius="full" size="sm">
                                    <SlidersHorizontal className="mr-1 size-3" />
                                    Circulation Rules
                                </Badge>
                            </div>
                            <h1 className="text-foreground font-serif text-2xl font-semibold">Loan & Fine Policies</h1>
                            <p className="text-muted-foreground text-xs sm:text-sm">
                                Configure loan duration, active loan caps, renewal limits, grace periods, and overdue fine rates per patron group.
                            </p>
                        </div>
                        <Link
                            href="/administrators/library/circulation"
                            className={cn(buttonVariants({ variant: "outline", size: "sm" }), "gap-1.5 rounded-lg text-xs")}
                        >
                            <ArrowLeft className="size-3.5" />
                            Back to Circulation Desk
                        </Link>
                    </FramePanel>
                </Frame>

                <div className="grid gap-6 lg:grid-cols-[1.2fr_1.5fr]">
                    <Frame variant="default" spacing="sm" className="border-border/80 bg-card/70 shadow-xs">
                        <FramePanel className="p-5">
                            <h2 className="text-foreground mb-4 font-serif text-base font-semibold">Add or Update Policy Rule</h2>
                            <form onSubmit={handleSubmit} className="grid gap-4 sm:grid-cols-2">
                                <div className="space-y-1.5">
                                    <Label className="text-xs">Patron Group</Label>
                                    <Select value={form.data.patron_group} onValueChange={(v) => form.setData("patron_group", v)}>
                                        <SelectTrigger>
                                            <SelectValue />
                                        </SelectTrigger>
                                        <SelectContent>
                                            {options.patron_groups.map((g) => (
                                                <SelectItem key={g.value} value={g.value}>
                                                    {g.label}
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                </div>
                                <div className="space-y-1.5">
                                    <Label className="text-xs">Material Type</Label>
                                    <Select value={form.data.material_type} onValueChange={(v) => form.setData("material_type", v)}>
                                        <SelectTrigger>
                                            <SelectValue />
                                        </SelectTrigger>
                                        <SelectContent>
                                            {options.material_types.map((m) => (
                                                <SelectItem key={m.value} value={m.value}>
                                                    {m.label}
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                </div>
                                <div className="space-y-1.5">
                                    <Label className="text-xs">Max Active Loans</Label>
                                    <Input
                                        type="number"
                                        min={1}
                                        value={form.data.max_active_loans}
                                        onChange={(e) => form.setData("max_active_loans", e.target.value)}
                                    />
                                </div>
                                <div className="space-y-1.5">
                                    <Label className="text-xs">Loan Duration (Days)</Label>
                                    <Input
                                        type="number"
                                        min={1}
                                        value={form.data.loan_days}
                                        onChange={(e) => form.setData("loan_days", e.target.value)}
                                    />
                                </div>
                                <div className="space-y-1.5">
                                    <Label className="text-xs">Max Renewals</Label>
                                    <Input
                                        type="number"
                                        min={0}
                                        value={form.data.max_renewals}
                                        onChange={(e) => form.setData("max_renewals", e.target.value)}
                                    />
                                </div>
                                <div className="space-y-1.5">
                                    <Label className="text-xs">Renewal Extension (Days)</Label>
                                    <Input
                                        type="number"
                                        min={1}
                                        value={form.data.renewal_days}
                                        onChange={(e) => form.setData("renewal_days", e.target.value)}
                                    />
                                </div>
                                <div className="space-y-1.5">
                                    <Label className="text-xs">Grace Period (Days)</Label>
                                    <Input
                                        type="number"
                                        min={0}
                                        value={form.data.grace_period_days}
                                        onChange={(e) => form.setData("grace_period_days", e.target.value)}
                                    />
                                </div>
                                <div className="space-y-1.5">
                                    <Label className="text-xs">Daily Fine Rate</Label>
                                    <Input
                                        type="number"
                                        step="0.01"
                                        min={0}
                                        value={form.data.daily_fine_rate}
                                        onChange={(e) => form.setData("daily_fine_rate", e.target.value)}
                                    />
                                </div>
                                <div className="space-y-1.5">
                                    <Label className="text-xs">Max Fine Cap</Label>
                                    <Input
                                        type="number"
                                        step="0.01"
                                        min={0}
                                        value={form.data.max_fine_amount}
                                        onChange={(e) => form.setData("max_fine_amount", e.target.value)}
                                    />
                                </div>
                                <div className="space-y-1.5">
                                    <Label className="text-xs">Max Unpaid Fine Threshold</Label>
                                    <Input
                                        type="number"
                                        step="0.01"
                                        min={0}
                                        value={form.data.max_unpaid_fines}
                                        onChange={(e) => form.setData("max_unpaid_fines", e.target.value)}
                                    />
                                </div>
                                <div className="flex items-center justify-between rounded-lg border p-3 sm:col-span-2">
                                    <div className="space-y-0.5">
                                        <Label className="text-xs font-semibold">Block checkout when overdue</Label>
                                        <p className="text-muted-foreground text-[11px]">Prevent new checkouts if patron has overdue items.</p>
                                    </div>
                                    <Switch
                                        checked={form.data.block_on_overdue}
                                        onCheckedChange={(v) => form.setData("block_on_overdue", v)}
                                    />
                                </div>
                                <div className="sm:col-span-2">
                                    <Button type="submit" disabled={form.processing} className="w-full gap-2">
                                        <Save className="size-4" />
                                        Save Policy Rule
                                    </Button>
                                </div>
                            </form>
                        </FramePanel>
                    </Frame>

                    <Frame variant="default" spacing="sm" className="border-border/80 bg-card/70 shadow-xs">
                        <FramePanel className="space-y-4 p-5">
                            <div>
                                <h2 className="text-foreground font-serif text-base font-semibold">Active Custom Policies ({policies.length})</h2>
                                <p className="text-muted-foreground text-xs">
                                    Custom rules override built-in patron group defaults shown below.
                                </p>
                            </div>
                            <Table>
                                <TableHeader>
                                    <TableRow>
                                        <TableHead>Group / Material</TableHead>
                                        <TableHead>Loans</TableHead>
                                        <TableHead>Duration</TableHead>
                                        <TableHead>Fine / Day</TableHead>
                                        <TableHead className="text-right">Action</TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {policies.length === 0 ? (
                                        <TableRow>
                                            <TableCell colSpan={5} className="text-muted-foreground h-20 text-center text-xs">
                                                No custom overrides configured; built-in role defaults are active.
                                            </TableCell>
                                        </TableRow>
                                    ) : (
                                        policies.map((p) => (
                                            <TableRow key={p.id}>
                                                <TableCell className="text-xs">
                                                    <p className="font-semibold">{p.patron_group_label ?? p.patron_group}</p>
                                                    <p className="text-muted-foreground text-[11px] capitalize">{p.material_type}</p>
                                                </TableCell>
                                                <TableCell className="text-xs tabular-nums">{p.max_active_loans}</TableCell>
                                                <TableCell className="text-xs tabular-nums">
                                                    {p.loan_days}d (x{p.max_renewals})
                                                </TableCell>
                                                <TableCell className="text-xs tabular-nums">
                                                    {p.daily_fine_rate.toFixed(2)} (grace {p.grace_period_days}d)
                                                </TableCell>
                                                <TableCell className="text-right">
                                                    {p.id && (
                                                        <Button
                                                            type="button"
                                                            size="icon-sm"
                                                            variant="ghost"
                                                            className="text-destructive"
                                                            onClick={() => handleDelete(p.id!)}
                                                        >
                                                            <Trash2 className="size-3.5" />
                                                        </Button>
                                                    )}
                                                </TableCell>
                                            </TableRow>
                                        ))
                                    )}
                                </TableBody>
                            </Table>

                            <div className="border-t pt-4">
                                <p className="text-muted-foreground mb-2 text-xs font-semibold tracking-wider uppercase">Built-In Role Defaults</p>
                                <div className="grid gap-2 sm:grid-cols-2">
                                    {defaults.map((d) => (
                                        <div key={d.patron_group} className="border-border/60 bg-background/60 rounded-lg border p-2.5 text-xs">
                                            <p className="font-semibold capitalize">{d.patron_group.replace("_", " ")}</p>
                                            <p className="text-muted-foreground text-[11px] tabular-nums">
                                                Max {d.max_active_loans} loans · {d.loan_days}d · {d.max_renewals} renewal(s) · {d.daily_fine_rate.toFixed(2)}/day
                                            </p>
                                        </div>
                                    ))}
                                </div>
                            </div>
                        </FramePanel>
                    </Frame>
                </div>
            </div>
        </AdminLayout>
    );
}
