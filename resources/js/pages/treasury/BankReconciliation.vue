<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import {
    CheckCircle2,
    FileUp,
    Landmark,
    RefreshCw,
    TriangleAlert,
} from '@lucide/vue';
import { reactive, ref } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    autoMatch as autoMatchRoute,
    importMethod,
    index as bankReconciliation,
    match as matchRoute,
} from '@/routes/bank-reconciliation';

type AccountOption = {
    id: number;
    code: string;
    name: string;
    type: string;
    gl_account: { code: string; name: string };
};
type ImportRow = {
    id: number;
    file_name: string;
    period_start: string;
    period_end: string;
    opening_balance: string | null;
    closing_balance: string | null;
    total_debit: string;
    total_credit: string;
    status: string;
    lines_count: number;
    matched_count: number;
    unmatched_count: number;
};
type StatementLine = {
    id: number;
    line_number: number;
    transaction_date: string;
    description: string;
    reference: string | null;
    debit: string;
    credit: string;
    status: 'unmatched' | 'matched' | 'ignored';
    match_type: 'auto' | 'manual' | null;
    matched_entry: {
        id: number;
        entry_number: string | null;
        entry_date: string | null;
        description: string | null;
    } | null;
    matched_by: string | null;
};
type GlLine = {
    id: number;
    journal_entry_id: number;
    entry_number: string | null;
    entry_date: string | null;
    description: string | null;
    debit: string;
    credit: string;
};
type Summary = {
    statement: {
        period_start: string;
        period_end: string;
        opening_balance: string | null;
        closing_balance: string | null;
        debit_total: string;
        credit_total: string;
        lines_count: number;
        matched_count: number;
        unmatched_count: number;
        matched_debit_total: string;
        matched_credit_total: string;
        unmatched_debit_total: string;
        unmatched_credit_total: string;
    };
    gl: {
        opening_balance: string;
        debit_total: string;
        credit_total: string;
        closing_balance: string;
    };
    difference: string | null;
    reconciled: boolean;
    unmatched_gl_lines: GlLine[];
};

const props = defineProps<{
    branch: { id: number; name: string };
    accounts: AccountOption[];
    selected_account_id: number | null;
    imports: ImportRow[];
    selected_import_id: number | null;
    summary: Summary | null;
    statement_lines: StatementLine[];
}>();

const fileInput = ref<HTMLInputElement | null>(null);
const importing = ref(false);
const importError = ref('');
const matchError = ref('');
const matchSelections = reactive<Record<number, string>>({});

const importForm = useForm({
    treasury_account_id: props.selected_account_id?.toString() ?? '',
    opening_balance: '',
    closing_balance: '',
    file: null as File | null,
});

const matchForm = useForm({
    statement_line_id: 0,
    journal_entry_line_id: '',
});

const money = new Intl.NumberFormat('fa-IR', {
    minimumFractionDigits: 0,
    maximumFractionDigits: 2,
});
const fieldError = (key: string) =>
    (matchForm.errors as Record<string, string>)[key];
const importFieldError = (key: string) =>
    (importForm.errors as Record<string, string>)[key];

const accountHref = (accountId: number) =>
    bankReconciliation({ query: { account: accountId } }).url;
const importHref = (importId: number) =>
    bankReconciliation({
        query: {
            account: props.selected_account_id ?? undefined,
            import: importId,
        },
    }).url;

const changeAccount = (event: Event) => {
    const value = (event.target as HTMLSelectElement).value;

    if (value) {
        router.get(accountHref(Number(value)));
    }
};

const pickFile = (event: Event) => {
    const files = (event.target as HTMLInputElement).files;
    importForm.file = files?.[0] ?? null;
};

const submitImport = () => {
    importError.value = '';

    if (!importForm.file) {
        importError.value = 'فایل CSV صورتحساب را انتخاب کنید.';
        return;
    }

    importing.value = true;
    importForm.post(importMethod().url, {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => {
            importForm.reset('opening_balance', 'closing_balance', 'file');
            importForm.treasury_account_id =
                props.selected_account_id?.toString() ?? '';
            if (fileInput.value) {
                fileInput.value.value = '';
            }
        },
        onError: () => {
            importError.value = importFieldError('file') ?? '';
        },
        onFinish: () => {
            importing.value = false;
        },
    });
};

