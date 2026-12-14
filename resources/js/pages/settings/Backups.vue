<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import {
    CheckCircle2,
    DatabaseBackup,
    FileClock,
    Play,
    ShieldCheck,
    TriangleAlert,
    XCircle,
} from '@lucide/vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import {
    index as backupSettings,
    run as runBackup,
} from '@/routes/backup-settings';

type BackupRun = {
    id: number;
    status: 'running' | 'succeeded' | 'failed';
    trigger: string;
    actor: string | null;
    file_name: string | null;
    file_size: number | null;
    checksum: string | null;
    started_at: string;
    finished_at: string | null;
    duration_seconds: number | null;
    error_message: string | null;
};

const props = defineProps<{
    runs: {
        data: BackupRun[];
        current_page: number;
        last_page: number;
        from: number | null;
        to: number | null;
        total: number;
        links: Array<{ url: string | null; label: string; active: boolean }>;
    };
    status: {
        stale: boolean;
        stale_after_hours: number;
        latest_success_at: string | null;
        latest_success_file: string | null;
        latest_failure_at: string | null;
        latest_failure_message: string | null;
        retention_days: number;
        schedule: string;
        restore_command: string;
    };
}>();

const runForm = useForm({});
const backupError = computed(
    () => (runForm.errors as Record<string, string | undefined>).backup,
);
const dateTime = new Intl.DateTimeFormat('fa-IR', {
    year: 'numeric',
    month: 'short',
    day: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
    timeZone: 'Asia/Tehran',
});
const number = new Intl.NumberFormat('fa-IR');
const formatDateTime = (value: string | null) =>
    value ? dateTime.format(new Date(value)) : '—';
const formatSize = (bytes: number | null) => {
    if (bytes === null) {
        return '—';
    }

    if (bytes < 1024) {
        return `${number.format(bytes)} بایت`;
    }

    if (bytes < 1024 * 1024) {
        return `${number.format(Math.round(bytes / 1024))} کیلوبایت`;
    }

    return `${number.format(Math.round((bytes / 1024 / 1024) * 10) / 10)} مگابایت`;
};
const formatDuration = (seconds: number | null) =>
    seconds === null ? '—' : `${number.format(seconds)} ثانیه`;
const formatError = (message: string | null) => {
    if (!message) {
        return '';
    }

    return message
        .replace(
            'BACKUP_PASSPHRASE is required.',
            'رمز عبور پشتیبان (BACKUP_PASSPHRASE) تنظیم نشده است.',
        )
        .replace(
            'BACKUP_PASSPHRASE is required',
            'رمز عبور پشتیبان (BACKUP_PASSPHRASE) تنظیم نشده است',
        );
};
const statusLabel = (status: BackupRun['status']) =>
    status === 'succeeded'
        ? 'موفق'
        : status === 'failed'
          ? 'ناموفق'
          : 'در حال اجرا';
const statusClass = (status: BackupRun['status']) =>
    status === 'succeeded'
        ? 'bg-emerald-500/10 text-emerald-700'
        : status === 'failed'
          ? 'bg-red-500/10 text-red-700'
          : 'bg-amber-500/10 text-amber-700';
const triggerLabel = (trigger: string) =>
    trigger === 'manual'
        ? 'دستی'
        : trigger === 'scheduled'
          ? 'زمان‌بندی'
          : 'دستور';
const pageLabel = (label: string) =>
    /^\d+$/.test(label)
        ? new Intl.NumberFormat('fa-IR').format(Number(label))
        : '…';
const submit = () => {
    runForm.post(runBackup().url, { preserveScroll: true });
};

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'پشتیبان‌گیری', href: backupSettings() }],
    },
});
</script>

