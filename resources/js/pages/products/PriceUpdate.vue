<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import { ArrowRight, BadgeDollarSign, Download, FileUp } from '@lucide/vue';
import { computed, ref } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { index as productsIndex } from '@/routes/products';
import {
    create as priceUpdatePage,
    preview as previewPrices,
    store as storePrices,
} from '@/routes/product-price-import';

type PreviewRow = {
    row_number: number;
    code: string;
    product_id: number | null;
    product_name: string | null;
    purchase_price: string;
    sale_price: string;
    current_purchase_price: string | null;
    current_sale_price: string | null;
    changed: boolean;
    errors: string[];
    valid: boolean;
};
type PreviewSummary = {
    total: number;
    valid: number;
    invalid: number;
    changed: number;
};

const file = ref<File | null>(null);
const rows = ref<PreviewRow[]>([]);
const summary = ref<PreviewSummary | null>(null);
const previewError = ref('');
const previewing = ref(false);
const clientError = ref('');

const commitForm = useForm({ file: null as File | null });

const money = new Intl.NumberFormat('fa-IR', {
    minimumFractionDigits: 0,
    maximumFractionDigits: 2,
});
const canCommit = computed(
    () =>
        summary.value !== null &&
        summary.value.valid > 0 &&
        summary.value.invalid === 0 &&
        summary.value.changed > 0 &&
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
        const response = await fetch(previewPrices().url, {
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
            'فقط زمانی می‌توانید ثبت نهایی کنید که همهٔ ردیف‌ها معتبر باشند و حداقل یک قیمت تغییر کند.';
        return;
    }

    commitForm.file = file.value;
    commitForm.post(storePrices().url, {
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
        'code,purchase_price,sale_price',
        'SKU-001,1200,1800',
        'SKU-002,,2500',
    ].join('\n');
    const blob = new Blob([csv], { type: 'text/csv;charset=utf-8' });
    const url = URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = url;
    link.download = 'product-price-update-template.csv';
    link.click();
    URL.revokeObjectURL(url);
};

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'کالاها', href: productsIndex() },
            { title: 'تغییر گروهی قیمت', href: priceUpdatePage() },
        ],
    },
});
</script>

<template>
    <Head title="تغییر گروهی قیمت کالاها" />

    <div class="mx-auto w-full max-w-7xl flex-1 space-y-6 p-4 sm:p-6 lg:p-8">
        <section
            class="relative overflow-hidden rounded-3xl border border-primary/10 bg-[linear-gradient(135deg,hsl(var(--card))_0%,hsl(var(--primary)/.09)_100%)] p-6 sm:p-8"
        >
            <div
                class="relative flex flex-col justify-between gap-5 md:flex-row md:items-end"
            >
                <div>
                    <div class="mb-3 flex items-center gap-2 text-primary">
                        <BadgeDollarSign class="size-5" />
                        <span class="text-xs font-bold">تغییر گروهی قیمت</span>
                    </div>
                    <h1 class="text-2xl font-black tracking-tight sm:text-3xl">
                        به‌روزرسانی دسته‌ای قیمت خرید و فروش
                    </h1>
                    <p
                        class="mt-2 max-w-2xl text-sm leading-7 text-muted-foreground"
                    >
                        تغییرات را ابتدا پیش‌نمایش کنید؛ تا ثبت نهایی هیچ قیمتی
                        عوض نمی‌شود. برای هر کالا، ستون خالی یعنی حفظ قیمت فعلی.
                    </p>
                </div>
                <Button as-child variant="outline" class="w-fit rounded-xl">
                    <Link :href="productsIndex()">
                        <ArrowRight class="size-4" />
                        بازگشت به کالاها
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
                class="mt-4 rounded-xl bg-muted/30 px-3 py-2 text-xs leading-6 text-muted-foreground"
            >
                ستون‌های فایل: <code>code</code> الزامی است و حداقل یکی از
                <code>purchase_price</code> یا <code>sale_price</code> باید در
                سربرگ وجود داشته باشد. قیمت خالی برای هر کالا یعنی بدون تغییر.
            </div>

            <p
                v-if="previewError"
                class="mt-3 rounded-xl bg-red-500/10 px-3 py-2 text-xs text-red-700"
            >
                {{ previewError }}
            </p>
        </section>

        <section v-if="summary" class="grid gap-3 sm:grid-cols-4">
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
            <div class="rounded-2xl border bg-primary/5 p-4">
                <p class="text-xs text-muted-foreground">قیمت‌های تغییرکرده</p>
                <p class="mt-2 text-2xl font-black text-primary">
                    {{ summary.changed }}
                </p>
            </div>
        </section>

        <section
            v-if="rows.length"
            class="overflow-hidden rounded-2xl border bg-card"
        >
            <div class="flex items-center justify-between border-b px-4 py-3">
                <div>
                    <h2 class="text-sm font-bold">پیش‌نمایش تغییر قیمت</h2>
                    <p class="mt-1 text-xs text-muted-foreground">
                        ردیف‌های قرمز باید اصلاح و دوباره بارگذاری شوند.
                    </p>
                </div>
                <Button
                    type="button"
                    :disabled="!canCommit || commitForm.processing"
                    @click="submitImport"
                >
                    <BadgeDollarSign class="size-4" />
                    ثبت نهایی
                </Button>
            </div>
            <div class="overflow-x-auto">
                <table class="w-full min-w-[1000px] text-right text-sm">
                    <thead
                        class="border-b bg-muted/30 text-xs text-muted-foreground"
                    >
                        <tr>
                            <th class="px-4 py-3">ردیف</th>
                            <th class="px-4 py-3">کد</th>
                            <th class="px-4 py-3">نام کالا</th>
                            <th class="px-4 py-3">خرید فعلی</th>
                            <th class="px-4 py-3">خرید جدید</th>
                            <th class="px-4 py-3">فروش فعلی</th>
                            <th class="px-4 py-3">فروش جدید</th>
                            <th class="px-4 py-3">تغییر</th>
                            <th class="px-4 py-3">خطاها</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="row in rows"
                            :key="row.row_number"
                            class="border-b last:border-0"
                            :class="{ 'bg-rose-500/5': !row.valid }"
                        >
                            <td class="px-4 py-3 text-xs">
                                {{ row.row_number }}
                            </td>
                            <td class="px-4 py-3 font-mono text-xs" dir="ltr">
                                {{ row.code || '—' }}
                            </td>
                            <td class="px-4 py-3 text-xs">
                                {{ row.product_name ?? '—' }}
                            </td>
                            <td class="px-4 py-3 text-xs">
                                {{
                                    row.current_purchase_price === null
                                        ? '—'
                                        : money.format(
                                              Number(
                                                  row.current_purchase_price,
                                              ),
                                          )
                                }}
                            </td>
                            <td class="px-4 py-3 text-xs font-bold">
                                {{ money.format(Number(row.purchase_price)) }}
                            </td>
                            <td class="px-4 py-3 text-xs">
                                {{
                                    row.current_sale_price === null
                                        ? '—'
                                        : money.format(
                                              Number(row.current_sale_price),
                                          )
                                }}
                            </td>
                            <td class="px-4 py-3 text-xs font-bold">
                                {{ money.format(Number(row.sale_price)) }}
                            </td>
                            <td class="px-4 py-3 text-xs">
                                <span
                                    v-if="row.changed"
                                    class="rounded-lg bg-primary/10 px-2 py-1 text-primary"
                                >
                                    تغییر می‌کند
                                </span>
                                <span v-else class="text-muted-foreground">
                                    بدون تغییر
                                </span>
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
