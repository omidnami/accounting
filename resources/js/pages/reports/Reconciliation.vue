<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import {
    CheckCircle2,
    RefreshCw,
    ShieldCheck,
    TriangleAlert,
    XCircle,
} from '@lucide/vue';
import { ref } from 'vue';
import Heading from '@/components/Heading.vue';
import JalaliDatePicker from '@/components/JalaliDatePicker.vue';
import { Button } from '@/components/ui/button';
import { reconciliation as reconciliationReport } from '@/routes/reports';

type Check = {
    code: string;
    label: string;
    status: 'ok' | 'warning' | 'failed';
    difference: string;
    value: string;
    expected: string;
    details: Array<Record<string, unknown>>;
};

const props = defineProps<{
    report: {
        as_of: string;
        checks: Check[];
        summary: {
            ok: number;
            warning: number;
            failed: number;
            healthy: boolean;
        };
    };
    filters: { as_of: string };
}>();

const asOf = ref(props.filters.as_of);
const number = new Intl.NumberFormat('fa-IR', { maximumFractionDigits: 2 });
const formatAmount = (value: string) => number.format(Number(value));
const date = new Intl.DateTimeFormat('fa-IR', {
    year: 'numeric',
    month: 'long',
    day: 'numeric',
    timeZone: 'UTC',
});
const formatDate = (value: string) =>
    date.format(new Date(`${value.slice(0, 10)}T12:00:00Z`));
const statusLabel = (status: Check['status']) =>
    status === 'ok'
        ? 'سالم'
        : status === 'warning'
          ? 'نیازمند بررسی'
          : 'مغایرت';
const statusClass = (status: Check['status']) =>
    status === 'ok'
        ? 'bg-emerald-500/10 text-emerald-700'
        : status === 'warning'
          ? 'bg-amber-500/10 text-amber-700'
          : 'bg-red-500/10 text-red-700';
const detailText = (detail: Record<string, unknown>) =>
    Object.entries(detail)
        .map(([key, value]) => `${key}: ${String(value)}`)
        .join(' — ');
const submit = () => {
    router.get(
        reconciliationReport().url,
        { as_of: asOf.value },
        { preserveState: true, preserveScroll: true, replace: true },
    );
};

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'تطبیق مالی و عملیاتی' }],
    },
});
</script>

<template>
    <Head title="تطبیق مالی و عملیاتی" />

    <div class="space-y-6">
        <div
            class="flex flex-col justify-between gap-4 lg:flex-row lg:items-end"
        >
            <Heading
                variant="small"
                title="تطبیق مالی و عملیاتی"
                description="هم‌خوانی دفتر کل با موجودی، لایه‌های بهای تمام‌شده، کالای در راه، دریافتنی/پرداختنی، مالیات و خزانه."
            />
            <form
                class="flex flex-wrap items-end gap-2"
                @submit.prevent="submit"
            >
                <div class="grid gap-1">
                    <span
                        class="text-[10px] font-semibold text-muted-foreground"
                    >
                        تا تاریخ
                    </span>
                    <JalaliDatePicker v-model="asOf" />
                </div>
                <Button type="submit" class="h-10 rounded-xl">
                    <RefreshCw class="size-4" />
                    بررسی دوباره
                </Button>
            </form>
        </div>

        <section class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
            <article
                class="rounded-2xl border bg-card p-4 shadow-sm xl:col-span-2"
            >
                <div class="flex items-center gap-2 text-primary">
                    <ShieldCheck class="size-4" />
                    <span class="text-xs font-bold">وضعیت کلی</span>
                </div>
                <p
                    class="mt-3 text-lg font-black"
                    :class="
                        report.summary.healthy
                            ? 'text-emerald-700'
                            : 'text-red-700'
                    "
                >
                    {{
                        report.summary.healthy
                            ? 'همهٔ بررسی‌های مالی سالم است'
                            : 'مغایرت مالی نیازمند رسیدگی است'
                    }}
                </p>
                <p class="mt-1 text-[10px] text-muted-foreground">
                    تاریخ بررسی: {{ formatDate(report.as_of) }}
                </p>
            </article>
            <article class="rounded-2xl border bg-card p-4 shadow-sm">
                <div class="flex items-center gap-2 text-emerald-700">
                    <CheckCircle2 class="size-4" />
                    <span class="text-xs font-bold">سالم</span>
                </div>
                <p class="mt-3 text-2xl font-black">
                    {{ number.format(report.summary.ok) }}
                </p>
            </article>
            <article class="rounded-2xl border bg-card p-4 shadow-sm">
                <div class="flex items-center gap-2 text-amber-700">
                    <TriangleAlert class="size-4" />
                    <span class="text-xs font-bold">نیازمند بررسی</span>
                </div>
                <p class="mt-3 text-2xl font-black">
                    {{ number.format(report.summary.warning) }}
                </p>
            </article>
            <article class="rounded-2xl border bg-card p-4 shadow-sm">
                <div class="flex items-center gap-2 text-red-700">
                    <XCircle class="size-4" />
                    <span class="text-xs font-bold">مغایرت</span>
                </div>
                <p class="mt-3 text-2xl font-black">
                    {{ number.format(report.summary.failed) }}
                </p>
            </article>
        </section>

        <section class="overflow-hidden rounded-2xl border bg-card">
            <div class="border-b bg-muted/25 px-5 py-3 text-sm font-bold">
                نتیجهٔ بررسی‌ها
            </div>
            <div class="divide-y">
                <article
                    v-for="check in report.checks"
                    :key="check.code"
                    class="px-5 py-4"
                >
                    <div
                        class="flex flex-wrap items-start justify-between gap-3"
                    >
                        <div>
                            <div class="flex items-center gap-2">
                                <span
                                    class="rounded-full px-2 py-1 text-[9px] font-bold"
                                    :class="statusClass(check.status)"
                                >
                                    {{ statusLabel(check.status) }}
                                </span>
                                <h2 class="text-sm font-black">
                                    {{ check.label }}
                                </h2>
                            </div>
                            <p class="mt-2 text-[10px] text-muted-foreground">
                                مقدار: {{ formatAmount(check.value) }}
                                <span class="mx-2">|</span>
                                انتظار: {{ formatAmount(check.expected) }}
                                <span class="mx-2">|</span>
                                اختلاف: {{ formatAmount(check.difference) }}
                            </p>
                        </div>
                    </div>
                    <div
                        v-if="check.details.length"
                        class="mt-3 space-y-1 rounded-xl bg-muted/30 p-3 text-[10px] text-muted-foreground"
                    >
                        <p
                            v-for="(detail, index) in check.details"
                            :key="index"
                        >
                            {{ detailText(detail) }}
                        </p>
                    </div>
                </article>
            </div>
        </section>
    </div>
</template>
