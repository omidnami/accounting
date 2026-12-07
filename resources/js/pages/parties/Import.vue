<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import { ArrowRight, Download, FileUp, Upload, UsersRound } from '@lucide/vue';
import { computed, ref } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { index as partiesIndex } from '@/routes/parties';
import {
    create as partyImportPage,
    preview as previewImport,
    store as storeImport,
} from '@/routes/party-import';

type RoleOption = { code: string; name: string };
type PreviewRow = {
    row_number: number;
    code: string;
    name: string;
    entity_type: string;
    roles: string[];
    phone: string | null;
    email: string | null;
    is_active: boolean;
    errors: string[];
    valid: boolean;
};
type PreviewSummary = { total: number; valid: number; invalid: number };

const props = defineProps<{ roleOptions: RoleOption[] }>();

const file = ref<File | null>(null);
const rows = ref<PreviewRow[]>([]);
const summary = ref<PreviewSummary | null>(null);
const previewError = ref('');
const previewing = ref(false);
const clientError = ref('');

const commitForm = useForm({
    file: null as File | null,
});

const entityLabel: Record<string, string> = {
    individual: 'شخص حقیقی',
    organization: 'شخص حقوقی',
};
const roleLabel = (code: string) =>
    props.roleOptions.find((role) => role.code === code)?.name ?? code;
const canCommit = computed(
    () =>
        summary.value !== null &&
        summary.value.valid > 0 &&
        summary.value.invalid === 0 &&
        file.value !== null,
);

const pickFile = (event: Event) => {
    file.value = (event.target as HTMLInputElement).files?.[0] ?? null;
    rows.value = [];
    summary.value = null;
    previewError.value = '';
    clientError.value = '';
};

const runPreview = async () => {
    if (!file.value) {
        previewError.value = 'ابتدا فایل CSV را انتخاب کنید.';
        return;
    }

    previewing.value = true;
    previewError.value = '';
    clientError.value = '';
    const data = new FormData();
    data.append('file', file.value);
    const token = document
        .querySelector<HTMLMetaElement>('meta[name="csrf-token"]')
        ?.getAttribute('content');

    try {
        const response = await fetch(previewImport().url, {
            method: 'POST',
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                ...(token ? { 'X-CSRF-TOKEN': token } : {}),
            },
            credentials: 'same-origin',
            body: data,
        });
        const payload = (await response.json()) as {
            rows?: PreviewRow[];
            summary?: PreviewSummary;
            errors?: { file?: string[] };
            message?: string;
        };

        if (!response.ok || !payload.rows || !payload.summary) {
            previewError.value =
                payload.errors?.file?.[0] ??
                payload.message ??
                'پیش‌نمایش فایل انجام نشد.';
            return;
        }

        rows.value = payload.rows;
        summary.value = payload.summary;
    } catch {
        previewError.value = 'ارتباط برای خواندن فایل برقرار نشد.';
    } finally {
        previewing.value = false;
    }
};

const submitImport = () => {
    clientError.value = '';

    if (!canCommit.value || !file.value) {
        clientError.value =
            'فقط زمانی می‌توانید ثبت نهایی کنید که همهٔ ردیف‌ها معتبر باشند.';
        return;
    }

    commitForm.file = file.value;
    commitForm.post(storeImport().url, {
        forceFormData: true,
        preserveScroll: true,
        onError: () => {
            clientError.value =
                (commitForm.errors as Record<string, string>).file ??
                'ثبت نهایی انجام نشد.';
        },
    });
};

const downloadTemplate = () => {
    const csv = [
        'code,name,entity_type,roles,phone,email,national_id,tax_id,address,is_active',
        'CUST-001,مشتری نمونه,individual,customer,09120000000,,,,' + ',true',
        'SUP-001,تأمین‌کننده نمونه,organization,customer|supplier,02100000000,,,,,true',
    ].join('\n');
    const blob = new Blob([csv], { type: 'text/csv;charset=utf-8' });
    const url = URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = url;
    link.download = 'parties-import-template.csv';
    link.click();
    URL.revokeObjectURL(url);
};

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'طرف‌حساب‌ها', href: partiesIndex() },
            { title: 'ورود گروهی', href: partyImportPage() },
        ],
    },
});
</script>

