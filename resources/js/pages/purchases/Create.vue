<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import {
    ArrowRight,
    Check,
    ChevronLeft,
    CircleAlert,
    Plus,
    Search,
    ShoppingBag,
    Trash2,
    Warehouse,
} from '@lucide/vue';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import JalaliDatePicker from '@/components/JalaliDatePicker.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { normalizeNumber } from '@/lib/number';
import { amountNumber, cents, grossCents, taxCents } from '@/lib/decimal';
import lookups from '@/routes/purchases/lookups';
import {
    index as purchasesIndex,
    store as storePurchase,
    update as updatePurchase,
} from '@/routes/purchases';

type SupplierOption = {
    id: number;
    code: string;
    name: string;
    phone: string | null;
    payment_terms: string | null;
    lead_time_days: number | null;
};
type UnitOption = {
    id: number;
    code: string;
    name: string;
    is_base: boolean;
    conversion_factor_to_base: string;
};
type ProductOption = {
    id: number;
    code: string;
    name: string;
    unit: string;
    units: UnitOption[];
    purchase_price: string;
    tax_rate: string;
    stock_quantity: string;
    track_batches: boolean;
    track_serials: boolean;
};
type Line = {
    row_id: string;
    product_id: number;
    code: string;
    name: string;
    unit: string;
    units: UnitOption[];
    unit_of_measure_id: number | null;
    unit_factor: string;
    base_unit: string;
    stock_quantity: string;
    quantity: string;
    unit_price: string;
    discount_amount: string;
    tax_rate: string;
    track_batches: boolean;
    track_serials: boolean;
    batch_number: string;
    expiry_date: string;
    serial_numbers_text: string;
};
type AdditionalCost = {
    description: string;
    amount: string;
};
type PurchaseInvoiceItem = {
    id: number;
    product_id: number;
    code: string | null;
    name: string;
    unit: string;
    units: UnitOption[];
    unit_of_measure_id: number | null;
    conversion_factor_snapshot: string;
    base_unit: string;
    quantity: string;
    unit_price: string;
    discount_amount: string;
    tax_rate: string;
    track_batches: boolean;
    track_serials: boolean;
    batch_number: string | null;
    expiry_date: string | null;
    serial_numbers: string[];
};
type PurchaseInvoice = {
    id: number;
    invoice_number: string;
    supplier: SupplierOption;
    notes: string | null;
    currency_id: number | null;
    exchange_rate: string;
    cost_center_id: number | null;
    profit_center_id: number | null;
    items: PurchaseInvoiceItem[];
    additional_costs: AdditionalCost[];
};

const props = defineProps<{
    invoice: PurchaseInvoice | null;
    defaults: {
        invoice_date: string;
        due_date: string;
        warehouse_id: number | null;
        submission_token: string;
        fiscal_year: { title: string; starts_on: string; ends_on: string };
    };
    warehouses: Array<{ id: number; name: string; is_default: boolean }>;
    currencies: Array<{ id: number; code: string; name: string }>;
    base_currency_id: number;
    costCenters: Array<{ id: number; code: string; name: string }>;
    profitCenters: Array<{ id: number; code: string; name: string }>;
}>();

