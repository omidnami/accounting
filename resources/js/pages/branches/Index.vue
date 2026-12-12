<script setup lang="ts">
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import {
    BookOpen,
    Building2,
    CheckCircle2,
    MapPin,
    Package,
    PencilLine,
    Plus,
    Power,
    Settings2,
    Star,
    Trash2,
    UsersRound,
} from '@lucide/vue';
import { Button } from '@/components/ui/button';
import { CircleAlert } from '@lucide/vue';
import { computed } from 'vue';
import {
    create as createBranch,
    defaultMethod as setDefaultBranch,
    destroy as destroyBranch,
    edit as editBranch,
    index as branchesIndex,
    status as updateBranchStatus,
    zeroOpening as declareZeroOpening,
} from '@/routes/branches';
import { edit as branchSettings } from '@/routes/branches/settings';
import { index as openingBatches } from '@/routes/opening-batches';

type BranchRow = {
    id: number;
    code: string;
    name: string;
    phone: string | null;
    address: string | null;
    is_default: boolean;
    is_active: boolean;
    status: 'draft' | 'active' | 'inactive';
    status_label: string;
    opening_status: 'pending' | 'zero_opening' | 'posted';
    opening_status_label: string;
    users_count: number;
    warehouses_count: number;
    is_current: boolean;
    activated_on: string | null;
};

defineProps<{ branches: BranchRow[] }>();

const page = usePage();
const branchError = computed(
    () =>
        (page.props.errors as Record<string, string> | undefined)?.branch ?? '',
);

const setDefault = (branch: BranchRow) => {
    router.patch(setDefaultBranch(branch.id).url, {}, { preserveScroll: true });
};
const toggleStatus = (branch: BranchRow) => {
    const nextActive = branch.status !== 'active';

    if (!nextActive && !window.confirm(`شعبه «${branch.name}» غیرفعال شود؟`)) {
        return;
    }

    router.patch(
        updateBranchStatus(branch.id).url,
        { is_active: nextActive },
        { preserveScroll: true },
    );
};

const declareZero = (branch: BranchRow) => {
    if (
        !window.confirm(
            `برای شعبه «${branch.name}» اعلام شود که موجودی اولیه ندارد؟`,
        )
    ) {
        return;
    }

    router.post(
        declareZeroOpening(branch.id).url,
        {},
        { preserveScroll: true },
    );
};

const removeBranch = (branch: BranchRow) => {
    if (
        !window.confirm(
            `شعبه «${branch.name}» برای همیشه حذف شود؟ این عملیات برگشت‌پذیر نیست.`,
        )
    ) {
        return;
    }

    router.delete(destroyBranch(branch.id).url, { preserveScroll: true });
};

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'شعبه‌ها', href: branchesIndex() }],
    },
});
</script>

