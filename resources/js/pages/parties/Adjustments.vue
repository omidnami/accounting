<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import { ArrowRight, Scale, X } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import JalaliDatePicker from '@/components/JalaliDatePicker.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { index as partiesIndex } from '@/routes/parties';
import {
    index as partyAdjustments,
    reverse as reverseAdjustment,
    store as storeAdjustment,
} from '@/routes/party-adjustments';

type PartyOption = {
    id: number;
    code: string;
    name: string;
    has_customer: boolean;
    has_supplier: boolean;
};
type AccountOption = { id: number; code: string; name: string };
type EffectOption = { value: string; label: string; receivable: boolean };
type AdjustmentRow = {
    id: number;
    document_number: string;
    adjustment_date: string;
    party: { code: string | null; name: string | null };
    effect: string;
    effect_label: string;
    gl_account: { code: string | null; name: string | null };
    amount: string;
    reason: string;
    status: string;
    entry_number: string | null;
    reversal_entry_number: string | null;
};

const props = defineProps<{
    defaults: { adjustment_date: string; submission_token: string };
    fiscal_year: { title: string; starts_on: string; ends_on: string };
    branch: { id: number; name: string };
    parties: PartyOption[];
    gl_accounts: AccountOption[];
    effects: EffectOption[];
    adjustments: AdjustmentRow[];
}>();

const effect = ref('increase_receivable');
const partyId = ref('');
const glAccountId = ref('');
const adjustmentDate = ref(props.defaults.adjustment_date);
const selected = ref<AdjustmentRow | null>(null);
const clientError = ref('');
const reversalError = ref('');

const form = useForm({
    submission_token: props.defaults.submission_token,
    adjustment_date: props.defaults.adjustment_date,
    party_id: '',
    effect: 'increase_receivable',
    gl_account_id: '',
    amount: '',
    reason: '',
});

const reverseForm = useForm({ reason: '' });

const money = new Intl.NumberFormat('fa-IR', {
    minimumFractionDigits: 0,
    maximumFractionDigits: 2,
});
const fieldError = (key: string) =>
    (form.errors as Record<string, string>)[key];
const selectedEffect = computed(
    () => props.effects.find((item) => item.value === effect.value) ?? null,
);
const availableParties = computed(() =>
    props.parties.filter((party) =>
        selectedEffect.value?.receivable
            ? party.has_customer
            : party.has_supplier,
    ),
);
const effectLabel = (value: string) =>
    props.effects.find((item) => item.value === value)?.label ?? value;
const statusLabel = (status: string) =>
    status === 'reversed' ? 'ابطال‌شده' : 'ثبت‌شده';

watch(adjustmentDate, (value) => {
    form.adjustment_date = value;
});

watch(effect, (value) => {
    form.effect = value;
    partyId.value = '';
});

const submit = () => {
    clientError.value = '';

    if (!partyId.value) {
        clientError.value = 'طرف‌حساب را انتخاب کنید.';
        return;
    }

    if (!glAccountId.value) {
        clientError.value = 'حساب تعدیل را انتخاب کنید.';
        return;
    }

    if (Number(form.amount) <= 0) {
        clientError.value = 'مبلغ تعدیل باید بزرگ‌تر از صفر باشد.';
        return;
    }

    if (form.reason.trim().length < 3) {
        clientError.value = 'دلیل تعدیل را وارد کنید.';
        return;
    }

    form.transform((data) => ({
        ...data,
        adjustment_date: adjustmentDate.value,
        party_id: Number(partyId.value),
        effect: effect.value,
        gl_account_id: Number(glAccountId.value),
    })).post(storeAdjustment().url, {
        preserveScroll: true,
        onSuccess: () => {
            form.reset();
            form.submission_token = crypto.randomUUID();
            partyId.value = '';
            glAccountId.value = '';
        },
        onError: () => {
            clientError.value = fieldError('adjustment') ?? '';
        },
    });
};

const selectForReversal = (row: AdjustmentRow) => {
    if (row.status !== 'posted') {
        return;
    }

    selected.value = row;
    reverseForm.reset();
    reversalError.value = '';
};

const clearReversal = () => {
    selected.value = null;
    reverseForm.reset();
};

const submitReversal = () => {
    if (!selected.value) {
        return;
    }

    reversalError.value = '';

    if (reverseForm.reason.trim().length < 3) {
        reversalError.value = 'دلیل ابطال را وارد کنید.';
        return;
    }

    reverseForm.post(reverseAdjustment(selected.value.id).url, {
        preserveScroll: true,
        onSuccess: () => {
            selected.value = null;
            reverseForm.reset();
        },
        onError: () => {
            reversalError.value =
                (reverseForm.errors as Record<string, string>).reversal ?? '';
        },
    });
};

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'طرف‌حساب‌ها', href: partiesIndex() },
            { title: 'تعدیل طرف‌حساب', href: partyAdjustments() },
        ],
    },
});
</script>

