<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import {
    ArrowLeftRight,
    CheckCircle2,
    RefreshCw,
    TriangleAlert,
} from '@lucide/vue';
import { ref } from 'vue';
import Heading from '@/components/Heading.vue';
import JalaliDatePicker from '@/components/JalaliDatePicker.vue';
import { Button } from '@/components/ui/button';
import { goodsInTransit as goodsInTransitReport } from '@/routes/reports';

type Transfer = {
    id: number;
    transfer_number: string;
    status: string;
    transfer_date: string;
    age_days: number;
    source_branch: string;
    destination_branch: string;
    source_warehouse: string;
    destination_warehouse: string;
    remaining_quantity: string;
    remaining_cost: string;
};

const props = defineProps<{
    report: {
        as_of: string;
        account: { id: number; code: string };
        summary: {
            gl_balance: string;
            open_cost: string;
            difference: string;
            open_transfer_count: number;
            oldest_days: number;
            reconciled: boolean;
        };
        branches: Array<{
            source_branch_id: number | null;
            source_branch: string;
            gl_balance: string;
            open_cost: string;
            difference: string;
            open_transfer_count: number;
            oldest_days: number;
            transfers: Transfer[];
        }>;
    };
    filters: { as_of: string };
}>();

const asOf = ref(props.filters.as_of);
const number = new Intl.NumberFormat('fa-IR', { maximumFractionDigits: 2 });
const quantity = new Intl.NumberFormat('fa-IR', { maximumFractionDigits: 3 });
const money = (value: string) => number.format(Number(value));
const date = new Intl.DateTimeFormat('fa-IR', {
    year: 'numeric',
    month: 'short',
    day: 'numeric',
    timeZone: 'UTC',
});
const formatDate = (value: string) =>
    date.format(new Date(`${value.slice(0, 10)}T12:00:00Z`));
const refresh = () => {
    router.get(
        goodsInTransitReport().url,
        { as_of: asOf.value },
        { preserveState: true, preserveScroll: true, replace: true },
    );
};
const statusLabel = (status: string) =>
    status === 'partially_received' ? 'دریافت جزئی' : 'در راه';

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'کالای در راه بین شعب' }],
    },
});
</script>

