<script setup lang="ts">
import { Head, useForm } from '@inertiajs/vue3';
import { BadgeDollarSign, Plus, ReceiptText, Trash2 } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import JalaliDatePicker from '@/components/JalaliDatePicker.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    index as treasuryVouchers,
    store as storeVoucher,
} from '@/routes/treasury-vouchers';

type Kind = 'expense' | 'other_income';
type Settlement = 'cash' | 'accrued';
type AccountOption = { id: number; code: string; name: string };
type TreasuryOption = {
    id: number;
    code: string;
    name: string;
    type: 'cash' | 'bank' | 'card';
    gl_account: { code: string; name: string };
};
type PartyOption = { id: number; code: string; name: string };
type CenterOption = { id: number; code: string; name: string };
type VoucherLine = {
    row_id: string;
    account_id: string;
    description: string;
    amount: string;
    tax_rate: string;
    cost_center_id: string;
    profit_center_id: string;
};
type VoucherRow = {
    id: number;
    document_number: string;
    voucher_date: string;
    kind: Kind;
    settlement_type: Settlement;
    subtotal: string;
    tax_total: string;
    total: string;
    reference: string | null;
    description: string | null;
    entry_number: string | null;
    treasury_name: string | null;
    party_name: string | null;
    lines_count: number;
    account_names: string[];
};

const props = defineProps<{
    defaults: { voucher_date: string; submission_token: string };
    fiscal_year: { title: string; starts_on: string; ends_on: string };
    branch: { id: number; name: string };
    treasury_accounts: TreasuryOption[];
    parties: PartyOption[];
    expense_accounts: AccountOption[];
    income_accounts: AccountOption[];
    cost_centers: CenterOption[];
    profit_centers: CenterOption[];
    vouchers: VoucherRow[];
}>();

const kind = ref<Kind>('expense');
const settlement = ref<Settlement>('cash');
const voucherDate = ref(props.defaults.voucher_date);
const treasuryAccountId = ref('');
const partyId = ref('');
const clientError = ref('');

const newLine = (): VoucherLine => ({
    row_id: crypto.randomUUID(),
    account_id: '',
    description: '',
    amount: '',
    tax_rate: '0',
    cost_center_id: '',
    profit_center_id: '',
});

const form = useForm({
    submission_token: props.defaults.submission_token,
    voucher_date: props.defaults.voucher_date,
    treasury_account_id: '',
    party_id: '',
    reference: '',
    description: '',
    lines: [newLine()] as VoucherLine[],
});

const money = new Intl.NumberFormat('fa-IR', {
    minimumFractionDigits: 0,
    maximumFractionDigits: 2,
});
const fieldError = (key: string) =>
    (form.errors as Record<string, string>)[key];
const lineError = (index: number, field: string) =>
    fieldError(`lines.${index}.${field}`);

const accountOptions = computed(() =>
    kind.value === 'expense' ? props.expense_accounts : props.income_accounts,
);
const isCash = computed(() => settlement.value === 'cash');
const needsParty = computed(
    () => kind.value === 'other_income' && settlement.value === 'accrued',
);

const kindLabel: Record<Kind, string> = {
    expense: 'هزینه',
    other_income: 'سایر درآمد',
};
const settlementLabel: Record<Settlement, string> = {
    cash: 'نقدی / بانکی',
    accrued: 'تعهدی',
};

const lineTax = (line: VoucherLine) =>
    (Number(line.amount || 0) * Number(line.tax_rate || 0)) / 100;
const lineTotal = (line: VoucherLine) =>
    Number(line.amount || 0) + lineTax(line);
const subtotal = computed(() =>
    form.lines.reduce((sum, line) => sum + Number(line.amount || 0), 0),
);
const taxTotal = computed(() =>
    form.lines.reduce((sum, line) => sum + lineTax(line), 0),
);
const total = computed(() => subtotal.value + taxTotal.value);

const addLine = () => {
    form.lines.push(newLine());
};

const removeLine = (index: number) => {
    if (form.lines.length <= 1) {
        return;
    }

    form.lines.splice(index, 1);
};

const changeKind = (next: Kind) => {
    if (kind.value === next) {
        return;
    }

    kind.value = next;
    form.lines = [newLine()];
    partyId.value = '';

    if (next === 'expense') {
        settlement.value = 'cash';
    }
};

const changeSettlement = (next: Settlement) => {
    settlement.value = next;

    if (next === 'cash') {
        partyId.value = '';
    } else {
        treasuryAccountId.value = '';
    }
};

watch(voucherDate, (value) => {
    form.voucher_date = value;
});

