<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import {
    ArrowLeftRight,
    ArrowRight,
    CheckCircle2,
    CircleAlert,
    PackageCheck,
    Send,
} from '@lucide/vue';
import { computed, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import JalaliDatePicker from '@/components/JalaliDatePicker.vue';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import {
    discrepancy as recordDiscrepancy,
    index as transfersIndex,
    receive as receiveTransfer,
    reversal as requestReversal,
} from '@/routes/inventory-transfers';

type TransferItem = {
    id: number;
    product: { id: number; code: string; name: string; unit: string };
    quantity: string;
    received_quantity: string;
    remaining_quantity: string;
    discrepancy_quantity: string;
    is_tracked: boolean;
    unit_cost?: string | null;
    total_cost?: string | null;
    received_total_cost?: string;
    remaining_total_cost?: string;
};

const props = defineProps<{
    transfer: {
        id: number;
        transfer_number: string;
        status: string;
        status_label: string;
        transfer_date: string;
        dispatched_at: string | null;
        received_at: string | null;
        reference: string | null;
        notes: string | null;
        source_branch: { id: number; code: string; name: string } | null;
        source_warehouse: { id: number; code: string; name: string };
        destination_warehouse: { id: number; code: string; name: string };
        destination_branch: {
            id: number;
            code: string;
            name: string;
        } | null;
        items: TransferItem[];
        creator: string | null;
        dispatcher: string | null;
        receiver: string | null;
        can_receive: boolean;
        can_record_discrepancy: boolean;
        active_branch_side: 'source' | 'destination' | null;
        reversal_requested_at: string | null;
        reversal_requested_by: string | null;
        reversal_reason: string | null;
        reversal_source_approved_at: string | null;
        reversal_source_approved_by: string | null;
        reversal_destination_approved_at: string | null;
        reversal_destination_approved_by: string | null;
        reversed_at: string | null;
        reversal_journal_entry_id: number | null;
        total_cost?: string | null;
        receipts: Array<{
            id: number;
            receipt_date: string;
            quantity: string;
            total_cost: string | null;
            notes: string | null;
            journal_entry_id: number | null;
        }>;
        discrepancies: Array<{
            quantity: string;
            total_cost: string | null;
            reason: string;
            approved_at: string | null;
        }>;
    };
    can_manage_discrepancy: boolean;
    can_manage_reversal: boolean;
    today: string;
}>();

const quantity = new Intl.NumberFormat('fa-IR', { maximumFractionDigits: 3 });
const money = new Intl.NumberFormat('fa-IR', { maximumFractionDigits: 2 });
const date = new Intl.DateTimeFormat('fa-IR', {
    year: 'numeric',
    month: 'short',
    day: 'numeric',
    timeZone: 'UTC',
});
const formatDate = (value: string) =>
    date.format(new Date(`${value}T12:00:00Z`));

const receivableItems = computed(() =>
    props.transfer.items.filter((item) => Number(item.remaining_quantity) > 0),
);
const receiveForm = useForm({
    submission_token: crypto.randomUUID(),
    receipt_date: props.today,
    notes: '',
    items: receivableItems.value.map((item) => ({
        transfer_item_id: item.id,
        quantity: item.remaining_quantity,
    })),
});
const refreshReceiveForm = () => {
    receiveForm.items = receivableItems.value.map((item) => ({
        transfer_item_id: item.id,
        quantity: item.remaining_quantity,
    }));
    receiveForm.receipt_date = props.today;
    receiveForm.notes = '';
    receiveForm.submission_token = crypto.randomUUID();
    receiveForm.clearErrors();
    reversalForm.reason = props.transfer.reversal_reason ?? '';
};
const discrepancyForm = useForm({
    discrepancy_date: props.today,
    reason: '',
});
const reversalForm = useForm({
    reason: props.transfer.reversal_reason ?? '',
});
watch(() => props.transfer, refreshReceiveForm, { deep: true });
const receiveError = computed(
    () => (receiveForm.errors as Record<string, string>).receive,
);
const receiveItemsError = computed(
    () => (receiveForm.errors as Record<string, string>).items,
);
const discrepancyError = computed(
    () => (discrepancyForm.errors as Record<string, string>).discrepancy,
);
const reversalError = computed(
    () => (reversalForm.errors as Record<string, string>).reversal,
);
const canApproveReversal = computed(
    () =>
        props.can_manage_reversal &&
        ['in_transit', 'partially_received', 'received'].includes(
            props.transfer.status,
        ) &&
        props.transfer.active_branch_side !== null &&
        (props.transfer.active_branch_side === 'source'
            ? props.transfer.reversal_source_approved_at === null
            : props.transfer.reversal_destination_approved_at === null),
);
const reversalPending = computed(
    () =>
        props.transfer.reversal_requested_at !== null &&
        props.transfer.status !== 'reversed',
);
const lineError = (index: number) =>
    (receiveForm.errors as Record<string, string | undefined>)[
        `items.${index}.quantity`
    ];

const submitReceive = () => {
    receiveForm.post(receiveTransfer(props.transfer.id).url, {
        preserveScroll: true,
    });
};
const submitDiscrepancy = () => {
    discrepancyForm.post(recordDiscrepancy(props.transfer.id).url, {
        preserveScroll: true,
    });
};
const submitReversal = () => {
    reversalForm.post(requestReversal(props.transfer.id).url, {
        preserveScroll: true,
    });
};

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'انتقال انبار', href: transfersIndex() },
            { title: 'جزئیات انتقال' },
        ],
    },
});
</script>

