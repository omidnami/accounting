<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import { RotateCcw, ShieldAlert, X } from '@lucide/vue';
import { ref } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import {
    index as treasuryReversals,
    store as storeReversal,
} from '@/routes/treasury-reversals';

type Row = {
    document_type: string;
    type_label: string;
    document_id: number;
    number: string;
    date: string;
    amount: string;
    detail: string | null;
    status: string;
    reversed: boolean;
    reversal_entry_number: string | null;
    reversal_reason: string | null;
    reversed_at: string | null;
};

const props = defineProps<{
    defaults: { submission_token: string };
    branch: { id: number; name: string };
    rows: Row[];
}>();

const selected = ref<Row | null>(null);
const clientError = ref('');

const form = useForm({
    submission_token: props.defaults.submission_token,
    document_type: '',
    document_id: 0,
    reason: '',
});

const money = new Intl.NumberFormat('fa-IR', {
    minimumFractionDigits: 0,
    maximumFractionDigits: 2,
});
const fieldError = (key: string) =>
    (form.errors as Record<string, string>)[key];
const statusLabel: Record<string, string> = {
    confirmed: 'تأییدشده',
    pending: 'در انتظار',
    bounced: 'برگشتی',
    cancelled: 'لغوشده',
    reversed: 'ابطال‌شده',
    posted: 'ثبت‌شده',
};

const selectRow = (row: Row) => {
    if (row.reversed) {
        return;
    }

    selected.value = row;
    form.document_type = row.document_type;
    form.document_id = row.document_id;
    form.reason = '';
    clientError.value = '';
};

const clearSelection = () => {
    selected.value = null;
    form.reset();
    form.submission_token = crypto.randomUUID();
};

const submit = () => {
    clientError.value = '';

    if (!selected.value) {
        clientError.value = 'یک سند را برای ابطال انتخاب کنید.';
        return;
    }

    if (form.reason.trim().length < 3) {
        clientError.value = 'دلیل ابطال را حداقل در سه نویسه وارد کنید.';
        return;
    }

    form.post(storeReversal().url, {
        preserveScroll: true,
        onSuccess: () => {
            selected.value = null;
            form.reset();
            form.submission_token = crypto.randomUUID();
        },
    });
};

defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: 'ابطال اسناد خزانه',
                href: treasuryReversals(),
            },
        ],
    },
});
</script>