const submit = () => {
    clientError.value = '';

    if (!form.lines.length) {
        clientError.value = 'حداقل یک ردیف لازم است.';
        return;
    }

    const invalidLine = form.lines.find(
        (line) => !line.account_id || Number(line.amount) <= 0,
    );

    if (invalidLine) {
        clientError.value = 'حساب و مبلغ هر ردیف را کامل کنید.';
        return;
    }

    const invalidTax = form.lines.find(
        (line) =>
            Number(line.tax_rate || 0) < 0 || Number(line.tax_rate || 0) > 100,
    );

    if (invalidTax) {
        clientError.value = 'نرخ مالیات باید بین صفر و صد درصد باشد.';
        return;
    }

    if (isCash.value && !treasuryAccountId.value) {
        clientError.value = 'حساب خزانه را انتخاب کنید.';
        return;
    }

    if (needsParty.value && !partyId.value) {
        clientError.value = 'طرف‌حساب بدهکار را انتخاب کنید.';
        return;
    }

    form.transform((data) => ({
        ...data,
        voucher_date: voucherDate.value,
        kind: kind.value,
        settlement_type: settlement.value,
        treasury_account_id:
            isCash.value && treasuryAccountId.value
                ? Number(treasuryAccountId.value)
                : null,
        party_id:
            needsParty.value && partyId.value ? Number(partyId.value) : null,
        lines: data.lines.map((line) => ({
            account_id: Number(line.account_id),
            description: line.description || null,
            amount: line.amount,
            tax_rate: line.tax_rate || 0,
            cost_center_id: line.cost_center_id
                ? Number(line.cost_center_id)
                : null,
            profit_center_id: line.profit_center_id
                ? Number(line.profit_center_id)
                : null,
        })),
    })).post(storeVoucher().url, {
        preserveScroll: true,
        onSuccess: () => {
            form.reset();
            form.lines = [newLine()];
            form.submission_token = crypto.randomUUID();
            treasuryAccountId.value = '';
            partyId.value = '';
        },
    });
};

defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: 'هزینه و سایر درآمد',
                href: treasuryVouchers(),
            },
        ],
    },
});
</script>