<template>
    <Head title="تعدیل طرف‌حساب" />

    <div class="mx-auto w-full max-w-7xl flex-1 space-y-6 p-4 sm:p-6 lg:p-8">
        <section
            class="relative overflow-hidden rounded-3xl border border-primary/10 bg-[linear-gradient(135deg,hsl(var(--card))_0%,hsl(var(--primary)/.09)_100%)] p-6 sm:p-8"
        >
            <div
                class="relative flex flex-col justify-between gap-5 md:flex-row md:items-end"
            >
                <div>
                    <div class="mb-3 flex items-center gap-2 text-primary">
                        <Scale class="size-5" />
                        <span class="text-xs font-bold"
                            >تعدیل مانده طرف‌حساب</span
                        >
                    </div>
                    <h1 class="text-2xl font-black tracking-tight sm:text-3xl">
                        اصلاح کنترل‌شده AR / AP
                    </h1>
                    <p
                        class="mt-2 max-w-2xl text-sm leading-7 text-muted-foreground"
                    >
                        سند فقط مانده طرف‌حساب را تعدیل می‌کند و فاکتور یا
                        Outstanding را تغییر نمی‌دهد. دلیل و مجوز الزامی است.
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
            <div class="grid gap-4 lg:grid-cols-4">
                <div class="grid gap-1.5">
                    <Label>تاریخ تعدیل</Label>
                    <JalaliDatePicker
                        v-model="adjustmentDate"
                        :min="fiscal_year.starts_on"
                        :max="fiscal_year.ends_on"
                    />
                    <InputError :message="fieldError('adjustment_date')" />
                </div>
                <div class="grid gap-1.5">
                    <Label for="effect">نوع تعدیل</Label>
                    <select
                        id="effect"
                        v-model="effect"
                        class="h-10 rounded-xl border bg-background px-3 text-sm"
                    >
                        <option
                            v-for="item in effects"
                            :key="item.value"
                            :value="item.value"
                        >
                            {{ item.label }}
                        </option>
                    </select>
                    <InputError :message="fieldError('effect')" />
                </div>
                <div class="grid gap-1.5">
                    <Label for="party_id">طرف‌حساب</Label>
                    <select
                        id="party_id"
                        v-model="partyId"
                        class="h-10 rounded-xl border bg-background px-3 text-sm"
                    >
                        <option value="">انتخاب کنید</option>
                        <option
                            v-for="party in availableParties"
                            :key="party.id"
                            :value="party.id"
                        >
                            {{ party.name }} ({{ party.code }})
                        </option>
                    </select>
                    <p
                        v-if="!availableParties.length"
                        class="text-xs text-red-600"
                    >
                        طرف‌حساب با نقش مناسب برای این نوع تعدیل وجود ندارد.
                    </p>
                    <InputError :message="fieldError('party_id')" />
                </div>
                <div class="grid gap-1.5">
                    <Label for="gl_account_id">حساب تعدیل</Label>
                    <select
                        id="gl_account_id"
                        v-model="glAccountId"
                        class="h-10 rounded-xl border bg-background px-3 text-sm"
                    >
                        <option value="">انتخاب کنید</option>
                        <option
                            v-for="account in gl_accounts"
                            :key="account.id"
                            :value="account.id"
                        >
                            {{ account.code }} — {{ account.name }}
                        </option>
                    </select>
                    <InputError :message="fieldError('gl_account_id')" />
                </div>
                <div class="grid gap-1.5">
                    <Label for="amount">مبلغ</Label>
                    <Input
                        id="amount"
                        v-model="form.amount"
                        inputmode="decimal"
                        dir="ltr"
                        class="text-left"
                        placeholder="0"
                    />
                    <InputError :message="fieldError('amount')" />
                </div>
                <div class="grid gap-1.5 lg:col-span-3">
                    <Label for="reason">دلیل تعدیل</Label>
                    <Input
                        id="reason"
                        v-model="form.reason"
                        placeholder="مثلاً اصلاح مانده افتتاحیه یا اشتباه صورتحساب"
                    />
                    <InputError :message="fieldError('reason')" />
                </div>
            </div>

            <div class="mt-4 flex items-center justify-between gap-3">
                <p class="text-xs text-muted-foreground">
                    شعبه: {{ branch.name }} · فقط یک طرف‌حساب و یک مبلغ
                </p>
                <Button
                    type="button"
                    :disabled="form.processing"
                    @click="submit"
                >
                    ثبت تعدیل
                </Button>
            </div>
            <p
                v-if="clientError || fieldError('adjustment')"
                class="mt-3 rounded-xl bg-red-500/10 px-3 py-2 text-xs text-red-700"
            >
                {{ clientError || fieldError('adjustment') }}
            </p>
        </section>

        <section
            v-if="selected"
            class="rounded-2xl border border-amber-500/30 bg-amber-500/5 p-5"
        >
            <div class="flex items-start justify-between gap-3">
                <div>
                    <h2 class="text-sm font-bold">
                        ابطال تعدیل {{ selected.document_number }}
                    </h2>
                    <p class="mt-1 text-xs text-muted-foreground">
                        {{ selected.party.name }} ·
                        {{ money.format(Number(selected.amount)) }}
                    </p>
                </div>
                <Button
                    type="button"
                    size="icon-sm"
                    variant="ghost"
                    @click="clearReversal"
                >
                    <X class="size-4" />
                </Button>
            </div>
            <div class="mt-4 grid gap-2">
                <label class="grid gap-1.5 text-xs font-medium">
                    دلیل ابطال
                    <textarea
                        v-model="reverseForm.reason"
                        rows="3"
                        class="rounded-xl border bg-background px-3 py-2 text-sm outline-none focus:border-ring focus:ring-3 focus:ring-ring/20"
                    />
                </label>
                <p
                    v-if="reversalError"
                    class="rounded-xl bg-red-500/10 px-3 py-2 text-xs text-red-700"
                >
                    {{ reversalError }}
                </p>
                <div class="flex justify-end gap-2">
                    <Button
                        type="button"
                        variant="outline"
                        @click="clearReversal"
                    >
                        انصراف
                    </Button>
                    <Button
                        type="button"
                        variant="destructive"
                        :disabled="reverseForm.processing"
                        @click="submitReversal"
                    >
                        ثبت ابطال
                    </Button>
                </div>
            </div>
        </section>

        <section class="overflow-hidden rounded-2xl border bg-card">
            <div class="border-b px-4 py-3">
                <h2 class="text-sm font-bold">تاریخچهٔ تعدیل‌های طرف‌حساب</h2>
            </div>
            <div class="overflow-x-auto">
                <table class="w-full min-w-[1000px] text-right text-sm">
                    <thead
                        class="border-b bg-muted/30 text-xs text-muted-foreground"
                    >
                        <tr>
                            <th class="px-4 py-3">شماره</th>
                            <th class="px-4 py-3">تاریخ</th>
                            <th class="px-4 py-3">طرف‌حساب</th>
                            <th class="px-4 py-3">نوع</th>
                            <th class="px-4 py-3">حساب</th>
                            <th class="px-4 py-3">مبلغ</th>
                            <th class="px-4 py-3">وضعیت</th>
                            <th class="px-4 py-3">سند</th>
                            <th class="px-4 py-3"></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="row in adjustments"
                            :key="row.id"
                            class="border-b last:border-0"
                        >
                            <td class="px-4 py-3 font-mono text-xs" dir="ltr">
                                {{ row.document_number }}
                            </td>
                            <td class="px-4 py-3 text-xs">
                                {{ row.adjustment_date }}
                            </td>
                            <td class="px-4 py-3 text-xs">
                                {{ row.party.name }}
                            </td>
                            <td class="px-4 py-3 text-xs">
                                {{ effectLabel(row.effect) }}
                            </td>
                            <td class="px-4 py-3 text-xs">
                                {{ row.gl_account.code }} —
                                {{ row.gl_account.name }}
                            </td>
                            <td class="px-4 py-3 font-semibold">
                                {{ money.format(Number(row.amount)) }}
                            </td>
                            <td class="px-4 py-3 text-xs">
                                <span
                                    class="rounded-full px-2 py-1"
                                    :class="
                                        row.status === 'reversed'
                                            ? 'bg-rose-500/10 text-rose-700'
                                            : 'bg-emerald-500/10 text-emerald-700'
                                    "
                                >
                                    {{ statusLabel(row.status) }}
                                </span>
                            </td>
                            <td class="px-4 py-3 font-mono text-xs" dir="ltr">
                                {{ row.entry_number ?? '—' }}
                                <span
                                    v-if="row.reversal_entry_number"
                                    class="text-muted-foreground"
                                >
                                    / {{ row.reversal_entry_number }}
                                </span>
                            </td>
                            <td class="px-4 py-3 text-left">
                                <Button
                                    v-if="row.status === 'posted'"
                                    type="button"
                                    size="sm"
                                    variant="outline"
                                    @click="selectForReversal(row)"
                                >
                                    ابطال
                                </Button>
                                <span
                                    v-else
                                    class="text-xs text-muted-foreground"
                                >
                                    ابطال‌شده
                                </span>
                            </td>
                        </tr>
                        <tr v-if="!adjustments.length">
                            <td
                                colspan="9"
                                class="px-4 py-8 text-center text-xs text-muted-foreground"
                            >
                                هنوز تعدیلی ثبت نشده است.
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>
    </div>
</template>