const isEditing = computed(() => props.invoice !== null);
const lineFromInvoice = (item: PurchaseInvoiceItem): Line => ({
    row_id: `invoice-item-${item.id}`,
    product_id: item.product_id,
    code: item.code ?? '',
    name: item.name,
    unit: item.unit,
    units: item.units ?? [],
    unit_of_measure_id: item.unit_of_measure_id,
    unit_factor: item.conversion_factor_snapshot ?? '1',
    base_unit: item.base_unit ?? item.unit,
    stock_quantity: '',
    quantity: item.quantity,
    unit_price: item.unit_price,
    discount_amount: item.discount_amount,
    tax_rate: item.tax_rate,
    track_batches: item.track_batches,
    track_serials: item.track_serials,
    batch_number: item.batch_number ?? '',
    expiry_date: item.expiry_date ?? '',
    serial_numbers_text: item.serial_numbers.join('\n'),
});
const form = useForm({
    submission_token: props.defaults.submission_token,
    supplier_id: props.invoice?.supplier.id.toString() ?? '',
    invoice_date: props.defaults.invoice_date,
    due_date: props.defaults.due_date,
    notes: props.invoice?.notes ?? '',
    currency_id:
        props.invoice?.currency_id?.toString() ??
        props.base_currency_id.toString(),
    exchange_rate: props.invoice?.exchange_rate ?? '1',
    cost_center_id: props.invoice?.cost_center_id?.toString() ?? '',
    profit_center_id: props.invoice?.profit_center_id?.toString() ?? '',
    items: props.invoice?.items.map(lineFromInvoice) ?? [],
    additional_costs:
        props.invoice?.additional_costs.map((cost) => ({ ...cost })) ?? [],
});
watch(
    () => form.invoice_date,
    (value) => {
        if (form.due_date && value && form.due_date < value) {
            form.due_date = '';
        }
    },
);
const warehouseId = ref(props.defaults.warehouse_id?.toString() ?? '');
const selectedSupplier = ref<SupplierOption | null>(
    props.invoice?.supplier ?? null,
);
const supplierSearch = ref('');
const suppliers = ref<SupplierOption[]>([]);
const supplierLoading = ref(false);
const productSearch = ref('');
const products = ref<ProductOption[]>([]);
const productLoading = ref(false);
const error = ref('');
let supplierTimer: ReturnType<typeof setTimeout> | undefined;
let productTimer: ReturnType<typeof setTimeout> | undefined;
let supplierRequest = 0;
let productRequest = 0;

const money = new Intl.NumberFormat('fa-IR');
const quantity = new Intl.NumberFormat('fa-IR', {
    maximumFractionDigits: 3,
});
const grossCentsValue = (line: Line) =>
    grossCents(line.quantity, line.unit_price);
const taxableCents = (line: Line) =>
    grossCentsValue(line) - cents(line.discount_amount || '0');
const taxCentsValue = (line: Line) =>
    taxableCents(line) > 0n
        ? taxCents(taxableCents(line), line.tax_rate || '0')
        : 0n;
const gross = (line: Line) => amountNumber(grossCentsValue(line));
const tax = (line: Line) => amountNumber(taxCentsValue(line));
const lineTotal = (line: Line) =>
    amountNumber(taxableCents(line) + taxCentsValue(line));
const totals = computed(() => {
    const subtotal = form.items.reduce(
        (sum, line) => sum + grossCentsValue(line),
        0n,
    );
    const discount = form.items.reduce(
        (sum, line) => sum + cents(line.discount_amount || '0'),
        0n,
    );
    const taxTotal = form.items.reduce(
        (sum, line) => sum + taxCentsValue(line),
        0n,
    );
    const additional = form.additional_costs.reduce(
        (sum, cost) => sum + cents(cost.amount || '0'),
        0n,
    );

    return {
        subtotal: amountNumber(subtotal),
        discount: amountNumber(discount),
        tax: amountNumber(taxTotal),
        additional: amountNumber(additional),
        total: amountNumber(subtotal - discount + taxTotal + additional),
    };
});

const isForeignCurrency = computed(
    () => Number(form.currency_id) !== props.base_currency_id,
);
const foreignOriginalTotal = computed(() => {
    const rate = parseFloat(form.exchange_rate || '0');
    return isForeignCurrency.value && rate > 0
        ? totals.value.total / rate
        : totals.value.total;
});
const fieldError = (key: string) =>
    (form.errors as Record<string, string>)[key];
const lineError = (index: number, field: string) =>
    (form.errors as Record<string, string>)[`items.${index}.${field}`];

