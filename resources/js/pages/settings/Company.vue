<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import {
    Building2,
    Coins,
    Contact,
    Hash,
    ImagePlus,
    Printer,
    Save,
    Warehouse,
} from '@lucide/vue';
import { onBeforeUnmount, ref } from 'vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import {
    edit as companySettings,
    update as updateCompanySettings,
} from '@/routes/company-settings';
import { index as branchesIndex } from '@/routes/branches';
import {
    base as updateBaseCurrency,
    edit as currencySettings,
} from '@/routes/currency-settings';
import { edit as documentNumberingSettings } from '@/routes/document-numbering-settings';
import { edit as printSettings } from '@/routes/print-settings';

const props = defineProps<{
    store: {
        id: number;
        code: string;
        name: string;
        legal_name: string | null;
        phone: string | null;
        email: string | null;
        national_id: string | null;
        tax_id: string | null;
        address: string | null;
        timezone: string;
        logo_url: string | null;
        base_currency: { id: number; code: string; name: string };
    };
    defaults: {
        branch: string | null;
        warehouse: string | null;
    };
    currencies: Array<{
        id: number;
        code: string;
        name: string;
        is_base: boolean;
    }>;
    can_change_base: boolean;
    timezones: string[];
}>();

const form = useForm({
    name: props.store.name,
    legal_name: props.store.legal_name ?? '',
    phone: props.store.phone ?? '',
    email: props.store.email ?? '',
    national_id: props.store.national_id ?? '',
    tax_id: props.store.tax_id ?? '',
    address: props.store.address ?? '',
    timezone: props.store.timezone,
    logo: null as File | null,
    remove_logo: false,
});

const baseForm = useForm({
    base_currency_id: props.store.base_currency.id,
});

const saveBaseCurrency = () => {
    baseForm.patch(updateBaseCurrency().url, {
        preserveScroll: true,
    });
};

const logoPreview = ref<string | null>(props.store.logo_url);
const previewUrl = ref<string | null>(null);

const pickLogo = (event: Event) => {
    const file = (event.target as HTMLInputElement).files?.[0] ?? null;
    form.logo = file;
    form.remove_logo = false;

    if (previewUrl.value) {
        URL.revokeObjectURL(previewUrl.value);
        previewUrl.value = null;
    }

    if (file) {
        previewUrl.value = URL.createObjectURL(file);
        logoPreview.value = previewUrl.value;
    }
};

const removeLogo = () => {
    form.logo = null;
    form.remove_logo = true;
    logoPreview.value = null;

    if (previewUrl.value) {
        URL.revokeObjectURL(previewUrl.value);
        previewUrl.value = null;
    }
};

const toggleRemoveLogo = () => {
    if (form.remove_logo) {
        removeLogo();

        return;
    }

    logoPreview.value = previewUrl.value ?? props.store.logo_url;
};

const submit = () => {
    form.transform((data) => ({ ...data, _method: 'put' })).post(
        updateCompanySettings().url,
        {
            forceFormData: true,
            preserveScroll: true,
        },
    );
};

onBeforeUnmount(() => {
    if (previewUrl.value) {
        URL.revokeObjectURL(previewUrl.value);
    }
});

defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: 'اطلاعات مجموعه',
                href: companySettings(),
            },
        ],
    },
});
</script>