<template>
    <Head title="ابطال اسناد خزانه" />

    <div class="space-y-6 p-4 sm:p-6">
        <div class="flex items-start gap-3">
            <span
                class="flex size-11 shrink-0 items-center justify-center rounded-2xl bg-primary/10 text-primary"
            >
                <RotateCcw class="size-5" />
            </span>
            <div>
                <h1 class="text-lg font-bold">ابطال اسناد خزانه</h1>
                <p class="mt-1 text-xs text-muted-foreground">
                    اسناد ثبت‌شده حذف یا ویرایش نمی‌شوند؛ ابطال با سند معکوس
                    متصل، دلیل و Audit انجام می‌شود.
                </p>
            </div>
        </div>

        <section
            v-if="selected"
            class="rounded-2xl border border-amber-500/30 bg-amber-500/5 p-5"
        >
            <div class="flex items-start justify-between gap-3">
                <div class="flex items-start gap-3">
                    <span
                        class="flex size-10 shrink-0 items-center justify-center rounded-xl bg-amber-500/15 text-amber-700"
                    >
                        <ShieldAlert class="size-5" />
                    </span>
                    <div>
                        <h2 class="text-sm font-bold">
                            ابطال {{ selected.type_label }} —
                            {{ selected.number }}
                        </h2>
                        <p class="mt-1 text-xs text-muted-foreground">
                            {{ selected.date }} · مبلغ
                            {{ money.format(Number(selected.amount)) }}
                        </p>
                    </div>
                </div>
                <Button
                    type="button"
                    size="icon-sm"
                    variant="ghost"
                    @click="clearSelection"
                >
                    <X class="size-4" />
                </Button>
            </div>

            <div class="mt-4 grid gap-3">
                <label class="grid gap-1.5 text-xs font-medium">
                    دلیل ابطال
                    <textarea
                        v-model="form.reason"
                        rows="3"
                        class="rounded-xl border bg-background px-3 py-2 text-sm outline-none focus:border-ring focus:ring-3 focus:ring-ring/20"
                        placeholder="مثلاً اشتباه در حساب مقصد"
                    />
                </label>
                <InputError :message="fieldError('reason')" />
                <InputError :message="fieldError('reversal')" />
                <p
                    v-if="clientError"
                    class="rounded-xl bg-red-500/10 px-3 py-2 text-xs text-red-700"
                >
                    {{ clientError }}
                </p>
                <div class="flex justify-end gap-2">
                    <Button
                        type="button"
                        variant="outline"
                        @click="clearSelection"
                    >
                        انصراف
                    </Button>
                    <Button
                        type="button"
                        variant="destructive"
                        :disabled="form.processing"
                        @click="submit"
                    >
                        <RotateCcw class="size-4" />
                        ثبت سند ابطال
                    </Button>
                </div>
            </div>
        </section>

        <section class="overflow-hidden rounded-2xl border bg-card">
            <div class="flex items-center justify-between border-b px-4 py-3">
                <h2 class="text-sm font-bold">اسناد قابل ابطال</h2>
                <span class="text-xs text-muted-foreground">
                    شعبه: {{ branch.name }}
                </span>
            </div>
            <div class="overflow-x-auto">
                <table class="w-full min-w-[1000px] text-right text-sm">
                    <thead
                        class="border-b bg-muted/30 text-xs text-muted-foreground"
                    >
                        <tr>
                            <th class="px-4 py-3">نوع</th>
                            <th class="px-4 py-3">شماره</th>
                            <th class="px-4 py-3">تاریخ</th>
                            <th class="px-4 py-3">شرح</th>
                            <th class="px-4 py-3">مبلغ</th>
                            <th class="px-4 py-3">وضعیت</th>
                            <th class="px-4 py-3">سند ابطال</th>
                            <th class="px-4 py-3"></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="row in rows"
                            :key="`${row.document_type}:${row.document_id}`"
                            class="border-b last:border-0"
                        >
                            <td class="px-4 py-3 text-xs">
                                {{ row.type_label }}
                            </td>
                            <td class="px-4 py-3 font-mono text-xs" dir="ltr">
                                {{ row.number }}
                            </td>
                            <td class="px-4 py-3 text-xs">
                                {{ row.date }}
                            </td>
                            <td class="px-4 py-3 text-xs">
                                {{ row.detail ?? '—' }}
                            </td>
                            <td class="px-4 py-3 font-semibold">
                                {{ money.format(Number(row.amount)) }}
                            </td>
                            <td class="px-4 py-3 text-xs">
                                <span
                                    class="rounded-full px-2 py-1"
                                    :class="
                                        row.reversed
                                            ? 'bg-rose-500/10 text-rose-700'
                                            : 'bg-emerald-500/10 text-emerald-700'
                                    "
                                >
                                    {{
                                        row.reversed
                                            ? 'ابطال‌شده'
                                            : (statusLabel[row.status] ??
                                              row.status)
                                    }}
                                </span>
                            </td>
                            <td class="px-4 py-3 font-mono text-xs" dir="ltr">
                                <span v-if="row.reversal_entry_number">
                                    {{ row.reversal_entry_number }}
                                </span>
                                <span v-else class="text-muted-foreground"
                                    >—</span
                                >
                                <p
                                    v-if="row.reversal_reason"
                                    class="mt-1 font-sans text-[10px] text-muted-foreground"
                                >
                                    {{ row.reversal_reason }}
                                </p>
                            </td>
                            <td class="px-4 py-3 text-left">
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="outline"
                                    :disabled="row.reversed"
                                    @click="selectRow(row)"
                                >
                                    {{ row.reversed ? 'ابطال‌شده' : 'ابطال' }}
                                </Button>
                            </td>
                        </tr>
                        <tr v-if="!rows.length">
                            <td
                                colspan="8"
                                class="px-4 py-8 text-center text-xs text-muted-foreground"
                            >
                                سند قابل ابطالی وجود ندارد.
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>
    </div>
</template>
