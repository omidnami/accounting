<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import { computed } from 'vue';
import { Plus, Save, Trash2 } from '@lucide/vue';
import JalaliDatePicker from '@/components/JalaliDatePicker.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import {
    index as openingBatches,
    reverse as reverseOpening,
    store as storeOpening,
} from '@/routes/opening-batches';

type LineType = 'gl' | 'party' | 'treasury' | 'inventory';
type FormLine = {
    type: LineType;
    account_id: string;
    party_id: string;
    treasury_account_id: string;
    warehouse_id: string;
    product_id: string;
    quantity: string;
    unit_cost: string;
    debit: string;
    credit: string;
    description: string;
};

const props = defineProps<{
    branch: { id: number; name: string };
    branches: Array<{ id: number; code: string; name: string }>;
    default_scope: 'fiscal_year' | 'branch_inception' | 'warehouse_inception';
    fiscal_year: {
        id: number;
        title: string;
        starts_on: string;
        ends_on: string;
    };
    default_date: string;
    submission_token: string;
    accounts: Array<{ id: number; code: string; name: string; type: string }>;
    parties: Array<{ id: number; code: string; name: string }>;
    treasury_accounts: Array<{
        id: number;
        code: string;
        name: string;
        type: string;
    }>;
    warehouses: Array<{ id: number; name: string }>;
    products: Array<{
        id: number;
        code: string;
        name: string;
        unit: string;
        purchase_price: string;
    }>;
    batches: Array<{
        id: number;
        date: string;
        scope: string;
        status: string;
        lines_count: number;
        entry_number: string | null;
        total: string;
        reconciliation: {
            gl: string;
            subledger: string;
            difference: string;
            inventory_difference: string;
        };
    }>;
}>();

const blankLine = (): FormLine => ({
    type: 'gl',
    account_id: '',
    party_id: '',
    treasury_account_id: '',
    warehouse_id: '',
    product_id: '',
    quantity: '',
    unit_cost: '',
    debit: '0',
    credit: '0',
    description: '',
});

const form = useForm({
    submission_token: props.submission_token,
    branch_id: props.branch.id,
    opening_scope: props.default_scope,
    opening_date: props.default_date,
    notes: '',
    lines: [blankLine(), blankLine()],
});

const openingError = computed(
    () => (form.errors as Record<string, string | undefined>).opening,
);

const addLine = () => {
    if (form.lines.length < 100) {
        form.lines.push(blankLine());
    }
};

const removeLine = (index: number) => {
    if (form.lines.length > 1) {
        form.lines.splice(index, 1);
    }
};

const setProduct = (line: FormLine) => {
    const product = props.products.find(
        (item) => item.id.toString() === line.product_id,
    );

    if (product && !line.unit_cost) {
        line.unit_cost = product.purchase_price;
    }
};

const debitTotal = () =>
    form.lines.reduce((total, line) => total + Number(line.debit || 0), 0);
const creditTotal = () =>
    form.lines.reduce((total, line) => total + Number(line.credit || 0), 0);

const submit = () => {
    form.post(storeOpening().url, { preserveScroll: true });
};
const changeBranch = () => {
    router.get(
        openingBatches().url,
        { branch_id: form.branch_id },
        { preserveScroll: true, preserveState: false },
    );
};

const reverseBatch = (batchId: number) => {
    if (!window.confirm('افتتاحیهٔ واحد ابطال شود؟')) {
        return;
    }

    router.post(reverseOpening(batchId).url, {}, { preserveScroll: true });
};

defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: 'افتتاحیهٔ واحد',
                href: '/opening-batches',
            },
        ],
    },
});
</script>

