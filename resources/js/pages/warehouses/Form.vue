<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import { ArrowRight, Boxes, MapPin, Save, Star } from '@lucide/vue';
import { computed } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    index as warehousesIndex,
    store as storeWarehouse,
    update as updateWarehouse,
} from '@/routes/warehouses';

type WarehouseDetail = {
    id: number;
    code: string;
    name: string;
    location: string | null;
    is_default: boolean;
    is_active: boolean;
};

const props = defineProps<{
    warehouse: WarehouseDetail | null;
    branch: { id: number; name: string };
    default_available: boolean;
}>();

const form = useForm({
    code: props.warehouse?.code ?? '',
    name: props.warehouse?.name ?? '',
    location: props.warehouse?.location ?? '',
    is_default: props.warehouse?.is_default ?? props.default_available,
});

const isCurrentDefault = computed(() => props.warehouse?.is_default === true);
const canMakeDefault = computed(
    () =>
        !isCurrentDefault.value &&
        (props.default_available || props.warehouse !== null),
);
const fieldError = (key: string) =>
    (form.errors as Record<string, string>)[key];

const submit = () => {
    if (props.warehouse) {
        form.put(updateWarehouse(props.warehouse.id).url, {
            preserveScroll: true,
        });
        return;
    }

    form.post(storeWarehouse().url, { preserveScroll: true });
};

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'انبارها', href: warehousesIndex() },
            {
                title: 'مدیریت انبار',
                href: '#',
            },
        ],
    },
});
</script>

<template>
    <Head :title="warehouse ? 'ویرایش انبار' : 'انبار جدید'" />

    <div class="mx-auto w-full max-w-4xl flex-1 space-y-6 p-4 sm:p-6 lg:p-8">
        <section
            class="rounded-3xl border border-primary/10 bg-[linear-gradient(135deg,hsl(var(--card))_0%,hsl(var(--primary)/.08)_100%)] p-6 sm:p-8"
        >
            <div
                class="flex flex-col justify-between gap-5 md:flex-row md:items-end"
            >
                <div>
                    <div class="mb-3 flex items-center gap-2 text-primary">
                        <Boxes class="size-5" />
                        <span class="text-xs font-bold"
                            >انبار {{ branch.name }}</span
                        >
                    </div>
                    <h1 class="text-2xl font-black tracking-tight sm:text-3xl">
                        {{ warehouse ? 'ویرایش انبار' : 'ایجاد انبار جدید' }}
                    </h1>
                    <p class="mt-2 text-sm leading-7 text-muted-foreground">
                        کد انبار در هر شعبه یکتاست. انبار پیش‌فرض باید فعال
                        بماند.
                    </p>
                </div>
                <Button as-child variant="outline" class="w-fit rounded-xl">
                    <Link :href="warehousesIndex()">
                        <ArrowRight class="size-4" />
                        بازگشت
                    </Link>
                </Button>
            </div>
        </section>

        <form class="space-y-5" @submit.prevent="submit">
            <section
                class="grid gap-5 rounded-2xl border bg-card p-5 shadow-sm"
            >
                <div class="grid gap-4 sm:grid-cols-2">
                    <div class="grid gap-1.5">
                        <Label for="code">کد انبار</Label>
                        <Input
                            id="code"
                            v-model="form.code"
                            dir="ltr"
                            class="text-left uppercase"
                            placeholder="MAIN"
                        />
                        <InputError :message="fieldError('code')" />
                    </div>
                    <div class="grid gap-1.5">
                        <Label for="name">نام انبار</Label>
                        <Input
                            id="name"
                            v-model="form.name"
                            placeholder="انبار اصلی"
                        />
                        <InputError :message="fieldError('name')" />
                    </div>
                </div>

                <div class="grid gap-1.5">
                    <Label for="location">موقعیت / آدرس</Label>
                    <div class="relative">
                        <MapPin
                            class="absolute inset-y-0 right-3 my-auto size-4 text-muted-foreground"
                        />
                        <Input
                            id="location"
                            v-model="form.location"
                            class="pr-9"
                            placeholder="اختیاری"
                        />
                    </div>
                    <InputError :message="fieldError('location')" />
                </div>

                <label
                    class="flex items-start gap-3 rounded-xl border bg-muted/20 p-3"
                >
                    <Checkbox
                        v-model="form.is_default"
                        :disabled="isCurrentDefault || !canMakeDefault"
                    />
                    <span class="grid gap-1 text-xs">
                        <span class="flex items-center gap-1 font-semibold">
                            <Star class="size-3.5 text-amber-500" />
                            انبار پیش‌فرض این شعبه
                        </span>
                        <span class="text-muted-foreground">
                            <template v-if="isCurrentDefault">
                                برای تغییر پیش‌فرض، ابتدا انبار دیگری را پیش‌فرض
                                کنید.
                            </template>
                            <template v-else>
                                با انتخاب این گزینه، انبار پیش‌فرض فعلی تغییر
                                می‌کند.
                            </template>
                        </span>
                    </span>
                </label>
                <InputError :message="fieldError('is_default')" />
            </section>

            <p
                v-if="fieldError('warehouse')"
                class="rounded-xl bg-red-500/10 px-3 py-2 text-xs text-red-700"
            >
                {{ fieldError('warehouse') }}
            </p>

            <div class="flex justify-end">
                <Button type="submit" :disabled="form.processing">
                    <Save class="size-4" />
                    {{ warehouse ? 'ذخیره تغییرات' : 'ایجاد انبار' }}
                </Button>
            </div>
        </form>
    </div>
</template>