<template>
    <Head title="ورود گروهی طرف‌حساب‌ها" />

    <div class="mx-auto w-full max-w-7xl flex-1 space-y-6 p-4 sm:p-6 lg:p-8">
        <section
            class="relative overflow-hidden rounded-3xl border border-primary/10 bg-[linear-gradient(135deg,hsl(var(--card))_0%,hsl(var(--primary)/.09)_100%)] p-6 sm:p-8"
        >
            <div
                class="relative flex flex-col justify-between gap-5 md:flex-row md:items-end"
            >
                <div>
                    <div class="mb-3 flex items-center gap-2 text-primary">
                        <Upload class="size-5" />
                        <span class="text-xs font-bold"
                            >ورود گروهی طرف‌حساب‌ها</span
                        >
                    </div>
                    <h1 class="text-2xl font-black tracking-tight sm:text-3xl">
                        افزودن دسته‌ای مشتریان و تأمین‌کنندگان
                    </h1>
                    <p
                        class="mt-2 max-w-2xl text-sm leading-7 text-muted-foreground"
                    >
                        فایل را ابتدا پیش‌نمایش کنید؛ هیچ داده‌ای تا زمان ثبت
                        نهایی نوشته نمی‌شود. ردیف‌های دارای خطا باید اصلاح شوند.
                    </p>
                </div>
                <Button as-child variant="outline" class="w-fit rounded-xl">
                    <Link :href="partiesIndex()">
                        <ArrowRight class="size-4" />
                        بازگشت به طرف‌حساب‌ها
                    </Link>
                </Button>
            </div>
        </section>

        <section class="rounded-2xl border bg-card p-5 shadow-sm">
            <div class="grid gap-4 md:grid-cols-[1fr_auto_auto] md:items-end">
                <label class="grid gap-1.5">
                    <span class="text-sm font-medium">فایل CSV / TXT</span>
                    <input
                        type="file"
                        accept=".csv,.txt,text/csv"
                        class="h-10 rounded-xl border bg-background px-3 py-2 text-xs file:mr-3 file:rounded-lg file:border-0 file:bg-muted file:px-2 file:py-1"
                        @change="pickFile"
                    />
                </label>
                <Button
                    type="button"
                    variant="outline"
                    :disabled="!file || previewing"
                    @click="runPreview"
                >
                    <FileUp class="size-4" />
                    پیش‌نمایش
                </Button>
                <Button
                    type="button"
                    variant="outline"
                    @click="downloadTemplate"
                >
                    <Download class="size-4" />
                    قالب نمونه
                </Button>
            </div>

            <div
                class="mt-4 rounded-xl bg-muted/30 px-3 py-2 text-xs text-muted-foreground"
            >
                ستون‌های الزامی: <code>code</code>، <code>name</code>،
                <code>roles</code>. نقش‌ها را با کاما (داخل گیومه) یا
                <code>|</code> جدا کنید؛ مثال: <code>customer|supplier</code> یا
                <code>مشتری</code>.
                <br />
                نقش‌های فعال:
                <span v-for="role in roleOptions" :key="role.code" class="ml-2">
                    {{ role.name }} ({{ role.code }})
                </span>
            </div>

            <p
                v-if="previewError"
                class="mt-3 rounded-xl bg-red-500/10 px-3 py-2 text-xs text-red-700"
            >
                {{ previewError }}
            </p>
        </section>

        <section v-if="summary" class="grid gap-3 sm:grid-cols-3">
            <div class="rounded-2xl border bg-card p-4">
                <p class="text-xs text-muted-foreground">کل ردیف‌ها</p>
                <p class="mt-2 text-2xl font-black">{{ summary.total }}</p>
            </div>
            <div class="rounded-2xl border bg-emerald-500/5 p-4">
                <p class="text-xs text-muted-foreground">ردیف‌های معتبر</p>
                <p class="mt-2 text-2xl font-black text-emerald-700">
                    {{ summary.valid }}
                </p>
            </div>
            <div
                class="rounded-2xl border p-4"
                :class="summary.invalid ? 'bg-rose-500/5' : 'bg-emerald-500/5'"
            >
                <p class="text-xs text-muted-foreground">ردیف‌های دارای خطا</p>
                <p
                    class="mt-2 text-2xl font-black"
                    :class="
                        summary.invalid ? 'text-rose-700' : 'text-emerald-700'
                    "
                >
                    {{ summary.invalid }}
                </p>
            </div>
        </section>

        <section
            v-if="rows.length"
            class="overflow-hidden rounded-2xl border bg-card"
        >
            <div class="flex items-center justify-between border-b px-4 py-3">
                <div>
                    <h2 class="text-sm font-bold">پیش‌نمایش ردیف‌ها</h2>
                    <p class="mt-1 text-xs text-muted-foreground">
                        ردیف‌های قرمز باید اصلاح و دوباره بارگذاری شوند.
                    </p>
                </div>
                <Button
                    type="button"
                    :disabled="!canCommit || commitForm.processing"
                    @click="submitImport"
                >
                    <UsersRound class="size-4" />
                    ثبت نهایی
                </Button>
            </div>
            <div class="overflow-x-auto">
                <table class="w-full min-w-[1050px] text-right text-sm">
                    <thead
                        class="border-b bg-muted/30 text-xs text-muted-foreground"
                    >
                        <tr>
                            <th class="px-4 py-3">ردیف</th>
                            <th class="px-4 py-3">کد</th>
                            <th class="px-4 py-3">نام</th>
                            <th class="px-4 py-3">نوع</th>
                            <th class="px-4 py-3">نقش‌ها</th>
                            <th class="px-4 py-3">تلفن</th>
                            <th class="px-4 py-3">وضعیت</th>
                            <th class="px-4 py-3">خطاها</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="row in rows"
                            :key="row.row_number"
                            class="border-b last:border-0"
                            :class="{
                                'bg-rose-500/5': !row.valid,
                            }"
                        >
                            <td class="px-4 py-3 text-xs">
                                {{ row.row_number }}
                            </td>
                            <td class="px-4 py-3 font-mono text-xs" dir="ltr">
                                {{ row.code || '—' }}
                            </td>
                            <td class="px-4 py-3 text-xs">
                                {{ row.name || '—' }}
                            </td>
                            <td class="px-4 py-3 text-xs">
                                {{
                                    entityLabel[row.entity_type] ??
                                    row.entity_type
                                }}
                            </td>
                            <td class="px-4 py-3 text-xs">
                                {{ row.roles.map(roleLabel).join('، ') || '—' }}
                            </td>
                            <td class="px-4 py-3 font-mono text-xs" dir="ltr">
                                {{ row.phone ?? '—' }}
                            </td>
                            <td class="px-4 py-3 text-xs">
                                {{ row.is_active ? 'فعال' : 'غیرفعال' }}
                            </td>
                            <td class="px-4 py-3 text-xs">
                                <span
                                    v-if="!row.errors.length"
                                    class="text-emerald-700"
                                >
                                    معتبر
                                </span>
                                <ul v-else class="space-y-1 text-rose-700">
                                    <li
                                        v-for="(error, index) in row.errors"
                                        :key="index"
                                    >
                                        {{ error }}
                                    </li>
                                </ul>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <div class="border-t px-4 py-3">
                <InputError
                    :message="
                        (commitForm.errors as Record<string, string>).file
                    "
                />
                <p
                    v-if="clientError"
                    class="mt-2 rounded-xl bg-red-500/10 px-3 py-2 text-xs text-red-700"
                >
                    {{ clientError }}
                </p>
            </div>
        </section>
    </div>
</template>