<template>
    <Head title="هزینه و سایر درآمد" />

    <div class="space-y-6 p-4 sm:p-6">
        <div class="flex items-start gap-3">
            <span
                class="flex size-11 shrink-0 items-center justify-center rounded-2xl bg-primary/10 text-primary"
            >
                <ReceiptText class="size-5" />
            </span>
            <div>
                <h1 class="text-lg font-bold">ثبت هزینه و سایر درآمد</h1>
                <p class="mt-1 text-xs text-muted-foreground">
                    سند اختصاصی با حساب دفتر کل، مالیات، مرکز هزینه/سود و تسویهٔ
                    نقدی یا تعهدی.
                </p>
            </div>
        </div>

        <section class="rounded-2xl border bg-card p-5">
            <div class="flex flex-wrap gap-2">
                <Button
                    type="button"
                    :variant="kind === 'expense' ? 'default' : 'outline'"
                    @click="changeKind('expense')"
                >
                    هزینه
                </Button>
                <Button
                    type="button"
                    :variant="kind === 'other_income' ? 'default' : 'outline'"
                    @click="changeKind('other_income')"
                >
                    سایر درآمد
                </Button>
            </div>

            <div class="mt-5 grid gap-4 lg:grid-cols-4">
                <div class="grid gap-1.5">
                    <Label>تاریخ سند</Label>
                    <JalaliDatePicker
                        v-model="voucherDate"
                        :min="fiscal_year.starts_on"
                        :max="fiscal_year.ends_on"
                    />
                    <InputError :message="fieldError('voucher_date')" />
                </div>
                <div class="grid gap-1.5">
                    <Label for="settlement_type">روش تسویه</Label>
                    <select
                        id="settlement_type"
                        :value="settlement"
                        class="h-10 rounded-xl border bg-background px-3 text-sm"
                        @change="
                            changeSettlement(
                                ($event.target as HTMLSelectElement)
                                    .value as Settlement,
                            )
                        "
                    >
                        <option value="cash">نقدی / بانکی</option>
                        <option value="accrued">تعهدی</option>
                    </select>
                    <InputError :message="fieldError('settlement_type')" />
                </div>
                <div v-if="isCash" class="grid gap-1.5">
                    <Label for="treasury_account_id">حساب خزانه</Label>
                    <select
                        id="treasury_account_id"
                        v-model="treasuryAccountId"
                        class="h-10 rounded-xl border bg-background px-3 text-sm"
                    >
                        <option value="">انتخاب کنید</option>
                        <option
                            v-for="account in treasury_accounts"
                            :key="account.id"
                            :value="account.id"
                        >
                            {{ account.name }} — {{ account.gl_account.code }}
                        </option>
                    </select>
                    <InputError :message="fieldError('treasury_account_id')" />
                </div>
                <div v-if="needsParty" class="grid gap-1.5">
                    <Label for="party_id">طرف‌حساب بدهکار</Label>
                    <select
                        id="party_id"
                        v-model="partyId"
                        class="h-10 rounded-xl border bg-background px-3 text-sm"
                    >
                        <option value="">انتخاب کنید</option>
                        <option
                            v-for="party in parties"
                            :key="party.id"
                            :value="party.id"
                        >
                            {{ party.name }} ({{ party.code }})
                        </option>
                    </select>
                    <InputError :message="fieldError('party_id')" />
                </div>
                <div
                    v-if="!isCash && kind === 'expense'"
                    class="grid content-end gap-1.5"
                >
                    <p class="rounded-xl bg-muted/30 px-3 py-2 text-xs">
                        بستانکار:
                        <span class="font-semibold"
                            >هزینه‌های تعهدی (2104)</span
                        >
                    </p>
                </div>
                <div class="grid gap-1.5">
                    <Label for="reference">شماره پیگیری / مرجع</Label>
                    <Input
                        id="reference"
                        v-model="form.reference"
                        dir="ltr"
                        class="text-left"
                        placeholder="اختیاری"
                    />
                    <InputError :message="fieldError('reference')" />
                </div>
                <div class="grid gap-1.5 lg:col-span-2">
                    <Label for="description">توضیحات سند</Label>
                    <Input
                        id="description"
                        v-model="form.description"
                        placeholder="اختیاری"
                    />
                    <InputError :message="fieldError('description')" />
                </div>
            </div>

            <div class="mt-6 flex items-center justify-between">
                <div>
                    <h2 class="text-sm font-bold">ردیف‌های سند</h2>
                    <p class="mt-1 text-xs text-muted-foreground">
                        حساب‌های
                        {{ kind === 'expense' ? 'هزینه' : 'درآمد' }}
                        فعال و معین.
                    </p>
                </div>
                <Button
                    type="button"
                    size="sm"
                    variant="outline"
                    @click="addLine"
                >
                    <Plus class="size-4" />
                    ردیف
                </Button>
            </div>

            <div class="mt-3 overflow-x-auto">
                <table class="w-full min-w-[1180px] text-right text-sm">
                    <thead class="border-b text-xs text-muted-foreground">
                        <tr>
                            <th class="py-2 pl-2">حساب</th>
                            <th class="py-2 pl-2">شرح</th>
                            <th class="py-2 pl-2">مبلغ</th>
                            <th class="py-2 pl-2">مالیات ٪</th>
                            <th class="py-2 pl-2">مالیات</th>
                            <th class="py-2 pl-2">مرکز هزینه</th>
                            <th class="py-2 pl-2">مرکز سود</th>
                            <th class="py-2"></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="(line, index) in form.lines"
                            :key="line.row_id"
                            class="border-b align-top last:border-0"
                        >
                            <td class="py-2 pl-2">
                                <select
                                    v-model="line.account_id"
                                    class="h-9 w-full rounded-lg border bg-background px-2 text-xs"
                                >
                                    <option value="">انتخاب حساب</option>
                                    <option
                                        v-for="account in accountOptions"
                                        :key="account.id"
                                        :value="account.id"
                                    >
                                        {{ account.code }} — {{ account.name }}
                                    </option>
                                </select>
                                <InputError
                                    :message="lineError(index, 'account_id')"
                                />
                            </td>
                            <td class="py-2 pl-2">
                                <Input
                                    v-model="line.description"
                                    class="h-9 text-xs"
                                    placeholder="اختیاری"
                                />
                                <InputError
                                    :message="lineError(index, 'description')"
                                />
                            </td>
                            <td class="py-2 pl-2">
                                <Input
                                    v-model="line.amount"
                                    inputmode="decimal"
                                    dir="ltr"
                                    class="h-9 text-left"
                                />
                                <InputError
                                    :message="lineError(index, 'amount')"
                                />
                            </td>
                            <td class="py-2 pl-2">
                                <Input
                                    v-model="line.tax_rate"
                                    inputmode="decimal"
                                    dir="ltr"
                                    class="h-9 text-left"
                                />
                                <InputError
                                    :message="lineError(index, 'tax_rate')"
                                />
                            </td>
                            <td class="py-2 pl-2 text-xs text-muted-foreground">
                                {{ money.format(lineTax(line)) }}
                            </td>
                            <td class="py-2 pl-2">
                                <select
                                    v-model="line.cost_center_id"
                                    class="h-9 w-full rounded-lg border bg-background px-2 text-xs"
                                >
                                    <option value="">بدون مرکز</option>
                                    <option
                                        v-for="center in cost_centers"
                                        :key="center.id"
                                        :value="center.id"
                                    >
                                        {{ center.code }} — {{ center.name }}
                                    </option>
                                </select>
                            </td>
                            <td class="py-2 pl-2">
                                <select
                                    v-model="line.profit_center_id"
                                    class="h-9 w-full rounded-lg border bg-background px-2 text-xs"
                                >
                                    <option value="">بدون مرکز</option>
                                    <option
                                        v-for="center in profit_centers"
                                        :key="center.id"
                                        :value="center.id"
                                    >
                                        {{ center.code }} — {{ center.name }}
                                    </option>
                                </select>
                            </td>
                            <td class="py-2">
                                <Button
                                    type="button"
                                    size="icon-sm"
                                    variant="ghost"
                                    class="text-red-600"
                                    :disabled="form.lines.length <= 1"
                                    @click="removeLine(index)"
                                >
                                    <Trash2 class="size-4" />
                                </Button>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <div class="mt-4 grid gap-2 border-t pt-4 text-xs sm:grid-cols-3">
                <p>
                    جمع خالص:
                    <span class="font-bold">{{ money.format(subtotal) }}</span>
                </p>
                <p>
                    مالیات:
                    <span class="font-bold">{{ money.format(taxTotal) }}</span>
                </p>
                <p>
                    جمع کل:
                    <span class="font-bold text-foreground">{{
                        money.format(total)
                    }}</span>
                </p>
            </div>

            <div class="mt-4 flex items-center justify-between gap-3">
                <span class="text-xs text-muted-foreground">
                    شعبه: {{ branch.name }} · نوع: {{ kindLabel[kind] }} ·
                    تسویه: {{ settlementLabel[settlement] }}
                </span>
                <Button
                    type="button"
                    :disabled="form.processing"
                    @click="submit"
                >
                    <BadgeDollarSign class="size-4" />
                    ثبت سند
                </Button>
            </div>

            <p
                v-if="clientError || fieldError('voucher')"
                class="mt-3 rounded-xl bg-red-500/10 px-3 py-2 text-xs text-red-700"
            >
                {{ clientError || fieldError('voucher') }}
            </p>
        </section>

        <section class="overflow-hidden rounded-2xl border bg-card">
            <div class="border-b px-4 py-3">
                <h2 class="text-sm font-bold">
                    تاریخچهٔ هزینه‌ها و سایر درآمدها
                </h2>
            </div>
            <div class="overflow-x-auto">
                <table class="w-full min-w-[980px] text-right text-sm">
                    <thead
                        class="border-b bg-muted/30 text-xs text-muted-foreground"
                    >
                        <tr>
                            <th class="px-4 py-3">شماره سند</th>
                            <th class="px-4 py-3">تاریخ</th>
                            <th class="px-4 py-3">نوع</th>
                            <th class="px-4 py-3">تسویه</th>
                            <th class="px-4 py-3">حساب‌ها</th>
                            <th class="px-4 py-3">مبلغ کل</th>
                            <th class="px-4 py-3">سند حسابداری</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="voucher in vouchers"
                            :key="voucher.id"
                            class="border-b last:border-0"
                        >
                            <td class="px-4 py-3 font-mono text-xs" dir="ltr">
                                {{ voucher.document_number }}
                            </td>
                            <td class="px-4 py-3 text-xs">
                                {{ voucher.voucher_date }}
                            </td>
                            <td class="px-4 py-3 text-xs">
                                <span
                                    class="rounded-full px-2 py-1"
                                    :class="
                                        voucher.kind === 'expense'
                                            ? 'bg-amber-500/10 text-amber-700'
                                            : 'bg-emerald-500/10 text-emerald-700'
                                    "
                                >
                                    {{ kindLabel[voucher.kind] }}
                                </span>
                            </td>
                            <td class="px-4 py-3 text-xs">
                                {{ settlementLabel[voucher.settlement_type] }}
                                <span
                                    v-if="voucher.treasury_name"
                                    class="text-muted-foreground"
                                >
                                    · {{ voucher.treasury_name }}
                                </span>
                                <span
                                    v-else-if="voucher.party_name"
                                    class="text-muted-foreground"
                                >
                                    · {{ voucher.party_name }}
                                </span>
                            </td>
                            <td class="px-4 py-3 text-xs">
                                {{ voucher.account_names.join('، ') }}
                                <span
                                    v-if="voucher.lines_count > 1"
                                    class="text-muted-foreground"
                                >
                                    · {{ voucher.lines_count }} ردیف
                                </span>
                            </td>
                            <td class="px-4 py-3 font-semibold">
                                {{ money.format(Number(voucher.total)) }}
                            </td>
                            <td class="px-4 py-3 font-mono text-xs" dir="ltr">
                                {{ voucher.entry_number ?? '—' }}
                            </td>
                        </tr>
                        <tr v-if="!vouchers.length">
                            <td
                                colspan="7"
                                class="px-4 py-8 text-center text-xs text-muted-foreground"
                            >
                                هنوز سندی ثبت نشده است.
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>
    </div>
</template>