<template>
    <Head :title="`انتقال ${transfer.transfer_number}`" />

    <div class="mx-auto w-full max-w-5xl flex-1 space-y-6 p-4 sm:p-6 lg:p-8">
        <section
            class="rounded-3xl border border-primary/10 bg-card p-6 shadow-sm sm:p-8"
        >
            <div
                class="flex flex-col justify-between gap-5 md:flex-row md:items-end"
            >
                <div>
                    <div class="mb-3 flex items-center gap-2 text-primary">
                        <ArrowLeftRight class="size-5" />
                        <span class="text-xs font-bold">انتقال انبار</span>
                    </div>
                    <h1 class="text-2xl font-black">
                        {{ transfer.transfer_number }}
                    </h1>
                    <p class="mt-2 text-sm text-muted-foreground">
                        <span v-if="transfer.source_branch">
                            {{ transfer.source_branch.name }} /
                        </span>
                        {{ transfer.source_warehouse.name }}
                        <span class="mx-2">←</span>
                        {{ transfer.destination_warehouse.name }}
                        <span
                            v-if="transfer.destination_branch"
                            class="mr-2 text-xs"
                        >
                            ({{ transfer.destination_branch.name }})
                        </span>
                    </p>
                </div>
                <Button as-child variant="outline" class="rounded-xl">
                    <Link :href="transfersIndex()">
                        <ArrowRight class="size-4" /> بازگشت
                    </Link>
                </Button>
            </div>
        </section>

        <section class="grid gap-4 sm:grid-cols-3">
            <article class="rounded-2xl border bg-card p-4">
                <p class="text-xs text-muted-foreground">وضعیت</p>
                <p class="mt-2 text-sm font-black">
                    {{ transfer.status_label }}
                </p>
            </article>
            <article class="rounded-2xl border bg-card p-4">
                <p class="text-xs text-muted-foreground">تاریخ ارسال</p>
                <p class="mt-2 text-sm font-black">
                    {{ formatDate(transfer.transfer_date) }}
                </p>
            </article>
            <article class="rounded-2xl border bg-card p-4">
                <p class="text-xs text-muted-foreground">ارزش انتقال</p>
                <p class="mt-2 text-sm font-black">
                    {{
                        transfer.total_cost === null ||
                        transfer.total_cost === undefined
                            ? '—'
                            : money.format(Number(transfer.total_cost))
                    }}
                </p>
            </article>
        </section>

        <section class="overflow-hidden rounded-2xl border bg-card">
            <div class="border-b bg-muted/25 px-5 py-3 text-sm font-bold">
                اقلام انتقال
            </div>
            <div class="overflow-x-auto">
                <table class="w-full min-w-[700px] text-right text-sm">
                    <thead class="border-b text-xs text-muted-foreground">
                        <tr>
                            <th class="px-4 py-3">کالا</th>
                            <th class="px-4 py-3">ارسال</th>
                            <th class="px-4 py-3">دریافت‌شده</th>
                            <th class="px-4 py-3">باقی‌مانده</th>
                            <th
                                v-if="
                                    transfer.items[0]?.total_cost !== undefined
                                "
                                class="px-4 py-3"
                            >
                                ارزش باقی‌مانده
                            </th>
                        </tr>
                    </thead>
                    <tbody class="divide-y">
                        <tr v-for="item in transfer.items" :key="item.id">
                            <td class="px-4 py-3">
                                <p class="font-semibold">
                                    {{ item.product.name }}
                                </p>
                                <p
                                    class="font-mono text-[10px] text-muted-foreground"
                                >
                                    {{ item.product.code }}
                                </p>
                            </td>
                            <td class="px-4 py-3 tabular-nums">
                                {{ quantity.format(Number(item.quantity)) }}
                                {{ item.product.unit }}
                            </td>
                            <td class="px-4 py-3 tabular-nums">
                                {{
                                    quantity.format(
                                        Number(item.received_quantity),
                                    )
                                }}
                            </td>
                            <td class="px-4 py-3 font-bold tabular-nums">
                                {{
                                    quantity.format(
                                        Number(item.remaining_quantity),
                                    )
                                }}
                            </td>
                            <td
                                v-if="item.remaining_total_cost !== undefined"
                                class="px-4 py-3 tabular-nums"
                            >
                                {{
                                    item.remaining_total_cost === null
                                        ? '—'
                                        : money.format(
                                              Number(item.remaining_total_cost),
                                          )
                                }}
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <section
            v-if="transfer.can_receive && receivableItems.length"
            class="rounded-2xl border bg-card p-5 shadow-sm sm:p-6"
        >
            <div class="mb-4 flex items-start gap-3">
                <span
                    class="flex size-10 items-center justify-center rounded-xl bg-emerald-500/10 text-emerald-700"
                >
                    <PackageCheck class="size-5" />
                </span>
                <div>
                    <h2 class="text-base font-black">تأیید دریافت</h2>
                    <p class="mt-1 text-xs text-muted-foreground">
                        دریافت کامل یا جزئی اقلام این انتقال. برای عدم دریافت یک
                        قلم در این مرحله، مقدار آن را صفر بگذارید.
                    </p>
                </div>
            </div>
            <form class="space-y-4" @submit.prevent="submitReceive">
                <div class="grid gap-4 sm:grid-cols-2">
                    <div class="grid gap-2">
                        <Label>تاریخ دریافت</Label>
                        <JalaliDatePicker
                            v-model="receiveForm.receipt_date"
                            required
                        />
                        <InputError
                            :message="receiveForm.errors.receipt_date"
                        />
                    </div>
                    <div class="grid gap-2">
                        <Label>یادداشت</Label>
                        <input
                            v-model="receiveForm.notes"
                            class="h-11 rounded-xl border bg-background px-3 text-sm"
                        />
                        <InputError :message="receiveForm.errors.notes" />
                    </div>
                </div>
                <div class="space-y-2">
                    <div
                        v-for="(line, index) in receiveForm.items"
                        :key="line.transfer_item_id"
                        class="grid items-center gap-2 rounded-xl border bg-muted/15 p-3 sm:grid-cols-[1fr_140px]"
                    >
                        <span class="text-xs font-semibold">
                            {{ receivableItems[index]?.product.name ?? '—' }}
                            <span class="text-muted-foreground">
                                (باقی‌مانده:
                                {{
                                    receivableItems[index]?.remaining_quantity
                                }})
                            </span>
                            <p
                                v-if="receivableItems[index]?.is_tracked"
                                class="mt-1 text-[10px] text-amber-700"
                            >
                                کالای لات/سریال‌دار فقط کامل یا صفر (عدم دریافت)
                                قابل ثبت است.
                            </p>
                        </span>
                        <div>
                            <input
                                v-model="line.quantity"
                                inputmode="decimal"
                                min="0"
                                class="h-10 w-full rounded-lg border bg-background px-2 text-left text-xs tabular-nums"
                            />
                            <InputError :message="lineError(index)" />
                        </div>
                    </div>
                </div>
                <div
                    v-if="receiveError"
                    class="rounded-xl bg-red-500/10 p-3 text-xs text-red-700"
                >
                    {{ receiveError }}
                </div>
                <div
                    v-if="receiveItemsError"
                    class="rounded-xl bg-red-500/10 p-3 text-xs text-red-700"
                >
                    {{ receiveItemsError }}
                </div>
                <Button
                    type="submit"
                    class="h-11 rounded-xl px-5"
                    :disabled="receiveForm.processing"
                >
                    <Send class="size-4" /> ثبت دریافت
                </Button>
            </form>
        </section>

        <section
            v-if="transfer.receipts.length"
            class="rounded-2xl border bg-card p-5 shadow-sm sm:p-6"
        >
            <h2 class="mb-4 flex items-center gap-2 text-sm font-black">
                <CheckCircle2 class="size-4 text-emerald-600" />
                دریافت‌های ثبت‌شده
            </h2>
            <div class="space-y-2">
                <div
                    v-for="receipt in transfer.receipts"
                    :key="receipt.id"
                    class="flex flex-wrap items-center justify-between gap-2 rounded-xl border px-3 py-2 text-xs"
                >
                    <span>{{ formatDate(receipt.receipt_date) }}</span>
                    <span class="tabular-nums">
                        {{ quantity.format(Number(receipt.quantity)) }}
                    </span>
                    <span
                        v-if="receipt.total_cost !== null"
                        class="tabular-nums"
                    >
                        {{ money.format(Number(receipt.total_cost)) }}
                    </span>
                    <span class="text-muted-foreground">
                        {{ receipt.notes || '—' }}
                    </span>
                </div>
            </div>
        </section>

        <section
            v-if="
                transfer.can_record_discrepancy &&
                can_manage_discrepancy &&
                receivableItems.length
            "
            class="rounded-2xl border border-amber-500/20 bg-amber-500/5 p-5 shadow-sm sm:p-6"
        >
            <h2
                class="mb-3 flex items-center gap-2 text-sm font-black text-amber-800"
            >
                <CircleAlert class="size-4" />
                ثبت مغایرت باقی‌مانده
            </h2>
            <form class="space-y-3" @submit.prevent="submitDiscrepancy">
                <div class="grid gap-3 sm:grid-cols-2">
                    <div class="grid gap-2">
                        <Label>تاریخ مغایرت</Label>
                        <JalaliDatePicker
                            v-model="discrepancyForm.discrepancy_date"
                            required
                        />
                    </div>
                    <div class="grid gap-2 sm:col-span-2">
                        <Label>دلیل مغایرت *</Label>
                        <textarea
                            v-model="discrepancyForm.reason"
                            rows="2"
                            class="w-full rounded-xl border bg-background px-3 py-2 text-sm"
                            placeholder="حداقل ۱۰ نویسه؛ علت کمبود یا مغایرت را توضیح دهید."
                        />
                        <InputError :message="discrepancyForm.errors.reason" />
                    </div>
                </div>
                <div
                    v-if="discrepancyError"
                    class="rounded-xl bg-red-500/10 p-3 text-xs text-red-700"
                >
                    {{ discrepancyError }}
                </div>
                <Button
                    type="submit"
                    variant="outline"
                    class="h-10 rounded-xl border-amber-500/30 text-amber-800"
                    :disabled="discrepancyForm.processing"
                >
                    ثبت مغایرت و بستن باقی‌مانده
                </Button>
            </form>
        </section>

        <section
            v-if="transfer.discrepancies.length"
            class="rounded-2xl border border-red-500/20 bg-red-500/5 p-5 text-xs sm:p-6"
        >
            <h2 class="mb-3 font-black text-red-800">مغایرت‌های ثبت‌شده</h2>
            <div
                v-for="(row, index) in transfer.discrepancies"
                :key="index"
                class="rounded-xl border border-red-500/15 bg-card px-3 py-2"
            >
                <p class="font-semibold">
                    مقدار {{ row.quantity }}
                    <span v-if="row.total_cost !== null">
                        — ارزش {{ money.format(Number(row.total_cost)) }}
                    </span>
                </p>
                <p class="mt-1 text-muted-foreground">{{ row.reason }}</p>
            </div>
        </section>

        <section
            v-if="transfer.status === 'reversed'"
            class="rounded-2xl border border-red-500/20 bg-red-500/5 p-5 text-sm sm:p-6"
        >
            <h2 class="flex items-center gap-2 font-black text-red-800">
                <CircleAlert class="size-4" /> این انتقال ابطال شده است
            </h2>
            <p class="mt-2 text-xs text-muted-foreground">
                تاریخ ابطال:
                {{
                    transfer.reversed_at
                        ? formatDate(transfer.reversed_at.slice(0, 10))
                        : '—'
                }}
                <span v-if="transfer.reversal_journal_entry_id">
                    — سند معکوس:
                    {{ transfer.reversal_journal_entry_id }}
                </span>
            </p>
        </section>

        <section
            v-else-if="reversalPending || canApproveReversal"
            class="rounded-2xl border border-orange-500/20 bg-orange-500/5 p-5 text-xs sm:p-6"
        >
            <h2
                class="mb-2 flex items-center gap-2 text-sm font-black text-orange-800"
            >
                <CircleAlert class="size-4" /> ابطال کنترل‌شدهٔ انتقال
            </h2>
            <p class="text-muted-foreground">
                ابطال پس از ارسال فقط با تأیید مدیر شعبهٔ مبدأ و مقصد و از طریق
                سند معکوس انجام می‌شود. تا زمانی که کالا در مقصد مصرف نشده باشد
                قابل اجرا است.
            </p>
            <div class="mt-3 grid gap-2 sm:grid-cols-2">
                <div class="rounded-xl border bg-card px-3 py-2">
                    <p class="font-bold text-muted-foreground">
                        تأیید شعبهٔ مبدأ
                    </p>
                    <p class="mt-1">
                        {{
                            transfer.reversal_source_approved_at
                                ? `${transfer.reversal_source_approved_by ?? 'مدیر'} — ${formatDate(transfer.reversal_source_approved_at.slice(0, 10))}`
                                : 'در انتظار'
                        }}
                    </p>
                </div>
                <div class="rounded-xl border bg-card px-3 py-2">
                    <p class="font-bold text-muted-foreground">
                        تأیید شعبهٔ مقصد
                    </p>
                    <p class="mt-1">
                        {{
                            transfer.reversal_destination_approved_at
                                ? `${transfer.reversal_destination_approved_by ?? 'مدیر'} — ${formatDate(transfer.reversal_destination_approved_at.slice(0, 10))}`
                                : 'در انتظار'
                        }}
                    </p>
                </div>
            </div>
            <p
                v-if="transfer.reversal_reason"
                class="mt-3 rounded-xl bg-card px-3 py-2"
            >
                <span class="font-bold">دلیل: </span>
                {{ transfer.reversal_reason }}
            </p>
            <p
                v-if="
                    transfer.reversal_source_approved_at &&
                    transfer.reversal_destination_approved_at
                "
                class="mt-3 rounded-xl bg-emerald-500/10 px-3 py-2 text-emerald-800"
            >
                هر دو شعبه تأیید کرده‌اند؛ سند معکوس در حال ثبت است.
            </p>
            <form
                v-if="canApproveReversal"
                class="mt-3 space-y-2"
                @submit.prevent="submitReversal"
            >
                <textarea
                    v-model="reversalForm.reason"
                    rows="2"
                    class="w-full rounded-xl border bg-background px-3 py-2 text-sm"
                    :readonly="reversalPending"
                    placeholder="دلیل ابطال (حداقل ۱۰ نویسه)"
                />
                <InputError :message="reversalForm.errors.reason" />
                <div
                    v-if="reversalError"
                    class="rounded-xl bg-red-500/10 p-3 text-red-700"
                >
                    {{ reversalError }}
                </div>
                <Button
                    type="submit"
                    variant="outline"
                    class="rounded-xl border-orange-500/30 text-orange-800"
                    :disabled="reversalForm.processing"
                >
                    {{
                        reversalPending
                            ? 'تأیید ابطال از این شعبه'
                            : 'درخواست و تأیید ابطال از این شعبه'
                    }}
                </Button>
            </form>
            <p
                v-else-if="reversalPending && transfer.active_branch_side"
                class="mt-3 font-semibold text-orange-800"
            >
                تأیید این شعبه ثبت شده است؛ تأیید شعبهٔ دیگر لازم است.
            </p>
            <p
                v-else-if="reversalPending"
                class="mt-3 font-semibold text-orange-800"
            >
                برای ثبت تأیید، شعبهٔ فعال را به مبدأ یا مقصد تغییر دهید.
            </p>
        </section>
    </div>
</template>