<template>
    <Head title="اطلاعات مجموعه" />

    <div class="space-y-6">
        <Heading
            variant="small"
            title="اطلاعات مجموعه"
            description="هویت حقوقی، اطلاعات تماس، لوگو و تنظیمات پیش‌فرض مجموعه را مدیریت کنید."
        />

        <form class="space-y-5" @submit.prevent="submit">
            <section class="rounded-2xl border bg-card p-5 shadow-sm sm:p-6">
                <div class="flex items-center gap-2">
                    <Building2 class="size-5 text-primary" />
                    <h2 class="text-sm font-bold">هویت حقوقی</h2>
                </div>
                <div class="mt-4 grid gap-4 sm:grid-cols-2">
                    <div class="grid gap-2">
                        <Label for="name">نام نمایشی مجموعه *</Label>
                        <Input
                            id="name"
                            v-model="form.name"
                            class="h-11 rounded-xl"
                        />
                        <InputError :message="form.errors.name" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="legal_name">نام حقوقی</Label>
                        <Input
                            id="legal_name"
                            v-model="form.legal_name"
                            class="h-11 rounded-xl"
                        />
                        <InputError :message="form.errors.legal_name" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="national_id">شناسه ملی</Label>
                        <Input
                            id="national_id"
                            v-model="form.national_id"
                            dir="ltr"
                            class="h-11 rounded-xl text-left font-mono"
                        />
                        <InputError :message="form.errors.national_id" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="tax_id">شناسه مالیاتی</Label>
                        <Input
                            id="tax_id"
                            v-model="form.tax_id"
                            dir="ltr"
                            class="h-11 rounded-xl text-left font-mono"
                        />
                        <InputError :message="form.errors.tax_id" />
                    </div>
                </div>
            </section>

            <section class="rounded-2xl border bg-card p-5 shadow-sm sm:p-6">
                <div class="flex items-center gap-2">
                    <Contact class="size-5 text-primary" />
                    <h2 class="text-sm font-bold">اطلاعات تماس</h2>
                </div>
                <div class="mt-4 grid gap-4 sm:grid-cols-2">
                    <div class="grid gap-2">
                        <Label for="phone">تلفن</Label>
                        <Input
                            id="phone"
                            v-model="form.phone"
                            dir="ltr"
                            class="h-11 rounded-xl text-left"
                        />
                        <InputError :message="form.errors.phone" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="email">ایمیل</Label>
                        <Input
                            id="email"
                            v-model="form.email"
                            dir="ltr"
                            type="email"
                            class="h-11 rounded-xl text-left"
                        />
                        <InputError :message="form.errors.email" />
                    </div>
                    <div class="grid gap-2 sm:col-span-2">
                        <Label for="address">آدرس</Label>
                        <textarea
                            id="address"
                            v-model="form.address"
                            rows="3"
                            class="w-full resize-y rounded-xl border border-input bg-background px-4 py-3 text-sm outline-none focus:border-ring focus:ring-3 focus:ring-ring/20"
                        />
                        <InputError :message="form.errors.address" />
                    </div>
                    <div class="grid gap-2 sm:col-span-2">
                        <Label for="timezone">منطقهٔ زمانی</Label>
                        <select
                            id="timezone"
                            v-model="form.timezone"
                            class="h-11 w-full rounded-xl border border-input bg-background px-3 text-sm"
                        >
                            <option
                                v-for="zone in timezones"
                                :key="zone"
                                :value="zone"
                            >
                                {{ zone }}
                            </option>
                        </select>
                        <InputError :message="form.errors.timezone" />
                    </div>
                </div>
            </section>

            <section class="rounded-2xl border bg-card p-5 shadow-sm sm:p-6">
                <div class="flex items-center gap-2">
                    <ImagePlus class="size-5 text-primary" />
                    <h2 class="text-sm font-bold">لوگوی مجموعه</h2>
                </div>
                <p class="mt-2 text-xs leading-6 text-muted-foreground">
                    لوگو در سربرگ فاکتورهای چاپی نمایش داده می‌شود. فرمت‌های
                    مجاز: JPG، PNG و WebP؛ حداکثر ۲ مگابایت.
                </p>

                <div
                    class="mt-4 flex flex-col gap-4 sm:flex-row sm:items-center"
                >
                    <div
                        class="flex size-28 items-center justify-center overflow-hidden rounded-2xl border bg-muted/20"
                    >
                        <img
                            v-if="logoPreview"
                            :src="logoPreview"
                            alt="لوگوی مجموعه"
                            class="max-h-24 max-w-24 object-contain"
                        />
                        <ImagePlus
                            v-else
                            class="size-8 text-muted-foreground/40"
                        />
                    </div>
                    <div class="flex flex-1 flex-col gap-2">
                        <input
                            type="file"
                            accept="image/jpeg,image/png,image/webp"
                            class="h-11 rounded-xl border bg-background px-3 py-2 text-xs file:mr-3 file:rounded-lg file:border-0 file:bg-muted file:px-2 file:py-1"
                            @change="pickLogo"
                        />
                        <div class="flex flex-wrap items-center gap-3 text-xs">
                            <label class="flex items-center gap-2">
                                <input
                                    v-model="form.remove_logo"
                                    type="checkbox"
                                    class="size-4 rounded border-input"
                                    @change="toggleRemoveLogo"
                                />
                                حذف لوگوی فعلی
                            </label>
                            <span class="text-muted-foreground">
                                کد مجموعه: {{ store.code }}
                            </span>
                        </div>
                        <InputError :message="form.errors.logo" />
                    </div>
                </div>
            </section>

            <section class="grid gap-4 lg:grid-cols-2">
                <div class="rounded-2xl border bg-card p-5 shadow-sm">
                    <div class="flex items-center gap-2">
                        <Coins class="size-5 text-primary" />
                        <h2 class="text-sm font-bold">ارز پایه</h2>
                    </div>
                    <p class="mt-2 text-xs leading-6 text-muted-foreground">
                        همهٔ اسناد و گزارش‌ها در این ارز ثبت می‌شوند.
                    </p>
                    <p
                        class="mt-3 rounded-xl bg-muted/30 px-3 py-2 text-xs font-semibold"
                    >
                        {{ store.base_currency.code }} —
                        {{ store.base_currency.name }}
                    </p>
                    <Button
                        as-child
                        variant="outline"
                        class="mt-3 h-9 rounded-xl"
                    >
                        <Link :href="currencySettings()">
                            مدیریت ارز و نرخ تسعیر
                        </Link>
                    </Button>
                </div>

                <div class="rounded-2xl border bg-card p-5 shadow-sm">
                    <div class="flex items-center gap-2">
                        <Warehouse class="size-5 text-primary" />
                        <h2 class="text-sm font-bold">تنظیمات پیش‌فرض</h2>
                    </div>
                    <div class="mt-3 space-y-2 text-xs text-muted-foreground">
                        <p>
                            شعبهٔ پیش‌فرض:
                            <span class="font-semibold text-foreground">
                                {{ defaults.branch ?? 'تنظیم نشده' }}
                            </span>
                        </p>
                        <p>
                            انبار پیش‌فرض:
                            <span class="font-semibold text-foreground">
                                {{ defaults.warehouse ?? 'تنظیم نشده' }}
                            </span>
                        </p>
                    </div>
                    <div class="mt-3 flex flex-wrap gap-2">
                        <Button
                            as-child
                            variant="outline"
                            size="sm"
                            class="rounded-xl"
                        >
                            <Link :href="branchesIndex()">
                                <Building2 class="size-3.5" />
                                شعبه‌ها
                            </Link>
                        </Button>
                        <Button
                            as-child
                            variant="outline"
                            size="sm"
                            class="rounded-xl"
                        >
                            <Link :href="printSettings()">
                                <Printer class="size-3.5" />
                                چاپ
                            </Link>
                        </Button>
                        <Button
                            as-child
                            variant="outline"
                            size="sm"
                            class="rounded-xl"
                        >
                            <Link :href="documentNumberingSettings()">
                                <Hash class="size-3.5" />
                                شماره‌گذاری
                            </Link>
                        </Button>
                    </div>
                </div>
            </section>

            <div class="flex justify-end">
                <Button
                    type="submit"
                    class="h-11 rounded-xl px-6"
                    :disabled="form.processing"
                >
                    <Spinner v-if="form.processing" />
                    <Save v-else class="size-4" />
                    ذخیره اطلاعات مجموعه
                </Button>
            </div>
        </form>
    </div>
</template>