const runAutoMatch = () => {
    if (!props.selected_import_id) {
        return;
    }

    router.post(
        autoMatchRoute(props.selected_import_id).url,
        {},
        { preserveScroll: true },
    );
};

const matchLine = (line: StatementLine) => {
    matchError.value = '';
    const entryLineId = matchSelections[line.id];

    if (!entryLineId) {
        matchError.value = 'یک خط دفتر کل برای تطبیق انتخاب کنید.';
        return;
    }

    matchForm.statement_line_id = line.id;
    matchForm.journal_entry_line_id = entryLineId;
    matchForm.post(matchRoute().url, {
        preserveScroll: true,
        onSuccess: () => {
            delete matchSelections[line.id];
        },
        onError: () => {
            matchError.value = fieldError('match') ?? '';
        },
    });
};

defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: 'مغایرت‌گیری بانکی',
                href: bankReconciliation(),
            },
        ],
    },
});
</script>

<template>
    <Head title="مغایرت‌گیری بانکی" />

    <div class="space-y-6 p-4 sm:p-6">
        <div class="flex items-start gap-3">
            <span
                class="flex size-11 shrink-0 items-center justify-center rounded-2xl bg-primary/10 text-primary"
            >
                <Landmark class="size-5" />
            </span>
            <div>
                <h1 class="text-lg font-bold">مغایرت‌گیری بانکی</h1>
                <p class="mt-1 text-xs text-muted-foreground">
                    ورود گروهی صورتحساب، تطبیق خودکار/دستی با خطوط دفتر کل و
                    گزارش ردیف‌های مغایر.
                </p>
            </div>
        </div>

        <section class="rounded-2xl border bg-card p-5">
            <div class="grid gap-4 lg:grid-cols-4">
                <div class="grid gap-1.5">
                    <Label for="account">حساب بانکی</Label>
                    <select
                        id="account"
                        :value="selected_account_id ?? ''"
                        class="h-10 rounded-xl border bg-background px-3 text-sm"
                        @change="changeAccount"
                    >
                        <option value="">انتخاب کنید</option>
                        <option
                            v-for="account in accounts"
                            :key="account.id"
                            :value="account.id"
                        >
                            {{ account.name }} — {{ account.gl_account.code }}
                        </option>
                    </select>
                    <p v-if="!accounts.length" class="text-xs text-red-600">
                        حساب بانکی فعالی در این شعبه وجود ندارد.
                    </p>
                </div>

                <div class="grid gap-1.5">
                    <Label for="file">فایل CSV صورتحساب</Label>
                    <input
                        id="file"
                        ref="fileInput"
                        type="file"
                        accept=".csv,.txt,text/csv"
                        class="h-10 rounded-xl border bg-background px-3 py-2 text-xs file:mr-3 file:rounded-lg file:border-0 file:bg-muted file:px-2 file:py-1"
                        @change="pickFile"
                    />
                    <InputError :message="importFieldError('file')" />
                </div>
                <div class="grid gap-1.5">
                    <Label for="opening_balance"
                        >مانده ابتدای صورت (اختیاری)</Label
                    >
                    <Input
                        id="opening_balance"
                        v-model="importForm.opening_balance"
                        inputmode="decimal"
                        dir="ltr"
                        class="text-left"
                        placeholder="0"
                    />
                    <InputError
                        :message="importFieldError('opening_balance')"
                    />
                </div>
                <div class="grid gap-1.5">
                    <Label for="closing_balance"
                        >مانده پایان صورت (اختیاری)</Label
                    >
                    <Input
                        id="closing_balance"
                        v-model="importForm.closing_balance"
                        inputmode="decimal"
                        dir="ltr"
                        class="text-left"
                        placeholder="0"
                    />
                    <InputError
                        :message="importFieldError('closing_balance')"
                    />
                </div>
            </div>

            <div class="mt-3 flex flex-wrap items-center justify-between gap-3">
                <p class="text-xs text-muted-foreground">
                    ستون‌های مجاز: date، description، reference، debit و credit
                    یا amount. تاریخ میلادی/شمسی پذیرفته می‌شود.
                </p>
                <Button
                    type="button"
                    :disabled="importing || !selected_account_id"
                    @click="submitImport"
                >
                    <FileUp class="size-4" />
                    ورود صورتحساب
                </Button>
            </div>
            <p
                v-if="importError"
                class="mt-3 rounded-xl bg-red-500/10 px-3 py-2 text-xs text-red-700"
            >
                {{ importError }}
            </p>
        </section>

        <section class="overflow-hidden rounded-2xl border bg-card">
            <div class="flex items-center justify-between border-b px-4 py-3">
                <h2 class="text-sm font-bold">صورتحساب‌های واردشده</h2>
                <span class="text-xs text-muted-foreground">
                    شعبه: {{ branch.name }}
                </span>
            </div>
            <div class="overflow-x-auto">
                <table class="w-full min-w-[900px] text-right text-sm">
                    <thead
                        class="border-b bg-muted/30 text-xs text-muted-foreground"
                    >
                        <tr>
                            <th class="px-4 py-3">فایل</th>
                            <th class="px-4 py-3">بازه</th>
                            <th class="px-4 py-3">واریز</th>
                            <th class="px-4 py-3">برداشت</th>
                            <th class="px-4 py-3">ردیف‌ها</th>
                            <th class="px-4 py-3">وضعیت</th>
                            <th class="px-4 py-3"></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="item in imports"
                            :key="item.id"
                            class="border-b last:border-0"
                            :class="{
                                'bg-primary/5': item.id === selected_import_id,
                            }"
                        >
                            <td class="px-4 py-3 text-xs">
                                {{ item.file_name }}
                            </td>
                            <td class="px-4 py-3 text-xs">
                                {{ item.period_start }} تا {{ item.period_end }}
                            </td>
                            <td class="px-4 py-3">
                                {{ money.format(Number(item.total_debit)) }}
                            </td>
                            <td class="px-4 py-3">
                                {{ money.format(Number(item.total_credit)) }}
                            </td>
                            <td class="px-4 py-3 text-xs">
                                {{ item.lines_count }} ردیف ·
                                {{ item.matched_count }} تطبیق ·
                                {{ item.unmatched_count }} مغایر
                            </td>
                            <td class="px-4 py-3 text-xs">
                                <span
                                    class="rounded-full px-2 py-1"
                                    :class="
                                        item.status === 'reconciled'
                                            ? 'bg-emerald-500/10 text-emerald-700'
                                            : 'bg-amber-500/10 text-amber-700'
                                    "
                                >
                                    {{
                                        item.status === 'reconciled'
                                            ? 'تطبیق‌شده'
                                            : 'در جریان'
                                    }}
                                </span>
                            </td>
                            <td class="px-4 py-3 text-left">
                                <Link
                                    :href="importHref(item.id)"
                                    class="text-xs font-medium text-primary hover:underline"
                                >
                                    مشاهده
                                </Link>
                            </td>
                        </tr>
                        <tr v-if="!imports.length">
                            <td
                                colspan="7"
                                class="px-4 py-8 text-center text-xs text-muted-foreground"
                            >
                                هنوز صورتحسابی وارد نشده است.
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <template v-if="summary">
            <section class="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                <div class="rounded-2xl border bg-card p-4">
                    <p class="text-xs text-muted-foreground">واریز صورت</p>
                    <p class="mt-1 text-lg font-bold">
                        {{
                            money.format(Number(summary.statement.debit_total))
                        }}
                    </p>
                    <p class="mt-1 text-[11px] text-muted-foreground">
                        تطبیق‌شده:
                        {{
                            money.format(
                                Number(summary.statement.matched_debit_total),
                            )
                        }}
                    </p>
                </div>
                <div class="rounded-2xl border bg-card p-4">
                    <p class="text-xs text-muted-foreground">برداشت صورت</p>
                    <p class="mt-1 text-lg font-bold">
                        {{
                            money.format(Number(summary.statement.credit_total))
                        }}
                    </p>
                    <p class="mt-1 text-[11px] text-muted-foreground">
                        تطبیق‌شده:
                        {{
                            money.format(
                                Number(summary.statement.matched_credit_total),
                            )
                        }}
                    </p>
                </div>
                <div class="rounded-2xl border bg-card p-4">
                    <p class="text-xs text-muted-foreground">مانده دفتر کل</p>
                    <p class="mt-1 text-lg font-bold">
                        {{ money.format(Number(summary.gl.closing_balance)) }}
                    </p>
                    <p class="mt-1 text-[11px] text-muted-foreground">
                        ابتدا:
                        {{ money.format(Number(summary.gl.opening_balance)) }}
                    </p>
                </div>
                <div
                    class="rounded-2xl border p-4"
                    :class="
                        summary.reconciled
                            ? 'bg-emerald-500/5'
                            : 'bg-amber-500/5'
                    "
                >
                    <p
                        class="flex items-center gap-1 text-xs text-muted-foreground"
                    >
                        <CheckCircle2
                            v-if="summary.reconciled"
                            class="size-3.5 text-emerald-600"
                        />
                        <TriangleAlert v-else class="size-3.5 text-amber-600" />
                        نتیجهٔ تطبیق
                    </p>
                    <p class="mt-1 text-lg font-bold">
                        {{
                            summary.difference === null
                                ? 'نامشخص'
                                : money.format(Number(summary.difference))
                        }}
                    </p>
                    <p class="mt-1 text-[11px] text-muted-foreground">
                        {{ summary.statement.matched_count }} تطبیق‌شده ·
                        {{ summary.statement.unmatched_count }} مغایر
                    </p>
                </div>
            </section>

            <section class="flex flex-wrap items-center justify-between gap-3">
                <p class="text-xs text-muted-foreground">
                    بازهٔ صورت: {{ summary.statement.period_start }} تا
                    {{ summary.statement.period_end }} · مانده پایان صورت:
                    {{
                        summary.statement.closing_balance === null
                            ? 'نامشخص'
                            : money.format(
                                  Number(summary.statement.closing_balance),
                              )
                    }}
                </p>
                <Button type="button" variant="outline" @click="runAutoMatch">
                    <RefreshCw class="size-4" />
                    تطبیق خودکار
                </Button>
            </section>

            <section class="overflow-hidden rounded-2xl border bg-card">
                <div class="border-b px-4 py-3">
                    <h2 class="text-sm font-bold">ردیف‌های صورتحساب</h2>
                </div>
                <div class="overflow-x-auto">
                    <table class="w-full min-w-[1200px] text-right text-sm">
                        <thead
                            class="border-b bg-muted/30 text-xs text-muted-foreground"
                        >
                            <tr>
                                <th class="px-4 py-3">#</th>
                                <th class="px-4 py-3">تاریخ</th>
                                <th class="px-4 py-3">شرح</th>
                                <th class="px-4 py-3">مرجع</th>
                                <th class="px-4 py-3">واریز</th>
                                <th class="px-4 py-3">برداشت</th>
                                <th class="px-4 py-3">وضعیت</th>
                                <th class="px-4 py-3">سند دفتر کل</th>
                                <th class="px-4 py-3">تطبیق دستی</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr
                                v-for="line in statement_lines"
                                :key="line.id"
                                class="border-b align-top last:border-0"
                            >
                                <td class="px-4 py-3 text-xs">
                                    {{ line.line_number }}
                                </td>
                                <td class="px-4 py-3 text-xs">
                                    {{ line.transaction_date }}
                                </td>
                                <td class="px-4 py-3 text-xs">
                                    {{ line.description }}
                                </td>
                                <td
                                    class="px-4 py-3 font-mono text-xs"
                                    dir="ltr"
                                >
                                    {{ line.reference ?? '—' }}
                                </td>
                                <td class="px-4 py-3">
                                    {{
                                        Number(line.debit) > 0
                                            ? money.format(Number(line.debit))
                                            : '—'
                                    }}
                                </td>
                                <td class="px-4 py-3">
                                    {{
                                        Number(line.credit) > 0
                                            ? money.format(Number(line.credit))
                                            : '—'
                                    }}
                                </td>
                                <td class="px-4 py-3 text-xs">
                                    <span
                                        class="rounded-full px-2 py-1"
                                        :class="
                                            line.status === 'matched'
                                                ? 'bg-emerald-500/10 text-emerald-700'
                                                : 'bg-rose-500/10 text-rose-700'
                                        "
                                    >
                                        {{
                                            line.status === 'matched'
                                                ? line.match_type === 'manual'
                                                    ? 'دستی'
                                                    : 'خودکار'
                                                : 'مغایر'
                                        }}
                                    </span>
                                </td>
                                <td class="px-4 py-3 text-xs">
                                    <template v-if="line.matched_entry">
                                        <span class="font-mono" dir="ltr">
                                            {{
                                                line.matched_entry.entry_number
                                            }}
                                        </span>
                                        <p
                                            class="mt-1 text-[10px] text-muted-foreground"
                                        >
                                            {{ line.matched_entry.description }}
                                        </p>
                                    </template>
                                    <span v-else class="text-muted-foreground"
                                        >—</span
                                    >
                                </td>
                                <td class="px-4 py-3">
                                    <div
                                        v-if="line.status === 'unmatched'"
                                        class="flex flex-col gap-1.5"
                                    >
                                        <select
                                            v-model="matchSelections[line.id]"
                                            class="h-8 w-64 rounded-lg border bg-background px-2 text-xs"
                                        >
                                            <option value="">
                                                انتخاب خط دفتر کل
                                            </option>
                                            <option
                                                v-for="candidate in summary.unmatched_gl_lines"
                                                :key="candidate.id"
                                                :value="candidate.id.toString()"
                                            >
                                                {{ candidate.entry_number }} —
                                                {{ candidate.entry_date }} —
                                                {{
                                                    Number(candidate.debit) > 0
                                                        ? 'Dr ' +
                                                          money.format(
                                                              Number(
                                                                  candidate.debit,
                                                              ),
                                                          )
                                                        : 'Cr ' +
                                                          money.format(
                                                              Number(
                                                                  candidate.credit,
                                                              ),
                                                          )
                                                }}
                                                — {{ candidate.description }}
                                            </option>
                                        </select>
                                        <Button
                                            type="button"
                                            size="sm"
                                            :disabled="matchForm.processing"
                                            @click="matchLine(line)"
                                        >
                                            تطبیق
                                        </Button>
                                    </div>
                                    <span
                                        v-else
                                        class="text-xs text-muted-foreground"
                                    >
                                        {{ line.matched_by ?? '—' }}
                                    </span>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>

            <p
                v-if="matchError"
                class="rounded-xl bg-red-500/10 px-3 py-2 text-xs text-red-700"
            >
                {{ matchError }}
            </p>

            <section class="overflow-hidden rounded-2xl border bg-card">
                <div class="border-b px-4 py-3">
                    <h2 class="text-sm font-bold">
                        خطوط بانکی بدون تطبیق در دفتر کل
                    </h2>
                </div>
                <div class="overflow-x-auto">
                    <table class="w-full min-w-[900px] text-right text-sm">
                        <thead
                            class="border-b bg-muted/30 text-xs text-muted-foreground"
                        >
                            <tr>
                                <th class="px-4 py-3">سند</th>
                                <th class="px-4 py-3">تاریخ</th>
                                <th class="px-4 py-3">شرح</th>
                                <th class="px-4 py-3">بدهکار</th>
                                <th class="px-4 py-3">بستانکار</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr
                                v-for="line in summary.unmatched_gl_lines"
                                :key="line.id"
                                class="border-b last:border-0"
                            >
                                <td
                                    class="px-4 py-3 font-mono text-xs"
                                    dir="ltr"
                                >
                                    {{ line.entry_number }}
                                </td>
                                <td class="px-4 py-3 text-xs">
                                    {{ line.entry_date }}
                                </td>
                                <td class="px-4 py-3 text-xs">
                                    {{ line.description }}
                                </td>
                                <td class="px-4 py-3">
                                    {{
                                        Number(line.debit) > 0
                                            ? money.format(Number(line.debit))
                                            : '—'
                                    }}
                                </td>
                                <td class="px-4 py-3">
                                    {{
                                        Number(line.credit) > 0
                                            ? money.format(Number(line.credit))
                                            : '—'
                                    }}
                                </td>
                            </tr>
                            <tr v-if="!summary.unmatched_gl_lines.length">
                                <td
                                    colspan="5"
                                    class="px-4 py-8 text-center text-xs text-muted-foreground"
                                >
                                    همهٔ خطوط بانکی دوره تطبیق شده‌اند.
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>
        </template>
    </div>
</template>
