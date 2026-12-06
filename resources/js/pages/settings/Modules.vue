<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import { Boxes, Power, PowerOff } from '@lucide/vue';
import { Button } from '@/components/ui/button';
import {
    disable as disableModule,
    edit as moduleSettings,
    enable as enableModule,
} from '@/routes/module-settings';

type ModuleRow = {
    code: string;
    label: string;
    version: string;
    provider: string | null;
    is_core: boolean;
    profiles: string[];
    dependencies: Array<{ code: string; constraint: string }>;
    catalog_active: boolean;
    status: string;
    enabled: boolean;
    installed_at: string | null;
    enabled_at: string | null;
    last_error: string | null;
};

const props = defineProps<{
    modules: ModuleRow[];
}>();

const statusLabels: Record<string, string> = {
    available: 'نصب‌نشده',
    installing: 'در حال نصب',
    installed: 'نصب‌شده',
    enabling: 'در حال فعال‌سازی',
    enabled: 'فعال',
    disabling: 'در حال غیرفعال‌سازی',
    disabled: 'غیرفعال',
    upgrading: 'در حال ارتقا',
    upgrade_pending: 'در انتظار ارتقا',
    uninstalling: 'در حال حذف',
    failed: 'خطا',
    retired: 'بازنشسته',
};

const statusClass = (module: ModuleRow): string => {
    if (module.enabled) {
        return 'bg-emerald-500/10 text-emerald-700';
    }

    if (module.status === 'failed') {
        return 'bg-red-500/10 text-red-700';
    }

    return 'bg-muted text-muted-foreground';
};

const enable = (module: ModuleRow) => {
    router.patch(enableModule(module.code).url, {}, { preserveScroll: true });
};

const disable = (module: ModuleRow) => {
    router.patch(disableModule(module.code).url, {}, { preserveScroll: true });
};

defineOptions({
    layout: {
        breadcrumbs: [
            {
                title: 'ماژول‌ها',
                href: moduleSettings(),
            },
        ],
    },
});
</script>

<template>
    <Head title="مدیریت ماژول‌ها" />

    <div class="space-y-6 p-4 sm:p-6">
        <div class="flex items-start gap-3">
            <span
                class="flex size-11 shrink-0 items-center justify-center rounded-2xl bg-primary/10 text-primary"
            >
                <Boxes class="size-5" />
            </span>
            <div>
                <h1 class="text-lg font-bold">ماژول‌ها</h1>
                <p class="mt-1 text-xs text-muted-foreground">
                    نصب، فعال‌سازی و غیرفعال‌سازی قابلیت‌های اختیاری فروشگاه.
                </p>
            </div>
        </div>

        <div class="grid gap-4 md:grid-cols-2">
            <article
                v-for="module in props.modules"
                :key="module.code"
                class="rounded-2xl border bg-card p-5"
            >
                <div class="flex items-start justify-between gap-3">
                    <div>
                        <h2 class="text-sm font-bold">{{ module.label }}</h2>
                        <p
                            class="mt-1 font-mono text-[10px] text-muted-foreground"
                            dir="ltr"
                        >
                            {{ module.code }}@{{ module.version }}
                        </p>
                    </div>
                    <span
                        class="rounded-full px-3 py-1 text-[10px] font-semibold"
                        :class="statusClass(module)"
                    >
                        {{ statusLabels[module.status] ?? module.status }}
                    </span>
                </div>

                <div class="mt-4 space-y-2 text-xs text-muted-foreground">
                    <p v-if="module.is_core">
                        ماژول هسته؛ همیشه فعال است و قابل غیرفعال‌سازی نیست.
                    </p>
                    <p v-if="module.profiles.length">
                        پروفایل‌ها:
                        <span dir="ltr" class="font-mono">
                            {{ module.profiles.join(' / ') }}
                        </span>
                    </p>
                    <p v-if="module.dependencies.length">
                        وابستگی:
                        <span
                            v-for="dependency in module.dependencies"
                            :key="dependency.code"
                            dir="ltr"
                            class="mr-1 font-mono"
                        >
                            {{ dependency.code }} {{ dependency.constraint }}
                        </span>
                    </p>
                    <p v-if="module.enabled_at">
                        فعال‌شده در: {{ module.enabled_at }}
                    </p>
                    <p v-if="module.last_error" class="text-red-600">
                        {{ module.last_error }}
                    </p>
                </div>

                <div class="mt-5 flex justify-end">
                    <Button
                        v-if="!module.is_core && !module.enabled"
                        type="button"
                        size="sm"
                        @click="enable(module)"
                    >
                        <Power class="size-4" />
                        فعال‌سازی
                    </Button>
                    <Button
                        v-else-if="!module.is_core"
                        type="button"
                        size="sm"
                        variant="outline"
                        class="text-red-600"
                        @click="disable(module)"
                    >
                        <PowerOff class="size-4" />
                        غیرفعال‌سازی
                    </Button>
                </div>
            </article>
        </div>
    </div>
</template>