<template>
    <Head title="مدیریت شعبه‌ها" />

    <div class="mx-auto w-full max-w-7xl flex-1 space-y-6 p-4 sm:p-6 lg:p-8">
        <section
            class="rounded-3xl border border-primary/10 bg-[linear-gradient(135deg,hsl(var(--card))_0%,hsl(var(--primary)/.09)_100%)] p-6 sm:p-8"
        >
            <div
                class="flex flex-col justify-between gap-5 md:flex-row md:items-end"
            >
                <div>
                    <div class="mb-3 flex items-center gap-2 text-primary">
                        <Building2 class="size-5" />
                        <span class="text-xs font-bold">ساختار فروشگاه</span>
                    </div>
                    <h1 class="text-2xl font-black sm:text-3xl">
                        شعبه‌ها و انبارهای پیش‌فرض
                    </h1>
                    <p class="mt-2 text-sm leading-7 text-muted-foreground">
                        هر شعبه با یک انبار پیش‌فرض مستقل ساخته می‌شود. کارمندان
                        می‌توانند به شعبهٔ خود محدود شوند.
                    </p>
                </div>
                <Button as-child class="h-11 rounded-xl px-5">
                    <Link :href="createBranch()">
                        <Plus class="size-4" />
                        شعبه جدید
                    </Link>
                </Button>
            </div>
        </section>

        <div
            v-if="branchError"
            class="flex items-start gap-2 rounded-xl border border-red-500/20 bg-red-500/10 px-4 py-3 text-xs text-red-700"
        >
            <CircleAlert class="mt-0.5 size-4 shrink-0" />
            {{ branchError }}
        </div>

        <section class="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
            <article
                v-for="branch in branches"
                :key="branch.id"
                class="rounded-2xl border bg-card p-5 shadow-sm"
                :class="branch.is_active ? '' : 'opacity-70'"
            >
                <div class="flex items-start justify-between gap-3">
                    <div>
                        <div class="flex flex-wrap items-center gap-2">
                            <h2 class="text-base font-black">
                                {{ branch.name }}
                            </h2>
                            <span
                                v-if="branch.is_default"
                                class="rounded-full bg-primary/10 px-2 py-1 text-[9px] font-bold text-primary"
                            >
                                پیش‌فرض
                            </span>
                            <span
                                class="rounded-full px-2 py-1 text-[9px] font-bold"
                                :class="
                                    branch.status === 'active'
                                        ? 'bg-emerald-500/10 text-emerald-700'
                                        : branch.status === 'draft'
                                          ? 'bg-amber-500/10 text-amber-700'
                                          : 'bg-red-500/10 text-red-700'
                                "
                            >
                                {{ branch.status_label }}
                            </span>
                            <span
                                v-if="branch.is_current"
                                class="rounded-full bg-primary/10 px-2 py-1 text-[9px] font-bold text-primary"
                            >
                                شعبهٔ جاری
                            </span>
                            <span
                                class="rounded-full px-2 py-1 text-[9px] font-bold"
                                :class="
                                    branch.opening_status === 'pending'
                                        ? 'bg-orange-500/10 text-orange-700'
                                        : 'bg-sky-500/10 text-sky-700'
                                "
                            >
                                {{ branch.opening_status_label }}
                            </span>
                        </div>
                        <p class="mt-1 font-mono text-xs text-muted-foreground">
                            {{ branch.code }}
                        </p>
                    </div>
                    <Building2 class="size-5 text-primary" />
                </div>

                <div class="mt-5 grid grid-cols-2 gap-3 text-xs">
                    <p class="flex items-center gap-2 text-muted-foreground">
                        <UsersRound class="size-4" />
                        {{ branch.users_count }} کارمند
                    </p>
                    <p class="flex items-center gap-2 text-muted-foreground">
                        <Package class="size-4" />
                        {{ branch.warehouses_count }} انبار
                    </p>
                </div>

                <p
                    v-if="branch.activated_on"
                    class="mt-3 text-[10px] text-muted-foreground"
                >
                    تاریخ فعال‌سازی: {{ branch.activated_on }}
                </p>
                <p
                    v-if="branch.address"
                    class="mt-3 flex items-start gap-2 text-[10px] leading-5 text-muted-foreground"
                >
                    <MapPin class="mt-0.5 size-3.5 shrink-0" />
                    {{ branch.address }}
                </p>

                <div class="mt-5 flex flex-wrap gap-2">
                    <Button
                        v-if="branch.opening_status === 'pending'"
                        as-child
                        variant="outline"
                        size="sm"
                    >
                        <Link
                            :href="
                                openingBatches({
                                    query: { branch_id: branch.id },
                                })
                            "
                        >
                            <BookOpen class="size-3.5" /> ثبت افتتاحیه
                        </Link>
                    </Button>
                    <Button as-child variant="outline" size="sm">
                        <Link :href="branchSettings(branch.id)">
                            <Settings2 class="size-3.5" /> تنظیمات
                        </Link>
                    </Button>
                    <Button as-child variant="outline" size="sm">
                        <Link :href="editBranch(branch.id)">
                            <PencilLine class="size-3.5" /> ویرایش
                        </Link>
                    </Button>
                    <Button
                        v-if="!branch.is_default && branch.status === 'active'"
                        type="button"
                        variant="outline"
                        size="sm"
                        @click="setDefault(branch)"
                    >
                        <Star class="size-3.5" /> پیش‌فرض
                    </Button>
                    <Button
                        type="button"
                        :variant="
                            branch.status === 'active' ? 'ghost' : 'outline'
                        "
                        size="sm"
                        :class="
                            branch.status === 'active' ? 'text-red-600' : ''
                        "
                        @click="toggleStatus(branch)"
                    >
                        <Power class="size-3.5" />
                        {{
                            branch.status === 'active' ? 'غیرفعال' : 'فعال‌سازی'
                        }}
                    </Button>
                    <Button
                        v-if="branch.status !== 'active'"
                        type="button"
                        variant="ghost"
                        size="sm"
                        class="text-red-600"
                        @click="removeBranch(branch)"
                    >
                        <Trash2 class="size-3.5" /> حذف
                    </Button>
                </div>
            </article>

            <article
                v-if="branches.length === 0"
                class="rounded-2xl border border-dashed bg-card p-10 text-center md:col-span-2 xl:col-span-3"
            >
                <CheckCircle2 class="mx-auto size-9 text-muted-foreground/40" />
                <p class="mt-3 text-sm font-bold">هنوز شعبه‌ای ثبت نشده است</p>
            </article>
        </section>
    </div>
</template>
