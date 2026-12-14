<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import {
    CheckCircle2,
    Download,
    ListChecks,
    RefreshCw,
    ShieldAlert,
    TriangleAlert,
    XCircle,
} from '@lucide/vue';
import { ref } from 'vue';
import Heading from '@/components/Heading.vue';
import JalaliDatePicker from '@/components/JalaliDatePicker.vue';
import { Button } from '@/components/ui/button';
import {
    exportMethod as exportCutover,
    index as cutoverReadiness,
} from '@/routes/cutover-readiness';

type Issue = {
    code: string;
    severity: 'blocker' | 'warning';
    category: string;
    entity_type: string;
    entity_id: number | null;
    reference: string;
    message: string;
    amount: string | null;
    resolution: string;
    details: Array<Record<string, unknown>>;
};

const props = defineProps<{
    report: {
        as_of: string;
        ready: boolean;
        issues: Issue[];
        counts: {
            issues: number;
            blockers: number;
            warnings: number;
            open_pos_sessions: number;
            missing_party_snapshots: number;
            unlinked_inventory_movements: number;
        };
        parity: {
            ok: number;
            warning: number;
            failed: number;
            healthy: boolean;
        };
    };
    filters: { as_of: string };
}>();

const asOf = ref(props.filters.as_of);
const number = new Intl.NumberFormat('fa-IR');
const date = new Intl.DateTimeFormat('fa-IR', {
    year: 'numeric',
    month: 'long',
    day: 'numeric',
    timeZone: 'UTC',
});
const formatDate = (value: string) =>
    date.format(new Date(`${value.slice(0, 10)}T12:00:00Z`));
const severityLabel = (severity: Issue['severity']) =>
    severity === 'blocker' ? 'مانع انتقال نهایی' : 'هشدار';
const severityClass = (severity: Issue['severity']) =>
    severity === 'blocker'
        ? 'bg-red-500/10 text-red-700'
        : 'bg-amber-500/10 text-amber-700';
const entityLabel = (issue: Issue) =>
    issue.entity_id === null
        ? issue.entity_type
        : `${issue.entity_type} #${issue.entity_id}`;
const detailText = (detail: Record<string, unknown>) =>
    Object.entries(detail)
        .map(([key, value]) => `${key}: ${String(value)}`)
        .join(' — ');
const refresh = () => {
    router.get(
        cutoverReadiness().url,
        { as_of: asOf.value },
        { preserveState: true, preserveScroll: true, replace: true },
    );
};
const exportUrl = () => exportCutover({ query: { as_of: asOf.value } }).url;

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'آمادگی انتقال نهایی' }],
    },
});
</script>