<template>
    <Head title="افتتاحیهٔ واحد" />

    <div class="space-y-6">
        <Heading
            variant="small"
            title="افتتاحیهٔ واحد"
            description="موجودی نقد، بانک، مطالبات، بدهی‌ها، سرمایه و موجودی انبار را در یک سند متوازن ثبت کنید."
        />

        <section class="rounded-2xl border bg-card p-5 shadow-sm sm:p-6">
            <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                <label class="space-y-1.5">
                    <span class="text-xs font-semibold">تاریخ افتتاحیه</span>
                    <JalaliDatePicker
                        v-model="form.opening_date"
                        :min="fiscal_year.starts_on"
                        :max="fiscal_year.ends_on"
                        required
                    />
                    <InputError :message="form.errors.opening_date" />
                </label>
                <label class="space-y-1.5">
                    <span class="text-xs font-semibold">نوع افتتاحیه</span>
                    <select
                        v-model="form.opening_scope"
                        class="h-10 w-full rounded-xl border bg-background px-3 text-sm"
                    >
                        <option value="fiscal_year">افتتاحیهٔ سال مالی</option>
                        <option value="branch_inception">تأسیس شعبه</option>
                        <option value="warehouse_inception">تأسیس انبار</option>
                    </select>
                </label>
                <label class="space-y-1.5">
                    <span class="text-xs font-semibold">شعبه</span>
                    <select
                        v-model="form.branch_id"
                        class="h-10 w-full rounded-xl border bg-background px-3 text-sm"
                        @change="changeBranch"
                    >
                        <option
                            v-for="item in branches"
                            :key="item.id"
                            :value="item.id"
                        >
                            {{ item.name }} — {{ item.code }}
                        </option>
                    </select>
                </label>
                <div class="space-y-1.5">
                    <span class="text-xs font-semibold">سال مالی</span>
                    <div
                        class="flex h-10 items-center rounded-xl border bg-muted/30 px-3 text-sm"
                    >
                        {{ fiscal_year.title }}
                    </div>
                </div>
            </div>

            <label class="mt-4 block space-y-1.5">
                <span class="text-xs font-semibold">یادداشت</span>
                <input
                    v-model="form.notes"
                    maxlength="2000"
                    class="h-10 w-full rounded-xl border bg-background px-3 text-sm"
                    placeholder="توضیح اختیاری"
                />
                <InputError :message="form.errors.notes" />
            </label>
        </section>

        <section class="rounded-2xl border bg-card p-5 shadow-sm sm:p-6">
            <div class="flex items-center justify-between">
                <h2 class="text-sm font-bold">ردیف‌های افتتاحیه</h2>
                <Button type="button" variant="outline" @click="addLine">
                    <Plus class="size-4" /> ردیف جدید
                </Button>
            </div>

            <div class="mt-4 space-y-3">
                <div
                    v-for="(line, index) in form.lines"
                    :key="index"
                    class="rounded-xl border bg-muted/15 p-3"
                >
                    <div class="grid gap-3 lg:grid-cols-4">
                        <label class="space-y-1">
                            <span
                                class="text-[10px] font-semibold text-muted-foreground"
                                >نوع ردیف</span
                            >
                            <select
                                v-model="line.type"
                                class="h-9 w-full rounded-lg border bg-background px-2 text-xs"
                            >
                                <option value="gl">حساب عادی</option>
                                <option value="party">طرف‌حساب</option>
                                <option value="treasury">خزانه</option>
                                <option value="inventory">موجودی انبار</option>
                            </select>
                        </label>

                        <label
                            v-if="line.type === 'gl' || line.type === 'party'"
                            class="space-y-1"
                        >
                            <span
                                class="text-[10px] font-semibold text-muted-foreground"
                                >حساب</span
                            >
                            <select
                                v-model="line.account_id"
                                class="h-9 w-full rounded-lg border bg-background px-2 text-xs"
                            >
                                <option value="">انتخاب حساب</option>
                                <option
                                    v-for="account in accounts"
                                    :key="account.id"
                                    :value="account.id.toString()"
                                >
                                    {{ account.code }} — {{ account.name }}
                                </option>
                            </select>
                            <InputError
                                :message="
                                    (form.errors as any)[
                                        `lines.${index}.account_id`
                                    ]
                                "
                            />
                        </label>

                        <label v-if="line.type === 'party'" class="space-y-1">
                            <span
                                class="text-[10px] font-semibold text-muted-foreground"
                                >طرف‌حساب</span
                            >
                            <select
                                v-model="line.party_id"
                                class="h-9 w-full rounded-lg border bg-background px-2 text-xs"
                            >
                                <option value="">انتخاب طرف‌حساب</option>
                                <option
                                    v-for="party in parties"
                                    :key="party.id"
                                    :value="party.id.toString()"
                                >
                                    {{ party.name }} — {{ party.code }}
                                </option>
                            </select>
                        </label>

                        <label
                            v-if="line.type === 'treasury'"
                            class="space-y-1"
                        >
                            <span
                                class="text-[10px] font-semibold text-muted-foreground"
                                >حساب خزانه</span
                            >
                            <select
                                v-model="line.treasury_account_id"
                                class="h-9 w-full rounded-lg border bg-background px-2 text-xs"
                            >
                                <option value="">انتخاب خزانه</option>
                                <option
                                    v-for="account in treasury_accounts"
                                    :key="account.id"
                                    :value="account.id.toString()"
                                >
                                    {{ account.name }} — {{ account.code }}
                                </option>
                            </select>
                        </label>

                        <template v-if="line.type === 'inventory'">
                            <label class="space-y-1">
                                <span
                                    class="text-[10px] font-semibold text-muted-foreground"
                                    >انبار</span
                                >
                                <select
                                    v-model="line.warehouse_id"
                                    class="h-9 w-full rounded-lg border bg-background px-2 text-xs"
                                >
                                    <option value="">انتخاب انبار</option>
                                    <option
                                        v-for="warehouse in warehouses"
                                        :key="warehouse.id"
                                        :value="warehouse.id.toString()"
                                    >
                                        {{ warehouse.name }}
                                    </option>
                                </select>
                            </label>
                            <label class="space-y-1">
                                <span
                                    class="text-[10px] font-semibold text-muted-foreground"
                                    >کالا</span
                                >
                                <select
                                    v-model="line.product_id"
                                    class="h-9 w-full rounded-lg border bg-background px-2 text-xs"
                                    @change="setProduct(line)"
                                >
                                    <option value="">انتخاب کالا</option>
                                    <option
                                        v-for="product in products"
                                        :key="product.id"
                                        :value="product.id.toString()"
                                    >
                                        {{ product.code }} — {{ product.name }}
                                    </option>
                                </select>
                            </label>
                            <label class="space-y-1">
                                <span
                                    class="text-[10px] font-semibold text-muted-foreground"
                                    >مقدار</span
                                >
                                <input
                                    v-model="line.quantity"
                                    inputmode="decimal"
                                    class="h-9 w-full rounded-lg border bg-background px-2 text-left text-xs tabular-nums"
                                />
                            </label>
                            <label class="space-y-1">
                                <span
                                    class="text-[10px] font-semibold text-muted-foreground"
                                    >بهای واحد</span
                                >
                                <input
                                    v-model="line.unit_cost"
                                    inputmode="decimal"
                                    class="h-9 w-full rounded-lg border bg-background px-2 text-left text-xs tabular-nums"
                                />
                            </label>
                        </template>

                        <label
                            v-if="line.type !== 'inventory'"
                            class="space-y-1"
                        >
                            <span
                                class="text-[10px] font-semibold text-muted-foreground"
                                >بدهکار</span
                            >
                            <input
                                v-model="line.debit"
                                inputmode="decimal"
                                class="h-9 w-full rounded-lg border bg-background px-2 text-left text-xs tabular-nums"
                            />
                        </label>
                        <label
                            v-if="line.type !== 'inventory'"
                            class="space-y-1"
                        >
                            <span
                                class="text-[10px] font-semibold text-muted-foreground"
                                >بستانکار</span
                            >
                            <input
                                v-model="line.credit"
                                inputmode="decimal"
                                class="h-9 w-full rounded-lg border bg-background px-2 text-left text-xs tabular-nums"
                            />
                        </label>
                        <label class="space-y-1">
                            <span
                                class="text-[10px] font-semibold text-muted-foreground"
                                >شرح</span
                            >
                            <input
                                v-model="line.description"
                                maxlength="500"
                                class="h-9 w-full rounded-lg border bg-background px-2 text-xs"
                            />
                        </label>
                    </div>

                    <div class="mt-2 flex justify-end">
                        <Button
                            type="button"
                            variant="ghost"
                            size="sm"
                            class="text-red-600"
                            :disabled="form.lines.length <= 1"
                            @click="removeLine(index)"
                        >
                            <Trash2 class="size-3.5" /> حذف ردیف
                        </Button>
                    </div>
                </div>
            </div>

            <div
                class="mt-5 flex flex-wrap items-center justify-between gap-3 border-t pt-4"
            >
                <div class="text-xs">
                    جمع بدهکار:
                    <span class="font-bold tabular-nums">{{
                        debitTotal().toLocaleString('fa-IR')
                    }}</span>
                    · جمع بستانکار:
                    <span class="font-bold tabular-nums">{{
                        creditTotal().toLocaleString('fa-IR')
                    }}</span>
                </div>
                <Button
                    type="button"
                    :disabled="form.processing"
                    @click="submit"
                >
                    <Save class="size-4" /> ثبت افتتاحیه
                </Button>
            </div>

            <InputError class="mt-3" :message="openingError" />
        </section>

        <section class="overflow-hidden rounded-2xl border bg-card shadow-sm">
            <div class="border-b px-5 py-4">
                <h2 class="text-sm font-bold">افتتاحیه‌های اخیر</h2>
            </div>
            <div class="overflow-x-auto">
                <table class="w-full text-xs">
                    <thead class="bg-muted/40 text-muted-foreground">
                        <tr>
                            <th class="px-3 py-2 text-right">تاریخ</th>
                            <th class="px-3 py-2 text-right">نوع</th>
                            <th class="px-3 py-2 text-right">شماره سند</th>
                            <th class="px-3 py-2 text-center">ردیف</th>
                            <th class="px-3 py-2 text-left">جمع</th>
                            <th class="px-3 py-2 text-center">وضعیت</th>
                            <th class="px-3 py-2 text-left">اختلاف</th>
                            <th class="px-3 py-2"></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y">
                        <tr v-for="batch in batches" :key="batch.id">
                            <td class="px-3 py-2">{{ batch.date }}</td>
                            <td class="px-3 py-2 text-[10px]">
                                {{
                                    batch.scope === 'branch_inception'
                                        ? 'تأسیس شعبه'
                                        : batch.scope === 'warehouse_inception'
                                          ? 'تأسیس انبار'
                                          : 'سال مالی'
                                }}
                            </td>
                            <td class="px-3 py-2 font-mono">
                                {{ batch.entry_number ?? '—' }}
                            </td>
                            <td class="px-3 py-2 text-center">
                                {{ batch.lines_count }}
                            </td>
                            <td class="px-3 py-2 text-left tabular-nums">
                                {{ batch.total }}
                            </td>
                            <td class="px-3 py-2 text-center">
                                {{ batch.status }}
                            </td>
                            <td class="px-3 py-2 text-left tabular-nums">
                                {{ batch.reconciliation.difference }}
                            </td>
                            <td class="px-3 py-2 text-left">
                                <Button
                                    v-if="batch.status === 'posted'"
                                    type="button"
                                    variant="ghost"
                                    size="sm"
                                    class="text-red-600"
                                    @click="reverseBatch(batch.id)"
                                >
                                    ابطال
                                </Button>
                            </td>
                        </tr>
                        <tr v-if="batches.length === 0">
                            <td
                                colspan="8"
                                class="px-4 py-8 text-center text-muted-foreground"
                            >
                                هنوز افتتاحیه واحدی ثبت نشده است.
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>
    </div>
</template>