const getJson = async <T>(url: string): Promise<T> => {
    const response = await fetch(url, {
        headers: {
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
        },
        credentials: 'same-origin',
    });

    if (!response.ok) {
        throw new Error('lookup');
    }

    return (await response.json()) as T;
};
const loadSuppliers = async () => {
    const requestId = ++supplierRequest;
    supplierLoading.value = true;

    try {
        const response = await getJson<{ data: SupplierOption[] }>(
            lookups.suppliers.url({
                query: { search: supplierSearch.value.trim() || undefined },
            }),
        );

        if (requestId === supplierRequest) {
            suppliers.value = response.data;
        }
    } finally {
        if (requestId === supplierRequest) {
            supplierLoading.value = false;
        }
    }
};
const loadProducts = async () => {
    if (!warehouseId.value) {
        products.value = [];
        return;
    }

    const requestId = ++productRequest;
    productLoading.value = true;

    try {
        const response = await getJson<{ data: ProductOption[] }>(
            lookups.products.url({
                query: {
                    warehouse_id: Number(warehouseId.value),
                    search: productSearch.value.trim() || undefined,
                },
            }),
        );

        if (requestId === productRequest) {
            products.value = response.data;
        }
    } finally {
        if (requestId === productRequest) {
            productLoading.value = false;
        }
    }
};
watch(supplierSearch, () => {
    if (supplierTimer) clearTimeout(supplierTimer);
    supplierTimer = setTimeout(loadSuppliers, 250);
});
watch(productSearch, () => {
    if (productTimer) clearTimeout(productTimer);
    productTimer = setTimeout(loadProducts, 250);
});
watch(warehouseId, () => {
    form.items = [];
    productSearch.value = '';
    products.value = [];
    void loadProducts();
});
onMounted(() => {
    void loadSuppliers();
    void loadProducts();
});
onBeforeUnmount(() => {
    if (supplierTimer) clearTimeout(supplierTimer);
    if (productTimer) clearTimeout(productTimer);
});

const selectSupplier = (supplier: SupplierOption) => {
    selectedSupplier.value = supplier;
    form.supplier_id = supplier.id.toString();
    supplierSearch.value = '';
    suppliers.value = [];
};
const addProduct = (product: ProductOption) => {
    if (form.items.some((line) => line.product_id === product.id)) return;

    const defaultUnit =
        product.units.find((unit) => unit.is_base) ?? product.units[0] ?? null;

    form.items.push({
        row_id: `${product.id}-${Date.now()}`,
        product_id: product.id,
        code: product.code,
        name: product.name,
        unit: defaultUnit?.name ?? product.unit,
        units: product.units,
        unit_of_measure_id: defaultUnit?.id ?? null,
        unit_factor: defaultUnit?.conversion_factor_to_base ?? '1',
        base_unit: product.unit,
        stock_quantity: product.stock_quantity,
        quantity: '1',
        unit_price: product.purchase_price,
        discount_amount: '0',
        tax_rate: product.tax_rate,
        track_batches: product.track_batches,
        track_serials: product.track_serials,
        batch_number: '',
        expiry_date: '',
        serial_numbers_text: '',
    });
    productSearch.value = '';
    products.value = [];
};
const changeLineUnit = (line: Line, event: Event) => {
    const unitId = Number((event.target as HTMLSelectElement).value);
    const unit = line.units.find((option) => option.id === unitId) ?? null;

    line.unit_of_measure_id = unit?.id ?? null;
    line.unit = unit?.name ?? line.base_unit;
    line.unit_factor = unit?.conversion_factor_to_base ?? '1';
};
type Numeric = 'quantity' | 'unit_price' | 'discount_amount' | 'tax_rate';
const normalizeLine = (line: Line, field: Numeric) => {
    line[field] = normalizeNumber(line[field]);
};
const addAdditionalCost = () => {
    if (form.additional_costs.length < 20) {
        form.additional_costs.push({ description: '', amount: '' });
    }
};
const submit = () => {
    error.value = '';

    if (!form.supplier_id) {
        error.value = 'ابتدا تأمین‌کننده را انتخاب کنید.';
        return;
    }
    if (!form.items.length) {
        error.value = 'حداقل یک کالا به فاکتور اضافه کنید.';
        return;
    }

    const request = form.transform((data) => ({
        ...data,
        submission_token: props.invoice ? undefined : data.submission_token,
        items: data.items.map((line) => ({
            product_id: line.product_id,
            unit_of_measure_id: line.unit_of_measure_id,
            quantity: normalizeNumber(line.quantity),
            unit_price: normalizeNumber(line.unit_price),
            discount_amount: normalizeNumber(line.discount_amount || '0'),
            tax_rate: normalizeNumber(line.tax_rate || '0'),
            batch_number: line.batch_number || undefined,
            expiry_date: line.expiry_date || undefined,
            serial_numbers: line.serial_numbers_text
                .split(/[\r\n,]+/)
                .map((serial) => serial.trim())
                .filter(Boolean),
        })),
        additional_costs: data.additional_costs
            .filter((cost) => cost.description.trim() || cost.amount)
            .map((cost) => ({
                description: cost.description.trim(),
                amount: normalizeNumber(cost.amount),
            })),
    }));

    if (props.invoice) {
        request.put(updatePurchase(props.invoice.id).url, {
            preserveScroll: true,
        });
    } else {
        request.post(storePurchase().url, { preserveScroll: true });
    }
};

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'خرید و تأمین', href: purchasesIndex() },
            {
                title: 'فاکتور خرید',
                href: purchasesIndex(),
            },
        ],
    },
});
</script>