<template>
    <Head title="آمادگی انتقال نهایی" />

    <div class="space-y-6">
        <div
            class="flex flex-col justify-between gap-4 lg:flex-row lg:items-end"
        >
            <Heading
                variant="small"
                title="آمادگی انتقال نهایی و مهاجرت داده"
                description="این صفحه فقط می‌خواند و دقیقاً نشان می‌دهد کدام سند، شیفت یا سند حسابداری مانع انتقال نهایی داده است."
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
                <Button as-child variant="outline" class="h-10 rounded-xl">
                    <a
                        :href="exportUrl()"
                        target="_blank"
                        rel="noopener"
                        download
                    >
                        <Download class="size-4" /> دانلود JSON
                    </a>
                </Button>
            </div>
        </div>

        <section
            class="flex flex-col justify-between gap-4 rounded-3xl border p-5 shadow-sm sm:flex-row sm:items-center"
            :class="
                report.ready
                    ? 'border-emerald-500/20 bg-emerald-500/5'
                    : 'border-red-500/20 bg-red-500/5'
            "
        >
            <div class="flex items-start gap-3">
                <span
                    class="flex size-11 shrink-0 items-center justify-center rounded-2xl"
                    :class="
                        report.ready
                            ? 'bg-emerald-500/10 text-emerald-700'
                            : 'bg-red-500/10 text-red-700'
                    "
                >
                    <CheckCircle2 v-if="report.ready" class="size-6" />
                    <ShieldAlert v-else class="size-6" />
                </span>
                <div>
                    <h1 class="text-lg font-black">
                        {{
                            report.ready
                                ? 'داده‌ها آمادهٔ انتقال نهایی هستند'
                                : 'انتقال نهایی تا رفع مانع‌ها مجاز نیست'
                        }}
                    </h1>
                    <p class="mt-1 text-xs leading-6 text-muted-foreground">
                        تاریخ بررسی: {{ formatDate(report.as_of) }} — این بررسی
                        هیچ داده‌ای را تغییر نمی‌دهد.
                    </p>
                </div>
            </div>
            <div class="grid grid-cols-3 gap-2 text-center">
                <div class="rounded-xl border bg-card px-3 py-2">
                    <p class="text-[9px] text-muted-foreground">مانع</p>
                    <p class="text-lg font-black text-red-700">
                        {{ number.format(report.counts.blockers) }}
                    </p>
                </div>
                <div class="rounded-xl border bg-card px-3 py-2">
                    <p class="text-[9px] text-muted-foreground">هشدار</p>
                    <p class="text-lg font-black text-amber-700">
                        {{ number.format(report.counts.warnings) }}
                    </p>
                </div>
                <div class="rounded-xl border bg-card px-3 py-2">
                    <p class="text-[9px] text-muted-foreground">کل</p>
                    <p class="text-lg font-black">
                        {{ number.format(report.counts.issues) }}
                    </p>
                </div>
            </div>
        </section>

        <section class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
            <article class="rounded-2xl border bg-card p-4 shadow-sm">
                <p class="text-[10px] text-muted-foreground">شیفت باز صندوق</p>
                <p class="mt-2 text-xl font-black">
                    {{ number.format(report.counts.open_pos_sessions) }}
                </p>
            </article>
            <article class="rounded-2xl border bg-card p-4 shadow-sm">
                <p class="text-[10px] text-muted-foreground">
                    Party Snapshot ناقص
                </p>
                <p class="mt-2 text-xl font-black">
                    {{ number.format(report.counts.missing_party_snapshots) }}
                </p>
            </article>
            <article class="rounded-2xl border bg-card p-4 shadow-sm">
                <p class="text-[10px] text-muted-foreground">
                    حرکت انبار بدون منبع
                </p>
                <p class="mt-2 text-xl font-black">
                    {{
                        number.format(
                            report.counts.unlinked_inventory_movements,
                        )
                    }}
                </p>
            </article>
            <article class="rounded-2xl border bg-card p-4 shadow-sm">
                <p class="text-[10px] text-muted-foreground">تطبیق مالی</p>
                <p class="mt-2 text-sm font-black">
                    {{ number.format(report.parity.ok) }} سالم /
                    {{ number.format(report.parity.warning) }} هشدار /
                    {{ number.format(report.parity.failed) }} خطا
                </p>
            </article>
        </section>

        <section class="overflow-hidden rounded-2xl border bg-card">
            <div class="flex items-center gap-2 border-b bg-muted/25 px-5 py-3">
                <ListChecks class="size-4 text-primary" />
                <span class="text-sm font-bold">فهرست دقیق موارد</span>
            </div>
            <div v-if="report.issues.length" class="divide-y">
                <article
                    v-for="issue in report.issues"
                    :key="`${issue.code}-${issue.entity_type}-${issue.entity_id ?? issue.reference}`"
                    class="px-5 py-4"
                >
                    <div
                        class="flex flex-wrap items-start justify-between gap-3"
                    >
                        <div class="min-w-0">
                            <div class="flex flex-wrap items-center gap-2">
                                <span
                                    class="rounded-full px-2 py-1 text-[9px] font-bold"
                                    :class="severityClass(issue.severity)"
                                >
                                    {{ severityLabel(issue.severity) }}
                                </span>
                                <span
                                    class="font-mono text-[10px] text-muted-foreground"
                                >
                                    {{ issue.code }}
                                </span>
                                <span class="text-xs font-black">
                                    {{ issue.reference }}
                                </span>
                            </div>
                            <p class="mt-2 text-xs leading-6">
                                {{ issue.message }}
                            </p>
                            <p class="mt-1 text-[10px] text-muted-foreground">
                                موجودیت: {{ entityLabel(issue) }}
                                <span class="mx-2">|</span>
                                دسته: {{ issue.category }}
                            </p>
                        </div>
                        <div
                            v-if="issue.amount !== null"
                            class="rounded-xl bg-muted/30 px-3 py-2 text-xs font-black tabular-nums"
                        >
                            {{ issue.amount }}
                        </div>
                    </div>
                    <div
                        class="mt-2 rounded-xl border border-primary/10 bg-primary/5 px-3 py-2 text-[10px] leading-6"
                    >
                        <span class="font-bold">اقدام پیشنهادی: </span>
                        {{ issue.resolution }}
                    </div>
                    <div
                        v-if="issue.details.length"
                        class="mt-2 space-y-1 rounded-xl bg-muted/30 p-3 text-[10px] text-muted-foreground"
                    >
                        <p
                            v-for="(detail, index) in issue.details"
                            :key="index"
                        >
                            {{ detailText(detail) }}
                        </p>
                    </div>
                </article>
            </div>
            <div
                v-else
                class="flex flex-col items-center gap-2 py-12 text-center"
            >
                <CheckCircle2 class="size-8 text-emerald-600" />
                <p class="text-sm font-black">
                    هیچ مشکلی برای انتقال نهایی پیدا نشد.
                </p>
                <p class="text-xs text-muted-foreground">
                    Preflight بعد از هر تغییر داده دوباره اجرا می‌شود.
                </p>
            </div>
        </section>

        <section class="rounded-2xl border border-primary/15 bg-primary/5 p-5">
            <h2 class="flex items-center gap-2 text-sm font-black">
                <TriangleAlert class="size-4 text-primary" />
                اجرای Preflight از خط فرمان
            </h2>
            <code
                class="mt-3 block overflow-x-auto rounded-xl border bg-background px-3 py-2 font-mono text-[10px]"
                dir="ltr"
            >
                php artisan accounting:migration:preflight --as-of={{
                    report.as_of
                }}
                --json
            </code>
        </section>
    </div>
</template>