<template>
    <Head title="پشتیبان‌گیری" />

    <div class="space-y-6">
        <div
            class="flex flex-col justify-between gap-4 sm:flex-row sm:items-end"
        >
            <Heading
                variant="small"
                title="پشتیبان‌گیری و بازیابی"
                description="وضعیت پشتیبان‌های رمزگذاری‌شده، تاریخچهٔ اجرا و هشدارهای عملیاتی."
            />
            <form @submit.prevent="submit">
                <Button
                    type="submit"
                    class="rounded-xl"
                    :disabled="runForm.processing"
                >
                    <Play class="size-4" />
                    اجرای پشتیبان‌گیری دستی
                </Button>
            </form>
        </div>

        <InputError :message="backupError" />

        <section
            v-if="status.stale"
            class="flex items-start gap-3 rounded-2xl border border-amber-500/25 bg-amber-500/10 p-4 text-sm text-amber-900"
        >
            <TriangleAlert class="mt-0.5 size-5 shrink-0" />
            <div>
                <p class="font-black">هشدار: پشتیبان تازه وجود ندارد</p>
                <p class="mt-1 text-xs leading-6">
                    آخرین پشتیبان موفق باید کمتر از
                    {{ status.stale_after_hours }} ساعت پیش ثبت شده باشد. وضعیت
                    زمان‌بندی و فضای ذخیره‌سازی را بررسی کنید.
                </p>
            </div>
        </section>

        <section
            v-else-if="status.latest_failure_at"
            class="flex items-start gap-3 rounded-2xl border border-red-500/20 bg-red-500/5 p-4 text-sm text-red-900"
        >
            <XCircle class="mt-0.5 size-5 shrink-0" />
            <div>
                <p class="font-black">
                    آخرین تلاش پشتیبان‌گیری ناموفق بوده است
                </p>
                <p class="mt-1 text-xs leading-6">
                    {{
                        formatError(status.latest_failure_message) ||
                        'خطای نامشخص'
                    }}
                </p>
                <p class="mt-1 text-[10px]">
                    زمان: {{ formatDateTime(status.latest_failure_at) }}
                </p>
            </div>
        </section>

        <section class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
            <article class="rounded-2xl border bg-card p-4 shadow-sm">
                <div class="flex items-center gap-2 text-primary">
                    <ShieldCheck class="size-4" />
                    <span class="text-[10px] font-bold"
                        >آخرین پشتیبان موفق</span
                    >
                </div>
                <p class="mt-3 text-sm font-black">
                    {{ formatDateTime(status.latest_success_at) }}
                </p>
                <p
                    class="mt-1 font-mono text-[10px] break-all text-muted-foreground"
                >
                    {{ status.latest_success_file || '—' }}
                </p>
            </article>
            <article class="rounded-2xl border bg-card p-4 shadow-sm">
                <div class="flex items-center gap-2 text-primary">
                    <FileClock class="size-4" />
                    <span class="text-[10px] font-bold">زمان‌بندی خودکار</span>
                </div>
                <p class="mt-3 text-sm font-black">{{ status.schedule }}</p>
                <p class="mt-1 text-[10px] text-muted-foreground">
                    نگهداری {{ status.retention_days }} روز
                </p>
            </article>
            <article class="rounded-2xl border bg-card p-4 shadow-sm">
                <div class="flex items-center gap-2 text-primary">
                    <DatabaseBackup class="size-4" />
                    <span class="text-[10px] font-bold">نوع پشتیبان</span>
                </div>
                <p class="mt-3 text-sm font-black">رمزگذاری‌شده</p>
                <p class="mt-1 text-[10px] text-muted-foreground">
                    دیتابیس + فایل‌های برنامه
                </p>
            </article>
            <article class="rounded-2xl border bg-card p-4 shadow-sm">
                <div class="flex items-center gap-2 text-primary">
                    <CheckCircle2 class="size-4" />
                    <span class="text-[10px] font-bold">تعداد اجرا</span>
                </div>
                <p class="mt-3 text-sm font-black">
                    {{ number.format(runs.total) }}
                </p>
                <p class="mt-1 text-[10px] text-muted-foreground">
                    در تاریخچهٔ این فروشگاه
                </p>
            </article>
        </section>

        <section class="overflow-hidden rounded-2xl border bg-card">
            <div class="border-b bg-muted/25 px-5 py-3 text-sm font-bold">
                تاریخچهٔ پشتیبان‌گیری
            </div>
            <div v-if="runs.data.length" class="overflow-x-auto">
                <table class="w-full min-w-[980px] text-right text-sm">
                    <thead class="border-b text-[10px] text-muted-foreground">
                        <tr>
                            <th class="px-4 py-3">وضعیت</th>
                            <th class="px-4 py-3">شروع</th>
                            <th class="px-4 py-3">مدت</th>
                            <th class="px-4 py-3">نوع</th>
                            <th class="px-4 py-3">اجراکننده</th>
                            <th class="px-4 py-3">فایل</th>
                            <th class="px-4 py-3">حجم</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y">
                        <tr v-for="run in runs.data" :key="run.id">
                            <td class="px-4 py-3">
                                <span
                                    class="rounded-full px-2 py-1 text-[9px] font-bold"
                                    :class="statusClass(run.status)"
                                >
                                    {{ statusLabel(run.status) }}
                                </span>
                                <p
                                    v-if="run.error_message"
                                    class="mt-1 max-w-[220px] text-[9px] text-red-700"
                                >
                                    {{ formatError(run.error_message) }}
                                </p>
                            </td>
                            <td class="px-4 py-3 text-xs">
                                {{ formatDateTime(run.started_at) }}
                            </td>
                            <td class="px-4 py-3 text-xs tabular-nums">
                                {{ formatDuration(run.duration_seconds) }}
                            </td>
                            <td class="px-4 py-3 text-xs">
                                {{ triggerLabel(run.trigger) }}
                            </td>
                            <td class="px-4 py-3 text-xs">
                                {{ run.actor || 'سیستم' }}
                            </td>
                            <td class="px-4 py-3">
                                <span class="font-mono text-[10px] break-all">
                                    {{ run.file_name || '—' }}
                                </span>
                                <p
                                    v-if="run.checksum"
                                    class="mt-1 font-mono text-[8px] break-all text-muted-foreground"
                                >
                                    sha256: {{ run.checksum.slice(0, 16) }}…
                                </p>
                            </td>
                            <td class="px-4 py-3 text-xs tabular-nums">
                                {{ formatSize(run.file_size) }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <p v-else class="py-10 text-center text-sm text-muted-foreground">
                هنوز پشتیبانی ثبت نشده است.
            </p>
            <div
                v-if="runs.last_page > 1"
                class="flex flex-wrap items-center justify-between gap-2 border-t px-4 py-3 text-xs"
            >
                <span class="text-muted-foreground">
                    {{ runs.from ?? 0 }} تا {{ runs.to ?? 0 }} از
                    {{ number.format(runs.total) }}
                </span>
                <div class="flex flex-wrap gap-1">
                    <Link
                        v-for="link in runs.links"
                        :key="link.label"
                        :href="link.url || '#'"
                        preserve-scroll
                        class="rounded-lg border px-2.5 py-1.5"
                        :class="
                            link.active
                                ? 'bg-primary text-primary-foreground'
                                : link.url
                                  ? 'hover:bg-muted'
                                  : 'cursor-not-allowed text-muted-foreground'
                        "
                    >
                        {{ pageLabel(link.label) }}
                    </Link>
                </div>
            </div>
        </section>

        <section class="rounded-2xl border border-primary/15 bg-primary/5 p-5">
            <h2 class="flex items-center gap-2 text-sm font-black">
                <ShieldCheck class="size-4 text-primary" />
                بازیابی کنترل‌شده
            </h2>
            <p class="mt-2 text-xs leading-6 text-muted-foreground">
                بازیابی از پنل عمداً غیرفعال است. Restore فقط از خط فرمان و پس
                از تأیید و تهیهٔ پشتیبان جدید انجام می‌شود.
            </p>
            <code
                class="mt-3 block overflow-x-auto rounded-xl border bg-background px-3 py-2 font-mono text-[10px]"
                dir="ltr"
            >
                {{ status.restore_command }}
            </code>
        </section>
    </div>
</template>
