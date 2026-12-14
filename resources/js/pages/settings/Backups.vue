<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import {
    CheckCircle2,
    DatabaseBackup,
    Download,
    FileClock,
    Play,
    RotateCcw,
    ShieldAlert,
    ShieldCheck,
    TriangleAlert,
    Upload,
    XCircle,
} from '@lucide/vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import {
    download as downloadBackup,
    index as backupSettings,
    restore as restoreBackup,
    restoreUpload as restoreBackupUpload,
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
        passphrase_configured: boolean;
    };
}>();

const runForm = useForm({});
const restoreForm = useForm({
    file_name: '',
    confirm: false,
});
const uploadForm = useForm<{ backup_file: File | null; confirm: boolean }>({
    backup_file: null,
    confirm: false,
});
const backupError = computed(
    () => (runForm.errors as Record<string, string | undefined>).backup,
);
const restoreError = computed(
    () =>
        (restoreForm.errors as Record<string, string | undefined>).restore ??
        (uploadForm.errors as Record<string, string | undefined>).restore,
);
const uploadFileError = computed(
    () => (uploadForm.errors as Record<string, string | undefined>).backup_file,
);
const downloadHref = (file: string) => downloadBackup(file).url;
const restoreExisting = (file: string) => {
    if (
        !window.confirm(
            'کل دیتابیس و فایل‌های برنامه با این پشتیبان جایگزین می‌شوند. ادامه می‌دهید؟',
        )
    ) {
        return;
    }

    restoreForm.file_name = file;
    restoreForm.confirm = true;
    restoreForm.post(restoreBackup().url, { preserveScroll: true });
};
const selectUpload = (event: Event) => {
    const input = event.target as HTMLInputElement;
    uploadForm.backup_file = input.files?.[0] ?? null;
};
const submitUpload = () => {
    if (
        !window.confirm(
            'کل دیتابیس و فایل‌های برنامه با فایل آپلودشده جایگزین می‌شوند. ادامه می‌دهید؟',
        )
    ) {
        return;
    }

    uploadForm.post(restoreBackupUpload().url, {
        forceFormData: true,
        preserveScroll: true,
    });
};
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
            v-if="!status.passphrase_configured"
            class="flex items-start gap-3 rounded-2xl border border-red-500/20 bg-red-500/5 p-4 text-sm text-red-900"
        >
            <ShieldAlert class="mt-0.5 size-5 shrink-0" />
            <div>
                <p class="font-black">رمزگذاری پشتیبان تنظیم نشده است</p>
                <p class="mt-1 text-xs leading-6">
                    برای اجرای پشتیبان‌گیری و بازگردانی، مقدار
                    <code class="font-mono">BACKUP_PASSPHRASE</code> باید در
                    تنظیمات محیط سرور تعیین شود.
                </p>
            </div>
        </section>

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
                            <th class="px-5 py-3">عملیات</th>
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
                            <td class="px-5 py-3">
                                <div
                                    v-if="
                                        run.status === 'succeeded' &&
                                        run.file_name
                                    "
                                    class="flex flex-wrap gap-1"
                                >
                                    <Button
                                        as-child
                                        variant="ghost"
                                        size="sm"
                                        class="h-8 rounded-lg text-primary"
                                    >
                                        <a :href="downloadHref(run.file_name)">
                                            <Download class="size-3.5" />
                                            دانلود
                                        </a>
                                    </Button>
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        size="sm"
                                        class="h-8 rounded-lg text-amber-700"
                                        :disabled="restoreForm.processing"
                                        @click="restoreExisting(run.file_name)"
                                    >
                                        <RotateCcw class="size-3.5" />
                                        بازگردانی
                                    </Button>
                                </div>
                                <span
                                    v-else
                                    class="text-xs text-muted-foreground"
                                    >—</span
                                >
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

        <section
            class="rounded-2xl border border-amber-500/20 bg-amber-500/5 p-5"
        >
            <h2
                class="flex items-center gap-2 text-sm font-black text-amber-900"
            >
                <Upload class="size-4" />
                بازگردانی از فایل دانلودشده
            </h2>
            <p class="mt-2 text-xs leading-6 text-muted-foreground">
                فایل <code class="font-mono">.bak.enc</code> را انتخاب کنید. کل
                دیتابیس و فایل‌های برنامه با این پشتیبان جایگزین می‌شوند و پس از
                بازگردانی باید دوباره وارد شوید.
            </p>
            <form class="mt-4 space-y-3" @submit.prevent="submitUpload">
                <input
                    type="file"
                    accept=".enc,.bak.enc"
                    class="block w-full cursor-pointer rounded-xl border bg-background px-3 py-2 text-xs file:ml-2 file:rounded-lg file:border-0 file:bg-primary/10 file:px-3 file:py-1.5 file:text-xs file:font-bold file:text-primary"
                    @change="selectUpload"
                />
                <InputError :message="uploadFileError" />
                <label class="flex items-start gap-2 text-xs leading-6">
                    <input
                        v-model="uploadForm.confirm"
                        type="checkbox"
                        class="mt-1 size-4 rounded border"
                    />
                    <span>
                        می‌دانم بازگردانی، داده‌های فعلی را با این پشتیبان
                        جایگزین می‌کند و از این کار مطمئن هستم.
                    </span>
                </label>
                <InputError :message="uploadForm.errors.confirm" />
                <div
                    v-if="restoreError"
                    class="rounded-xl bg-red-500/10 p-3 text-xs text-red-700"
                >
                    {{ restoreError }}
                </div>
                <Button
                    type="submit"
                    class="rounded-xl bg-amber-700 text-white hover:bg-amber-800"
                    :disabled="uploadForm.processing || !uploadForm.backup_file"
                >
                    <RotateCcw class="size-4" />
                    بازگردانی از فایل آپلودشده
                </Button>
            </form>
        </section>

        <section class="rounded-2xl border border-primary/15 bg-primary/5 p-5">
            <h2 class="flex items-center gap-2 text-sm font-black">
                <ShieldCheck class="size-4 text-primary" />
                نکتهٔ امنیتی
            </h2>
            <p class="mt-2 text-xs leading-6 text-muted-foreground">
                بازگردانی فقط برای Manager فعال است و قبل از اجرا یک تأیید
                دوباره می‌گیرد. برای بازگردانی مطمئن، ابتدا از وضعیت فعلی یک
                پشتیبان جدید بگیرید.
            </p>
        </section>
    </div>
</template>