<template>
    <Head title="کالای در راه بین شعب" />

    <div class="space-y-6">
        <div
            class="flex flex-col justify-between gap-4 lg:flex-row lg:items-end"
        >
            <Heading
                variant="small"
                title="گزارش کالای در راه بین شعب"
                description="ماندهٔ حساب ۱۱۰۹ بر اساس Dimension شعبهٔ مبدأ، همراه با انتقال‌های باز، سن و باقی‌ماندهٔ هر خط."
            />
            <div class="flex flex-wrap items-end gap-2">
                <div class="grid gap-1">
                    <span
                        class="text-[10px] font-semibold text-muted-foreground"
                    >
                        تا تاریخ
                    </span>
                    <JalaliDatePicker v-model="asOf" />
                </div>
                <Button class="h-10 rounded-xl" @click="refresh">
                    <RefreshCw class="size-4" /> بررسی دوباره
                </Button>
            </div>
        </div>

        <section class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
            <article class="rounded-2xl border bg-card p-4 shadow-sm">
                <p class="text-[10px] text-muted-foreground">
                    ماندهٔ GL حساب ۱۱۰۹
                </p>
                <p class="mt-2 text-lg font-black tabular-nums">
                    {{ money(report.summary.gl_balance) }}
                </p>
            </article>
            <article class="rounded-2xl border bg-card p-4 shadow-sm">
                <p class="text-[10px] text-muted-foreground">
                    بهای انتقال‌های باز
                </p>
                <p class="mt-2 text-lg font-black tabular-nums">
                    {{ money(report.summary.open_cost) }}
                </p>
            </article>
            <article class="rounded-2xl border bg-card p-4 shadow-sm">
                <p class="text-[10px] text-muted-foreground">اختلاف</p>
                <p
                    class="mt-2 text-lg font-black tabular-nums"
                    :class="
                        report.summary.reconciled
                            ? 'text-emerald-700'
                            : 'text-red-700'
                    "
                >
                    {{ money(report.summary.difference) }}
                </p>
            </article>
            <article class="rounded-2xl border bg-card p-4 shadow-sm">
                <p class="text-[10px] text-muted-foreground">
                    انتقال باز / قدیمی‌ترین سن
                </p>
                <p class="mt-2 text-sm font-black">
                    {{ number.format(report.summary.open_transfer_count) }}
                    انتقال / {{ number.format(report.summary.oldest_days) }} روز
                </p>
            </article>
        </section>

        <section
            class="flex items-center gap-3 rounded-2xl border p-4 text-sm"
            :class="
                report.summary.reconciled
                    ? 'border-emerald-500/20 bg-emerald-500/5 text-emerald-900'
                    : 'border-red-500/20 bg-red-500/5 text-red-900'
            "
        >
            <CheckCircle2
                v-if="report.summary.reconciled"
                class="size-5 shrink-0"
            />
            <TriangleAlert v-else class="size-5 shrink-0" />
            <div>
                <p class="font-black">
                    {{
                        report.summary.reconciled
                            ? 'ماندهٔ ۱۱۰۹ با انتقال‌های باز هم‌خوان است'
                            : 'ماندهٔ ۱۱۰۹ با انتقال‌های باز اختلاف دارد'
                    }}
                </p>
                <p class="mt-1 text-[10px] leading-6 text-muted-foreground">
                    بررسی بر اساس Dimension شعبهٔ مبدأ انجام می‌شود؛ ردیف دریافت
                    ممکن است روی سند شعبهٔ مقصد باشد.
                </p>
            </div>
        </section>

        <section class="space-y-4">
            <article
                v-for="branch in report.branches"
                :key="branch.source_branch_id ?? 'unassigned'"
                class="overflow-hidden rounded-2xl border bg-card"
            >
                <div
                    class="flex flex-wrap items-center justify-between gap-3 border-b bg-muted/25 px-5 py-3"
                >
                    <div class="flex items-center gap-2">
                        <ArrowLeftRight class="size-4 text-primary" />
                        <span class="text-sm font-black">{{
                            branch.source_branch
                        }}</span>
                        <span class="text-[10px] text-muted-foreground">
                            {{ number.format(branch.open_transfer_count) }}
                            انتقال باز
                        </span>
                    </div>
                    <div class="flex flex-wrap gap-4 text-[10px]">
                        <span
                            >GL:
                            <b class="tabular-nums">{{
                                money(branch.gl_balance)
                            }}</b></span
                        >
                        <span
                            >باز:
                            <b class="tabular-nums">{{
                                money(branch.open_cost)
                            }}</b></span
                        >
                        <span
                            :class="
                                Number(branch.difference) === 0
                                    ? 'text-emerald-700'
                                    : 'text-red-700'
                            "
                        >
                            اختلاف:
                            <b class="tabular-nums">{{
                                money(branch.difference)
                            }}</b>
                        </span>
                    </div>
                </div>
                <div v-if="branch.transfers.length" class="overflow-x-auto">
                    <table class="w-full min-w-[980px] text-right text-xs">
                        <thead
                            class="border-b text-[10px] text-muted-foreground"
                        >
                            <tr>
                                <th class="px-4 py-2.5">انتقال</th>
                                <th class="px-4 py-2.5">وضعیت</th>
                                <th class="px-4 py-2.5">مسیر</th>
                                <th class="px-4 py-2.5">تاریخ</th>
                                <th class="px-4 py-2.5">سن</th>
                                <th class="px-4 py-2.5">باقی‌مانده</th>
                                <th class="px-4 py-2.5">بهای باقی‌مانده</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y">
                            <tr
                                v-for="transfer in branch.transfers"
                                :key="transfer.id"
                            >
                                <td class="px-4 py-3 font-mono text-[10px]">
                                    {{ transfer.transfer_number }}
                                </td>
                                <td class="px-4 py-3">
                                    {{ statusLabel(transfer.status) }}
                                </td>
                                <td class="px-4 py-3">
                                    {{ transfer.source_warehouse }}
                                    <span class="mx-1 text-muted-foreground"
                                        >←</span
                                    >
                                    {{ transfer.destination_warehouse }}
                                    <p
                                        class="mt-1 text-[9px] text-muted-foreground"
                                    >
                                        {{ transfer.source_branch }} ←
                                        {{ transfer.destination_branch }}
                                    </p>
                                </td>
                                <td class="px-4 py-3">
                                    {{ formatDate(transfer.transfer_date) }}
                                </td>
                                <td class="px-4 py-3 font-bold">
                                    {{ number.format(transfer.age_days) }} روز
                                </td>
                                <td class="px-4 py-3 tabular-nums">
                                    {{
                                        quantity.format(
                                            Number(transfer.remaining_quantity),
                                        )
                                    }}
                                </td>
                                <td class="px-4 py-3 font-bold tabular-nums">
                                    {{ money(transfer.remaining_cost) }}
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <p
                    v-else
                    class="py-6 text-center text-xs text-muted-foreground"
                >
                    انتقال باز برای این شعبه وجود ندارد.
                </p>
            </article>
        </section>
    </div>
</template>