<template>
    <Head
        :title="
            invoice ? `ویرایش پیش‌نویس ${invoice.invoice_number}` : 'خرید جدید'
        "
    />

    <div class="mx-auto w-full max-w-7xl flex-1 space-y-6 p-4 sm:p-6 lg:p-8">
        <section
            class="rounded-3xl border border-primary/10 bg-[linear-gradient(135deg,hsl(var(--card))_0%,hsl(var(--primary)/.09)_100%)] p-6 sm:p-8"
        >
            <div
                class="flex flex-col justify-between gap-4 md:flex-row md:items-end"
            >
                <div>
                    <div class="mb-3 flex items-center gap-2 text-primary">
                        <ShoppingBag class="size-5" />
                        <span class="text-xs font-bold">فاکتور خرید</span>
                    </div>
                    <h1 class="text-2xl font-black sm:text-3xl">
                        {{
                            isEditing
                                ? 'ویرایش پیش‌نویس خرید'
                                : 'ساخت پیش‌نویس خرید'
                        }}
                    </h1>
                    <p
                        v-if="invoice"
                        class="mt-2 font-mono text-xs text-muted-foreground"
                    >
                        {{ invoice.invoice_number }}
                    </p>
                    <p class="mt-2 text-sm text-muted-foreground">
                        سال مالی {{ defaults.fiscal_year.title }} · ورود انبار
                        هنگام تأیید نهایی انجام می‌شود.
                    </p>
                </div>
                <Button as-child variant="outline" class="rounded-xl">
                    <Link :href="purchasesIndex()">
                        <ArrowRight class="size-4" /> بازگشت
                    </Link>
                </Button>
            </div>
        </section>

        <form
            class="grid items-start gap-6 xl:grid-cols-[minmax(0,1fr)_340px]"
            @submit.prevent="submit"
        >
            <div class="space-y-6">
                <section class="rounded-2xl border bg-card p-5">
                    <h2 class="mb-4 text-sm font-bold">تأمین‌کننده</h2>
                    <div
                        v-if="selectedSupplier"
                        class="flex items-center justify-between rounded-2xl border border-primary/20 bg-primary/[.045] p-4"
                    >
                        <div>
                            <p class="text-sm font-bold">
                                {{ selectedSupplier.name }}
                            </p>
                            <p class="mt-1 text-[10px] text-muted-foreground">
                                {{ selectedSupplier.code }} ·
                                {{
                                    selectedSupplier.payment_terms ??
                                    'بدون شرایط پرداخت'
                                }}
                            </p>
                        </div>
                        <Button
                            type="button"
                            variant="ghost"
                            size="sm"
                            @click="
                                selectedSupplier = null;
                                form.supplier_id = '';
                            "
                            >تغییر</Button
                        >
                    </div>
                    <div v-else class="relative">
                        <Search
                            class="absolute inset-y-0 right-3 my-auto size-4 text-muted-foreground"
                        />
                        <Input
                            v-model="supplierSearch"
                            placeholder="جست‌وجوی تأمین‌کننده..."
                            class="h-11 rounded-xl pr-9"
                        />
                        <div
                            class="mt-2 max-h-60 overflow-y-auto rounded-xl border bg-background"
                        >
                            <p
                                v-if="supplierLoading"
                                class="px-4 py-3 text-xs text-muted-foreground"
                            >
                                در حال جست‌وجو...
                            </p>
                            <button
                                v-for="supplier in suppliers"
                                :key="supplier.id"
                                type="button"
                                class="flex w-full justify-between border-b px-4 py-3 text-right last:border-0 hover:bg-muted/40"
                                @click="selectSupplier(supplier)"
                            >
                                <span>
                                    <span class="block text-xs font-semibold">{{
                                        supplier.name
                                    }}</span>
                                    <span
                                        class="mt-1 block text-[10px] text-muted-foreground"
                                        >{{ supplier.code }} ·
                                        {{
                                            supplier.phone ?? 'بدون تلفن'
                                        }}</span
                                    >
                                </span>
                                <ChevronLeft class="size-4" />
                            </button>
                        </div>
                        <InputError
                            class="mt-2"
                            :message="form.errors.supplier_id"
                        />
                    </div>
                </section>

                <section
                    class="grid gap-4 rounded-2xl border bg-card p-5 sm:grid-cols-3"
                >
                    <div class="grid gap-2">
                        <Label for="invoice_date">تاریخ فاکتور *</Label>
                        <JalaliDatePicker
                            id="invoice_date"
                            v-model="form.invoice_date"
                            :min="defaults.fiscal_year.starts_on"
                            :max="defaults.fiscal_year.ends_on"
                            required
                        />
                        <InputError :message="form.errors.invoice_date" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="due_date">سررسید</Label>
                        <JalaliDatePicker
                            id="due_date"
                            v-model="form.due_date"
                            :min="form.invoice_date"
                            placeholder="بدون سررسید"
                        />
                        <InputError :message="form.errors.due_date" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="warehouse">انبار ورود *</Label>
                        <select
                            id="warehouse"
                            v-model="warehouseId"
                            class="h-11 rounded-xl border bg-background px-3 text-sm"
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
                    </div>
                    <div class="grid gap-2">
                        <Label for="currency_id">ارز فاکتور</Label>
                        <select
                            id="currency_id"
                            v-model="form.currency_id"
                            class="h-11 rounded-xl border bg-background px-3 text-sm"
                        >
                            <option
                                v-for="currency in currencies"
                                :key="currency.id"
                                :value="currency.id.toString()"
                            >
                                {{ currency.code }} — {{ currency.name }}
                            </option>
                        </select>
                        <InputError :message="form.errors.currency_id" />
                    </div>
                    <div v-if="isForeignCurrency" class="grid gap-2">
                        <Label for="exchange_rate">نرخ تسعیر *</Label>
                        <Input
                            id="exchange_rate"
                            v-model="form.exchange_rate"
                            inputmode="decimal"
                            placeholder="1000000"
                        />
                        <InputError :message="form.errors.exchange_rate" />
                    </div>

                    <div class="grid gap-2">
                        <Label for="cost_center_id">مرکز هزینه</Label>
                        <select
                            id="cost_center_id"
                            v-model="form.cost_center_id"
                            class="h-11 rounded-xl border bg-background px-3 text-sm"
                        >
                            <option value="">بدون مرکز هزینه</option>
                            <option
                                v-for="center in costCenters"
                                :key="center.id"
                                :value="center.id.toString()"
                            >
                                {{ center.code }} — {{ center.name }}
                            </option>
                        </select>
                        <InputError :message="form.errors.cost_center_id" />
                    </div>

                    <div class="grid gap-2">
                        <Label for="profit_center_id">مرکز سود</Label>
                        <select
                            id="profit_center_id"
                            v-model="form.profit_center_id"
                            class="h-11 rounded-xl border bg-background px-3 text-sm"
                        >
                            <option value="">بدون مرکز سود</option>
                            <option
                                v-for="center in profitCenters"
                                :key="center.id"
                                :value="center.id.toString()"
                            >
                                {{ center.code }} — {{ center.name }}
                            </option>
                        </select>
                        <InputError :message="form.errors.profit_center_id" />
                    </div>
                </section>

                <section class="rounded-2xl border bg-card p-5">
                    <div class="mb-4 flex items-center justify-between">
                        <h2 class="text-sm font-bold">اقلام خرید</h2>
                        <span
                            class="rounded-full bg-muted px-2.5 py-1 text-[10px]"
                            >{{ form.items.length }} قلم</span
                        >
                    </div>
                    <div class="relative mb-4">
                        <Search
                            class="absolute inset-y-0 right-3 my-auto size-4 text-muted-foreground"
                        />
                        <Input
                            v-model="productSearch"
                            placeholder="نام، کد یا بارکد کالا..."
                            class="h-11 rounded-xl pr-9"
                            :disabled="!warehouseId"
                        />
                        <div
                            v-if="productSearch.trim()"
                            class="absolute inset-x-0 top-12 z-20 max-h-72 overflow-y-auto rounded-xl border bg-popover shadow-xl"
                        >
                            <p
                                v-if="productLoading"
                                class="px-4 py-3 text-xs text-muted-foreground"
                            >
                                در حال جست‌وجو...
                            </p>
                            <button
                                v-for="product in products"
                                :key="product.id"
                                type="button"
                                class="flex w-full justify-between border-b px-4 py-3 text-right last:border-0 hover:bg-muted/40"
                                @click="addProduct(product)"
                            >
                                <span>
                                    <span class="block text-xs font-semibold">{{
                                        product.name
                                    }}</span>
                                    <span
                                        class="mt-1 block text-[10px] text-muted-foreground"
                                        >{{ product.code }} · موجودی
                                        {{
                                            quantity.format(
                                                Number(product.stock_quantity),
                                            )
                                        }}
                                        {{ product.unit }}</span
                                    >
                                </span>
                                <span class="text-xs font-bold">{{
                                    money.format(Number(product.purchase_price))
                                }}</span>
                            </button>
                        </div>
                    </div>

                    <div v-if="form.items.length" class="space-y-3">
                        <article
                            v-for="(line, index) in form.items"
                            :key="line.row_id"
                            class="rounded-2xl border bg-muted/10 p-4"
                        >
                            <div class="flex justify-between">
                                <div>
                                    <p class="text-sm font-bold">
                                        {{ line.name }}
                                    </p>
                                    <p
                                        class="mt-1 text-[10px] text-muted-foreground"
                                    >
                                        {{ line.code }}
                                        <span v-if="line.stock_quantity">
                                            · موجودی فعلی
                                            {{
                                                quantity.format(
                                                    Number(line.stock_quantity),
                                                )
                                            }}
                                            {{ line.base_unit }}
                                        </span>
                                    </p>
                                </div>
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="icon-sm"
                                    class="text-red-600"
                                    @click="form.items.splice(index, 1)"
                                >
                                    <Trash2 class="size-4" />
                                </Button>
                            </div>
                            <div
                                class="mt-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-5"
                            >
                                <div
                                    v-if="line.units.length"
                                    class="grid gap-1.5"
                                >
                                    <Label class="text-[10px]">واحد</Label>
                                    <select
                                        :value="line.unit_of_measure_id ?? ''"
                                        class="h-10 rounded-xl border bg-background px-3 text-xs"
                                        @change="changeLineUnit(line, $event)"
                                    >
                                        <option
                                            v-for="unit in line.units"
                                            :key="unit.id"
                                            :value="unit.id"
                                        >
                                            {{ unit.name }}
                                            <template v-if="!unit.is_base">
                                                ({{
                                                    unit.conversion_factor_to_base
                                                }}
                                                {{ line.base_unit }})
                                            </template>
                                        </option>
                                    </select>
                                </div>
                                <div class="grid gap-1.5">
                                    <Label class="text-[10px]">مقدار</Label>
                                    <Input
                                        v-model="line.quantity"
                                        inputmode="decimal"
                                        dir="ltr"
                                        class="h-10 text-left"
                                        @blur="normalizeLine(line, 'quantity')"
                                    />
                                    <InputError
                                        :message="lineError(index, 'quantity')"
                                    />
                                </div>
                                <div class="grid gap-1.5">
                                    <Label class="text-[10px]">قیمت خرید</Label>
                                    <Input
                                        v-model="line.unit_price"
                                        inputmode="decimal"
                                        dir="ltr"
                                        class="h-10 text-left"
                                        @blur="
                                            normalizeLine(line, 'unit_price')
                                        "
                                    />
                                    <InputError
                                        :message="
                                            lineError(index, 'unit_price')
                                        "
                                    />
                                </div>
                                <div class="grid gap-1.5">
                                    <Label class="text-[10px]">تخفیف</Label>
                                    <Input
                                        v-model="line.discount_amount"
                                        inputmode="decimal"
                                        dir="ltr"
                                        class="h-10 text-left"
                                        @blur="
                                            normalizeLine(
                                                line,
                                                'discount_amount',
                                            )
                                        "
                                    />
                                    <InputError
                                        :message="
                                            lineError(index, 'discount_amount')
                                        "
                                    />
                                </div>
                                <div class="grid gap-1.5">
                                    <Label class="text-[10px]">مالیات ٪</Label>
                                    <Input
                                        v-model="line.tax_rate"
                                        inputmode="decimal"
                                        dir="ltr"
                                        class="h-10 text-left"
                                        @blur="normalizeLine(line, 'tax_rate')"
                                    />
                                    <InputError
                                        :message="lineError(index, 'tax_rate')"
                                    />
                                </div>
                            </div>
                            <div
                                class="mt-3 flex justify-between border-t border-dashed pt-3 text-[10px]"
                            >
                                <span class="text-muted-foreground"
                                    >مالیات: {{ money.format(tax(line)) }}</span
                                >
                                <span class="font-bold"
                                    >جمع:
                                    {{ money.format(lineTotal(line)) }}</span
                                >
                            </div>
                            <div
                                v-if="line.track_batches || line.track_serials"
                                class="mt-3 grid gap-3 border-t border-dashed pt-3 sm:grid-cols-2"
                            >
                                <div
                                    v-if="line.track_batches"
                                    class="grid gap-1.5"
                                >
                                    <Label class="text-[10px]"
                                        >شماره سری ساخت *</Label
                                    >
                                    <Input
                                        v-model="line.batch_number"
                                        class="h-10"
                                    />
                                    <InputError
                                        :message="
                                            lineError(index, 'batch_number')
                                        "
                                    />
                                </div>
                                <div
                                    v-if="line.track_batches"
                                    class="grid gap-1.5"
                                >
                                    <Label class="text-[10px]"
                                        >تاریخ انقضا</Label
                                    >
                                    <JalaliDatePicker
                                        v-model="line.expiry_date"
                                        placeholder="بدون انقضا"
                                    />
                                    <InputError
                                        :message="
                                            lineError(index, 'expiry_date')
                                        "
                                    />
                                </div>
                                <div
                                    v-if="line.track_serials"
                                    class="grid gap-1.5 sm:col-span-2"
                                >
                                    <Label class="text-[10px]">
                                        شماره سریال‌ها؛ هر مورد در یک خط *
                                    </Label>
                                    <textarea
                                        v-model="line.serial_numbers_text"
                                        rows="3"
                                        dir="ltr"
                                        class="w-full rounded-xl border bg-background px-3 py-2 text-left font-mono text-xs"
                                        placeholder="SN-001&#10;SN-002"
                                    />
                                    <InputError
                                        :message="
                                            lineError(index, 'serial_numbers')
                                        "
                                    />
                                </div>
                            </div>
                        </article>
                    </div>
                    <div
                        v-else
                        class="rounded-2xl border border-dashed py-10 text-center text-xs text-muted-foreground"
                    >
                        هنوز کالایی اضافه نشده است.
                    </div>
                    <InputError class="mt-2" :message="form.errors.items" />
                </section>

                <section class="rounded-2xl border bg-card p-5">
                    <div class="mb-4 flex items-center justify-between">
                        <div>
                            <h2 class="text-sm font-bold">
                                هزینه‌های جانبی و حمل
                            </h2>
                            <p class="mt-1 text-[10px] text-muted-foreground">
                                مبلغ بر اساس ارزش اقلام به بهای موجودی تخصیص
                                می‌یابد.
                            </p>
                        </div>
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            @click="addAdditionalCost"
                        >
                            <Plus class="size-4" />
                            هزینه
                        </Button>
                    </div>
                    <div v-if="form.additional_costs.length" class="space-y-3">
                        <div
                            v-for="(cost, index) in form.additional_costs"
                            :key="index"
                            class="grid gap-3 rounded-xl border bg-muted/15 p-3 sm:grid-cols-[minmax(0,1fr)_200px_auto]"
                        >
                            <Input
                                v-model="cost.description"
                                placeholder="مثلاً هزینه حمل"
                                class="h-10"
                            />
                            <Input
                                v-model="cost.amount"
                                inputmode="decimal"
                                dir="ltr"
                                placeholder="مبلغ"
                                class="h-10 text-left"
                                @blur="
                                    cost.amount = normalizeNumber(cost.amount)
                                "
                            />
                            <Button
                                type="button"
                                variant="ghost"
                                size="icon"
                                class="size-10 text-red-600"
                                @click="form.additional_costs.splice(index, 1)"
                            >
                                <Trash2 class="size-4" />
                            </Button>
                            <InputError
                                :message="
                                    (
                                        form.errors as Record<
                                            string,
                                            string | undefined
                                        >
                                    )[`additional_costs.${index}.description`]
                                "
                            />
                            <InputError
                                :message="
                                    (
                                        form.errors as Record<
                                            string,
                                            string | undefined
                                        >
                                    )[`additional_costs.${index}.amount`]
                                "
                            />
                        </div>
                    </div>
                    <p
                        v-else
                        class="rounded-xl border border-dashed px-4 py-5 text-center text-xs text-muted-foreground"
                    >
                        هزینهٔ جانبی ثبت نشده است.
                    </p>
                    <InputError
                        class="mt-2"
                        :message="form.errors.additional_costs"
                    />
                </section>

                <section class="rounded-2xl border bg-card p-5">
                    <Label for="notes">یادداشت خرید</Label>
                    <textarea
                        id="notes"
                        v-model="form.notes"
                        rows="3"
                        class="mt-2 w-full rounded-xl border px-4 py-3 text-sm"
                    />
                </section>
            </div>

            <aside class="space-y-4 xl:sticky xl:top-6">
                <section class="rounded-2xl border bg-card p-5">
                    <h2 class="text-sm font-bold">جمع فاکتور خرید</h2>
                    <div class="mt-5 space-y-3 text-xs">
                        <div class="flex justify-between">
                            <span>جمع کالاها</span>
                            <span>{{ money.format(totals.subtotal) }}</span>
                        </div>
                        <div class="flex justify-between">
                            <span>تخفیف</span>
                            <span class="text-red-600"
                                >− {{ money.format(totals.discount) }}</span
                            >
                        </div>
                        <div class="flex justify-between">
                            <span>مالیات</span>
                            <span>{{ money.format(totals.tax) }}</span>
                        </div>
                        <div class="flex justify-between">
                            <span>هزینه‌های جانبی</span>
                            <span>{{ money.format(totals.additional) }}</span>
                        </div>
                        <div
                            v-if="isForeignCurrency"
                            class="flex justify-between text-[11px]"
                        >
                            <span class="text-muted-foreground"
                                >معادل ارزی</span
                            >
                            <span class="font-bold"
                                >{{ money.format(foreignOriginalTotal) }}
                                <small class="text-[9px] font-medium">{{
                                    currencies.find(
                                        (item) =>
                                            item.id.toString() ===
                                            form.currency_id,
                                    )?.code
                                }}</small></span
                            >
                        </div>
                        <div
                            class="flex justify-between border-t border-dashed pt-4 text-lg font-black"
                        >
                            <span>مبلغ نهایی</span>
                            <span
                                >{{ money.format(totals.total) }}
                                <small class="text-[9px]">ریال</small></span
                            >
                        </div>
                    </div>
                    <div
                        v-if="error || fieldError('purchase')"
                        class="mt-4 flex gap-2 rounded-xl bg-red-500/10 p-3 text-[10px] text-red-700"
                    >
                        <CircleAlert class="size-4 shrink-0" />
                        {{ error || fieldError('purchase') }}
                    </div>
                    <Button
                        type="submit"
                        class="mt-5 h-11 w-full rounded-xl"
                        :disabled="form.processing"
                    >
                        <Spinner v-if="form.processing" />
                        <Check v-else-if="isEditing" class="size-4" />
                        <Plus v-else class="size-4" />
                        {{
                            isEditing
                                ? 'ذخیره پیش‌نویس خرید'
                                : 'ثبت پیش‌نویس خرید'
                        }}
                    </Button>
                </section>
                <section
                    class="rounded-2xl border border-primary/15 bg-primary/[.045] p-4"
                >
                    <p class="text-[10px] leading-6 text-muted-foreground">
                        تأیید نهایی موجودی انبار، بدهی تأمین‌کننده و سند خرید را
                        یکجا ثبت می‌کند.
                    </p>
                </section>
            </aside>
        </form>
    </div>
</template>
